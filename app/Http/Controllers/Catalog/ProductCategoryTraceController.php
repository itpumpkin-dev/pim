<?php

namespace App\Http\Controllers\Catalog;

use App\Events\ProductDataChanged;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\JobTracker;
use App\Models\Locale;
use App\Models\Product;
use App\Models\ProductValue;
use App\Models\User;
use App\Services\Catalog\EffectiveFamilyAttributeResolver;
use App\Services\Catalog\ProductCategoryLinker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ตรวจสอบการผูกกลุ่มสินค้า" — ค้นหารหัสสินค้าแล้วดูว่าสินค้าผูกกับหมวดหมู่ / กลุ่มสินค้าไหนอยู่ (product_category),
 * แต่ละลิงก์ตรงกับรหัสหมวดในตัวสินค้า (pcatname / psubcatname / productgroupname) หรือเป็นลิงก์ค้าง
 * (ProductCategoryLinker::staleCategoryIds()), ตระกูลที่หน้าแก้ไขสินค้าแสดงมาจากกลุ่มไหน
 * (EffectiveFamilyAttributeResolver) และประวัติการเปลี่ยนจาก audit_logs — ทั้งของตัวสินค้า (categories_updated
 * พร้อม source ว่ามาจากไหน) และการเปลี่ยนตระกูลของกลุ่มที่ผูกอยู่ (attribute_families_updated)
 */
class ProductCategoryTraceController extends Controller
{
    public function __construct(private readonly EffectiveFamilyAttributeResolver $familyResolver) {}

