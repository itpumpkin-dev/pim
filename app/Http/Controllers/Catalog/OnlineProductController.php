<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDraft;
use App\Models\User;
use App\Services\Marketplace\Listings\Details\MarketplaceListingDetailService;
use App\Services\Marketplace\Listings\OnlineProductExtras;
use App\Services\Marketplace\Listings\OnlineProductFields;
use App\Services\Marketplace\Listings\PimFieldSources;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * มาสเตอร์สินค้าออนไลน์ — the product pages of the E-Commerce work grid (its SKU opens them): a
 * marketplace listing as its store has it (OnlineProductFields), apart from the PIM product
 * pages. Edits are kept as a draft here; sending it to the platform is a separate step. Saving a
 * draft marks the listing "managed on the store": a push from PIM is refused until it is handed
 * back (manage()), so it can't overwrite what was edited here.
 *
 * Only listings on shops the user can access; editing needs the platform's push permission.
 */
class OnlineProductController extends Controller
{
    private const PLATFORM_LABEL = ['lazada' => 'Lazada', 'shopee' => 'Shopee', 'tiktok' => 'TikTok', 'woocommerce' => 'WooCommerce'];

    public function __construct(private readonly OnlineProductFields $fields, private readonly OnlineProductExtras $extras, private readonly PimFieldSources $sources) {}

    public function show(Request $request, MarketplaceListing $listing): Response
    {
        $this->authorizeView($request->user(), $listing);

        return Inertia::render('catalog/online-products/show', $this->props($request->user(), $listing));
    }

    public function edit(Request $request, MarketplaceListing $listing): Response
    {
        $this->authorizeEdit($request->user(), $listing);

        return Inertia::render('catalog/online-products/edit', $this->props($request->user(), $listing));
    }

    /** saves the edits as the listing's draft (nothing goes to the platform) */
    public function update(Request $request, MarketplaceListing $listing): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeEdit($user, $listing);
        $request->validate([
            // only the fields edited on the page; the draft's others stay
            'values' => ['present', 'array'],
            'values.name' => ['nullable', 'string', 'max:500'],
            'values.description' => ['nullable', 'string', 'max:100000'],
            'values.price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'values.special_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'values.weight' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'values.length' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'values.width' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'values.height' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'values.images' => ['nullable', 'string', 'max:20000'],
            // the platform's extra fields (OnlineProductExtras)
            'values.short_description' => ['nullable', 'string', 'max:100000'],
            'values.condition' => ['nullable', 'in:NEW,USED'],
            'values.pre_order' => ['nullable', 'in:0,1'],
            'values.days_to_ship' => ['nullable', 'integer', 'min:1', 'max:90'],
            'values.is_cod_allowed' => ['nullable', 'in:0,1'],
        ]);
        // the rest (`attr:{id}` — an id may hold a "." that dot-notation rules would split on): text,
        // read as sent (the keys the listing doesn't have are dropped by saveDraft())
        $values = (array) $request->input('values', []);
        foreach ($values as $key => $value) {
            if ($value !== null && (! is_scalar($value) || mb_strlen((string) $value) > 100000)) {
                throw ValidationException::withMessages(['values' => "ค่าของ {$key} ไม่ถูกต้อง"]);
            }
        }
        if (array_key_exists('images', $values)) {
            $this->validateImages($listing, $values['images']);
        }

        $draft = $this->fields->saveDraft($listing, array_map(fn ($v) => $v === null ? null : (string) $v, $values), $user->id);
        if ($draft && ! $listing->managed_on_store) {
            $listing->forceFill(['managed_on_store' => true, 'managed_on_store_at' => now(), 'managed_on_store_by' => $user->id])->save();
        }