    public function index(Request $request): Response
    {
        $sku = trim((string) $request->input('sku', ''));
        $product = $sku !== '' ? Product::whereRaw('lower(sku) = ?', [mb_strtolower($sku)])->first() : null;

        return Inertia::render('catalog/product-category-trace/index', [
            'sku' => $sku,
            'trace' => $product ? $this->trace($product) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function trace(Product $product): array
    {
        $codes = $this->categoryCodes($product);
        $linkedIds = $product->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->all();
        $staleIds = ProductCategoryLinker::staleCategoryIds($product, array_values($codes));

        $parentOf = Category::pluck('parent_id', 'id')->all();
        $depthOf = function (int $id) use ($parentOf): int {
            $depth = 0;
            $seen = [];
            for ($cur = $parentOf[$id] ?? null; $cur !== null && ! isset($seen[$cur]); $cur = $parentOf[$cur] ?? null) {
                $seen[$cur] = true;
                $depth++;
            }

            return $depth;
        };

        $codeOf = Category::pluck('code', 'id')->all();
        $pathOf = function (int $id) use ($parentOf, $codeOf): string {
            $codes = [];
            $seen = [];
            for ($cur = $id; $cur !== null && ! isset($seen[$cur]); $cur = $parentOf[$cur] ?? null) {
                $seen[$cur] = true;
                array_unshift($codes, $codeOf[$cur] ?? (string) $cur);
            }

            return implode('/', $codes);
        };

        $bindings = DB::table('category_attribute_family')->whereIn('category_id', $linkedIds)
            ->orderBy('sort_order')->get(['category_id', 'family_id', 'sort_order'])->groupBy('category_id');
        $familyIds = $bindings->flatten()->pluck('family_id')->all();
        $effectiveIds = $this->familyResolver->effectiveFamilyIds($product);
        $families = AttributeFamily::whereIn('id', array_merge($familyIds, $effectiveIds))->get()->keyBy('id');
        $familyRef = fn (int $id) => ['id' => $id, 'code' => $families->get($id)?->code ?? (string) $id, 'name' => $families->get($id)?->name ?? (string) $id];

        $categories = Category::whereIn('id', $linkedIds)->get()->keyBy('id');

        // when each link was made (the newest categories_updated that added it) and when the
        // category's bound families last changed — product_category itself has no timestamps
        $linkLogs = AuditLog::where('auditable_type', $product->getMorphClass())->where('auditable_id', $product->id)
            ->where('event', 'categories_updated')->orderByDesc('created_at')->orderByDesc('id')->get();
        $linkedLog = fn (int $id) => $linkLogs->first(fn (AuditLog $log) => in_array($id, array_map('intval', $log->new_values['category_ids'] ?? []), true)
            && ! in_array($id, array_map('intval', $log->old_values['category_ids'] ?? []), true));
        $familyChangedAt = AuditLog::where('auditable_type', (new Category)->getMorphClass())->whereIn('auditable_id', $linkedIds)
            ->where('event', 'attribute_families_updated')->groupBy('auditable_id')
            ->selectRaw('auditable_id, max(created_at) as at')->pluck('at', 'auditable_id');
        $users = User::whereIn('id', $linkLogs->pluck('user_id')->filter()->unique())->get()->mapWithKeys(fn (User $u) => [$u->id => $u->name]);

        $codeAttributeOf = array_flip(array_map('strtolower', $codes));

        $links = collect($linkedIds)
            ->map(function (int $id) use ($categories, $depthOf, $parentOf, $staleIds, $linkedIds, $codeAttributeOf, $bindings, $familyRef, $linkedLog, $familyChangedAt, $users) {
                $category = $categories[$id];
                $log = $linkedLog($id);
                $linkedAt = $log?->created_at;
                $familiesAt = isset($familyChangedAt[$id]) ? Carbon::parse($familyChangedAt[$id]) : null;
                $updatedAt = $linkedAt && $familiesAt ? max($linkedAt, $familiesAt) : ($linkedAt ?? $familiesAt);

                return [
                    'id' => $id,
                    'code' => $category->code,
                    'name' => $category->name,
                    'parent_id' => $parentOf[$id] ?? null,
                    'depth' => $depthOf($id),
                    'stale' => in_array($id, $staleIds, true),
                    // what removing this link takes with it (see removalSet())
                    'removes' => self::removalSet($id, $linkedIds, $staleIds, $parentOf),
                    // the product's own category-code attribute that names this category (pcatname / psubcatname / productgroupname)
                    'matched_by' => $codeAttributeOf[strtolower((string) $category->code)] ?? null,
                    'linked_at' => $linkedAt?->toIso8601String(),
                    'linked_source' => $log ? ($log->new_values['source'] ?? null) : null,
                    'linked_by' => $log?->user_id ? $users->get($log->user_id) : null,
                    'families_updated_at' => $familiesAt?->toIso8601String(),
                    // the newer of the two — what the table sorts by
                    'updated_at' => $updatedAt?->toIso8601String(),
                    'families' => $bindings->get($id, collect())
                        ->map(fn ($b) => $familyRef((int) $b->family_id) + ['sort_order' => (int) $b->sort_order])->values(),
                ];
            })
            // newest change first, links with no recorded date last; ties keep each chain in tree order
            ->sort(function ($a, $b) use ($pathOf) {
                if ($a['updated_at'] !== $b['updated_at']) {
                    if ($a['updated_at'] === null || $b['updated_at'] === null) {
                        return $a['updated_at'] === null ? 1 : -1;
                    }

                    return strcmp($b['updated_at'], $a['updated_at']);
                }

                return strcmp($pathOf($a['id']), $pathOf($b['id']));
            })
            ->values();

        $effective = collect($effectiveIds)->map(fn (int $familyId) => $familyRef($familyId) + [
            'from' => $links->filter(fn ($l) => collect($l['families'])->contains('id', $familyId))
                ->map(fn ($l) => ['id' => $l['id'], 'code' => $l['code'], 'name' => $l['name'], 'stale' => $l['stale']])->values(),
        ])->values();

        return [
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $this->productName($product),
                'created_at' => $product->created_at?->toIso8601String(),
            ],
            'codes' => $codes,
            'links' => $links,
            'group_count' => $links->where('depth', '>=', 2)->count(),
            'effective_families' => $effective,
            'history' => $this->history($product, $linkedIds),
        ];
    }

    /**
     * เอาลิงก์หมวดหนึ่งออกจากสินค้า (ปุ่มลบในตาราง "การผูกปัจจุบัน") — พร้อมหมวดลูกที่ผูกอยู่ใต้มัน และหมวดแม่ที่เป็นลิงก์ค้าง
     * ซึ่งจะไม่เหลือหมวดลูกผูกอยู่แล้ว (removalSet()) จากนั้นคำนวณรหัสหมวดในสินค้าใหม่ตามหมวดที่เหลือ
     */
    public function destroyLink(Product $product, Category $category): RedirectResponse
    {
        $linkedIds = $product->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->all();
        abort_unless(in_array($category->id, $linkedIds, true), 404);

        $staleIds = ProductCategoryLinker::staleCategoryIds($product, array_values($this->categoryCodes($product)));
        $removeIds = self::removalSet($category->id, $linkedIds, $staleIds, Category::pluck('parent_id', 'id')->all());
        $remaining = array_values(array_diff($linkedIds, $removeIds));

        DB::transaction(function () use ($product, $linkedIds, $remaining) {
            $product->categories()->sync($remaining);
            ProductCategoryLinker::deriveLegacyCodesFromCategories($product, $remaining);
            ProductCategoryLinker::recordChange($product, $linkedIds, $remaining, ProductCategoryLinker::SOURCE_TRACE_PAGE);
            // pivot changes don't move products.updated_at — touch so the edit page's OCC check sees it
            $product->touch();
        });

        event(new ProductDataChanged($product->id, (bool) $product->enabled));

        return redirect()->back()->with('success', __('Link removed: :count categories', ['count' => count($removeIds)]));
    }

    /**
     * หมวดที่ต้องเอาออกเมื่อลบลิงก์ $id: ตัวมันเอง + หมวดลูกหลานที่ผูกอยู่ + หมวดแม่ที่เป็นลิงก์ค้างและจะไม่เหลือหมวดลูกผูกอยู่
     * (หมวดแม่ที่ตรงกับรหัสในสินค้าเก็บไว้ — ลบกลุ่มสินค้าที่ถูกต้องแล้วสินค้าจะเหลือแค่ระดับหมวดหมู่ย่อย)
     *
     * @param  array<int, int>  $linkedIds
     * @param  array<int, int>  $staleIds
     * @param  array<int, int|null>  $parentOf
     * @return array<int, int>
     */
    private static function removalSet(int $id, array $linkedIds, array $staleIds, array $parentOf): array
    {
        $ancestorsOf = function (int $cid) use ($parentOf): array {
            $out = [];
            for ($cur = $parentOf[$cid] ?? null; $cur !== null && ! in_array((int) $cur, $out, true); $cur = $parentOf[$cur] ?? null) {
                $out[] = (int) $cur;
            }

            return $out;
        };

        $remove = [$id];
        foreach ($linkedIds as $linked) {
            if (in_array($id, $ancestorsOf($linked), true)) {
                $remove[] = $linked;
            }
        }

        foreach ($ancestorsOf($id) as $ancestor) {
            if (! in_array($ancestor, $linkedIds, true) || ! in_array($ancestor, $staleIds, true)) {
                break;
            }
            $stillHasChild = collect($linkedIds)->diff($remove)
                ->contains(fn ($other) => in_array($ancestor, $ancestorsOf($other), true));
            if ($stillHasChild) {
                break;
            }
            $remove[] = $ancestor;
        }

        return array_values(array_unique($remove));
    }

    /** @return array<string, string> attribute code => value (pcatid / pcatname / psubcatname / productgroupname) */
    private function categoryCodes(Product $product): array
    {
        $attributes = Attribute::whereIn('code', ['pcatname', 'psubcatname', 'productgroupname'])->pluck('code', 'id');

        return ProductValue::where('product_id', $product->id)->whereIn('attribute_id', $attributes->keys())
            ->whereNull('channel_id')->whereNull('locale_id')
            ->get(['attribute_id', 'value'])
            ->filter(fn ($v) => is_string($v->value) && trim($v->value) !== '')
            ->mapWithKeys(fn ($v) => [$attributes[$v->attribute_id] => trim($v->value)])
            ->all();
    }

    private function productName(Product $product): ?string
    {
        $attributeId = Attribute::idForCode('pname');
        if (! $attributeId) {
            return null;
        }
        $values = ProductValue::where('product_id', $product->id)->where('attribute_id', $attributeId)
            ->whereNull('channel_id')->get(['locale_id', 'value']);
        $localeId = Locale::idForCode(app()->getLocale());

        return ($values->firstWhere('locale_id', $localeId) ?? $values->firstWhere('locale_id', null) ?? $values->first())?->value;
    }

    /**
     * @param  array<int, int>  $linkedIds
     * @return array<int, array<string, mixed>>
     */
    private function history(Product $product, array $linkedIds): array
    {
        $productLogs = AuditLog::where('auditable_type', $product->getMorphClass())->where('auditable_id', $product->id)
            ->whereIn('event', ['created', 'categories_updated', 'duplicated'])->get();

        // family bindings of every group the product is in now, or was in according to its own history
        $everLinked = $productLogs->where('event', 'categories_updated')
            ->flatMap(fn ($log) => array_merge($log->old_values['category_ids'] ?? [], $log->new_values['category_ids'] ?? []))
            ->merge($linkedIds)->map(fn ($id) => (int) $id)->unique()->values();
        $groupLogs = AuditLog::where('auditable_type', (new Category)->getMorphClass())
            ->whereIn('auditable_id', $everLinked)->where('event', 'attribute_families_updated')->get();

        $logs = $productLogs->concat($groupLogs)->sortByDesc(fn ($log) => [$log->created_at, $log->id])->values();

        $categoryIds = $logs->flatMap(fn ($log) => $log->event === 'categories_updated'
            ? array_merge($log->old_values['category_ids'] ?? [], $log->new_values['category_ids'] ?? [])
            : [$log->auditable_type === (new Category)->getMorphClass() ? $log->auditable_id : null])->filter()->unique();
        $categories = Category::whereIn('id', $categoryIds)->get()->keyBy('id');
        $familyIds = $groupLogs->flatMap(fn ($log) => array_merge($log->old_values['family_ids'] ?? [], $log->new_values['family_ids'] ?? []))->unique();
        $families = AttributeFamily::whereIn('id', $familyIds)->get()->keyBy('id');
        $users = User::whereIn('id', $logs->pluck('user_id')->filter()->unique())->get()->mapWithKeys(fn (User $u) => [$u->id => $u->name]);
        $jobIds = $logs->map(fn ($log) => $log->new_values['job_id'] ?? null)->filter()->unique();
        $jobs = JobTracker::whereIn('id', $jobIds)->get(['id', 'config_code', 'created_at'])->keyBy('id');

        $categoryRef = fn ($id) => [
            'id' => (int) $id,
            'code' => $categories->get($id)?->code ?? (string) $id,
            'name' => $categories->get($id)?->name,
        ];
        $familyRef = fn ($id) => ['id' => (int) $id, 'code' => $families->get($id)?->code ?? (string) $id, 'name' => $families->get($id)?->name];

        return $logs->map(function (AuditLog $log) use ($categoryRef, $familyRef, $users, $jobs) {
            $entry = [
                'id' => $log->id,
                'event' => $log->event,
                'at' => $log->created_at?->toIso8601String(),
                'actor' => $log->user_id ? ($users->get($log->user_id) ?? "#{$log->user_id}") : null,
                // no user + CLI user agent = artisan command / queued import
                'via_console' => ! $log->user_id && ($log->user_agent === 'Symfony' || $log->user_agent === null),
                'url' => $log->url,
            ];

            if ($log->event === 'categories_updated') {
                $old = collect($log->old_values['category_ids'] ?? [])->map(fn ($id) => (int) $id);
                $new = collect($log->new_values['category_ids'] ?? [])->map(fn ($id) => (int) $id);
                $jobId = $log->new_values['job_id'] ?? null;

                return $entry + [
                    'source' => $log->new_values['source'] ?? null,
                    'added' => $new->diff($old)->map($categoryRef)->values(),
                    'removed' => $old->diff($new)->map($categoryRef)->values(),
                    'job' => $jobId ? ['id' => (int) $jobId, 'config' => $jobs->get($jobId)?->config_code ?? ($log->new_values['config'] ?? null)] : null,
                    'codes' => $log->new_values['codes'] ?? null,
                ];
            }

            if ($log->event === 'attribute_families_updated') {
                return $entry + [
                    'group' => $categoryRef($log->auditable_id),
                    'families_before' => collect($log->old_values['family_ids'] ?? [])->map($familyRef)->values(),
                    'families_after' => collect($log->new_values['family_ids'] ?? [])->map($familyRef)->values(),
                ];
            }

            return $entry;
        })->all();
    }
}