        return to_route('catalog.onlineProducts.show', $listing)->with('success', $draft
            ? 'บันทึกร่างแล้ว — ยังไม่ได้ส่งขึ้นหน้าร้าน'
            : 'ไม่มีอะไรต่างจากหน้าร้าน — ไม่มีร่างที่ต้องส่ง');
    }

    public function discardDraft(Request $request, MarketplaceListing $listing): RedirectResponse
    {
        $this->authorizeEdit($request->user(), $listing);
        MarketplaceListingDraft::where('marketplace_listing_id', $listing->id)->delete();

        return back()->with('success', 'ทิ้งร่างแล้ว');
    }

    /** hands the listing back to PIM (a push from PIM may overwrite it again), or takes it */
    public function manage(Request $request, MarketplaceListing $listing): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeEdit($user, $listing);
        $managed = $request->validate(['managed' => ['required', 'boolean']])['managed'];

        if (! $managed) {
            MarketplaceListingDraft::where('marketplace_listing_id', $listing->id)->delete();
            $listing->forceFill(['managed_on_store' => false, 'managed_on_store_at' => null, 'managed_on_store_by' => null])->save();

            return back()->with('success', 'คืนให้ PIM เป็นต้นฉบับแล้ว — ส่งจาก PIM ได้อีกครั้ง');
        }
        $listing->forceFill(['managed_on_store' => true, 'managed_on_store_at' => now(), 'managed_on_store_by' => $user->id])->save();

        return back()->with('success', 'จัดการบนหน้าร้านแล้ว — PIM จะส่งทับรายการนี้ไม่ได้');
    }

    /** stores an image picked on the edit page (public disk); the draft keeps its URL */
    public function uploadImage(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->authorizeEdit($request->user(), $listing);
        $file = $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']])['image'];
        $path = $file->store("online-products/{$listing->id}", 'public');

        return response()->json(['url' => url(Storage::url($path))]);
    }

    /** fetches the item's details from the platform again (a read) */
    public function refresh(Request $request, MarketplaceListing $listing, MarketplaceListingDetailService $details): RedirectResponse
    {
        $this->authorizeView($request->user(), $listing);
        try {
            $detail = $details->fetch($listing->shop, (string) $listing->item_id, force: true);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'ดึงข้อมูลจากหน้าร้านไม่สำเร็จ: '.$e->getMessage());
        }

        return back()->with($detail->fetch_error ? 'error' : 'success', $detail->fetch_error
            ? 'ดึงข้อมูลจากหน้าร้านไม่สำเร็จ: '.$detail->fetch_error
            : 'ดึงข้อมูลล่าสุดจากหน้าร้านแล้ว');
    }

    /** the image list: http(s) URLs, at least one, no more than the platform takes */
    private function validateImages(MarketplaceListing $listing, ?string $value): void
    {
        $list = $value === null ? [] : json_decode($value, true);
        $max = OnlineProductFields::MAX_IMAGES[$listing->platform] ?? 9;
        $error = match (true) {
            ! is_array($list) || ! array_is_list($list) => 'รายการรูปภาพไม่ถูกต้อง',
            $list === [] => 'ต้องมีรูปภาพอย่างน้อย 1 รูป',
            count($list) > $max => "รูปภาพได้ไม่เกิน {$max} รูปบน ".(self::PLATFORM_LABEL[$listing->platform] ?? $listing->platform),
            collect($list)->contains(fn ($u) => ! is_string($u) || ! preg_match('#^https?://#i', $u)) => 'รูปภาพต้องเป็นลิงก์ http(s)',
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['values.images' => $error]);
        }
    }

    private function authorizeView(?User $user, MarketplaceListing $listing): void
    {
        abort_unless($user && $listing->shop && $user->canAccessShop($listing->shop), 403);
    }

    private function authorizeEdit(?User $user, MarketplaceListing $listing): void
    {
        $this->authorizeView($user, $listing);
        abort_unless($this->canEdit($user, $listing), 403);
    }

    private function canEdit(User $user, MarketplaceListing $listing): bool
    {
        $p = $listing->platform;

        return isset(self::PLATFORM_LABEL[$p]) && $user->hasPermission("marketplace_{$p}", "push_products_{$p}");
    }

    /** @return array<string, mixed> */
    private function props(User $user, MarketplaceListing $listing): array
    {
        $listing->loadMissing('shop', 'product');
        $detail = $this->fields->detail($listing);
        $store = $this->fields->storeValues($listing, $detail);
        $draft = MarketplaceListingDraft::with('updater:id,username,first_name,last_name')->firstWhere('marketplace_listing_id', $listing->id);
        $managedBy = $listing->managed_on_store_by ? User::find($listing->managed_on_store_by)?->name : null;
        $attributes = collect($this->fields->attributes($detail))->map(fn ($a) => ['key' => 'attr:'.$a['id'], 'name' => $a['name']])->values()->all();

        return [
            'listing' => [
                'id' => $listing->id,
                'platform' => $listing->platform,
                'platform_label' => self::PLATFORM_LABEL[$listing->platform] ?? $listing->platform,
                'shop' => $listing->shop?->name,
                'item_id' => (string) $listing->item_id,
                'variant_id' => (string) $listing->variant_id,
                'seller_sku' => $listing->seller_sku,
                'status' => $listing->status,
                'is_active' => (bool) $listing->is_active,
                'url' => $listing->url ?: $detail?->listing_url,
                'image_url' => $listing->image_url,
                'quantity' => $listing->quantity,
                'pack_quantity' => $listing->pack_quantity,
                'last_synced_at' => $listing->last_synced_at?->toIso8601String(),
                'managed_on_store' => (bool) $listing->managed_on_store,
                'managed_on_store_at' => $listing->managed_on_store_at?->toIso8601String(),
                'managed_on_store_by' => $managedBy,
            ],
            'detail' => $detail ? [
                'fetched_at' => $detail->fetched_at?->toIso8601String(),
                'fetch_error' => $detail->fetch_error,
                'brand' => $detail->brand_name,
                'category' => $detail->category_name,
                'images' => array_values($detail->images ?? []),
                'video_url' => $detail->video_url,
                'status' => $detail->status,
                'variants' => collect($detail->variants ?? [])->map(fn ($v) => [
                    'variant_id' => (string) ($v['variant_id'] ?? ''),
                    'seller_sku' => $v['seller_sku'] ?? null,
                    'name' => $v['name'] ?? null,
                    'options' => is_array($v['options'] ?? null) ? $v['options'] : [],
                    'price' => $v['price'] ?? null,
                    'special_price' => $v['special_price'] ?? null,
                    'quantity' => $v['quantity'] ?? null,
                    'status' => $v['status'] ?? null,
                ])->values()->all(),
            ] : null,
            'store' => $store,
            'attributes' => $attributes,
            // where each field comes from in PIM (PimFieldSources): the PIM attributes bound to it and their value
            'pimSources' => $this->sources->forListing($listing, $store, [...PimFieldSources::FIELDS, 'special_price', 'images', ...array_keys($this->extras->fields((string) $listing->platform)), ...array_column($attributes, 'key')]),
            // what the push never sends: no place for it, or a platform attribute nothing can be bound to
            'pimNotSent' => (object) $this->sources->notSent($listing, ['special_price', ...array_keys($this->extras->fields((string) $listing->platform)), ...array_column($attributes, 'key')]),
            'itemLevel' => OnlineProductFields::ITEM_LEVEL,
            'maxImages' => OnlineProductFields::MAX_IMAGES[$listing->platform] ?? 9,
            // the platform's extra fields: editable ones, and the rest of the API response to show
            'extraFields' => collect($this->extras->fields((string) $listing->platform))
                ->map(fn ($f, $key) => ['key' => $key, 'label' => $f['label'], 'type' => $f['type'], 'options' => $f['options'] ?? null])
                ->values()->all(),
            'extraSections' => $this->extras->sections($listing, $detail),
            'raw' => $detail?->raw,
            'draft' => $draft ? [
                'values' => $draft->values,
                'base' => $draft->base,
                // the store has changed since the field was edited
                'conflicts' => collect($draft->values)->keys()
                    ->filter(fn ($key) => $this->fields->differs($key, $draft->base[$key] ?? null, $store[$key] ?? null))
                    ->values()->all(),
                'updated_by' => $draft->updater?->name,
                'updated_at' => $draft->updated_at?->toIso8601String(),
            ] : null,
            'pimProduct' => $listing->product ? ['id' => $listing->product->id, 'sku' => $listing->product->sku] : null,
            'can' => [
                'edit' => $this->canEdit($user, $listing),
                'openPim' => $user->hasPermission('products', 'list_products') || $user->hasPermission('work_grids', 'view_products'),
            ],
        ];
    }
}
