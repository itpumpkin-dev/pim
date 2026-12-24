<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceNewListingDraft;
use App\Models\Product;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WorkGridView;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Catalog\WorkGridService;
use App\Services\Marketplace\Listings\NewOnlineProduct;
use App\Services\Marketplace\Listings\OnlineProductExtras;
use App\Services\Marketplace\Listings\OnlineProductFields;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * มาสเตอร์สินค้าออนไลน์ — สร้างสินค้าใหม่บนหน้าร้าน, from the E-Commerce work grid's "สร้างสินค้า":
 * a shop, the PIM product (รหัสสินค้า), and the platform's own category and brand → a draft (MarketplaceNewListingDraft) with what PIM has for it, then its edit page with the
 * platform category's attributes and options (NewOnlineProduct). Nothing is sent to the platform
 * from here; the category's attributes are read from it when the category was never synced.
 *
 * Only shops the user can access, on platforms they may push to; a product already on the shop
 * (a listing of it) is not new there.
 */
class OnlineProductCreateController extends Controller
{
    private const PLATFORM_LABEL = ['lazada' => 'Lazada', 'shopee' => 'Shopee', 'tiktok' => 'TikTok', 'woocommerce' => 'WooCommerce'];

    public function __construct(private readonly NewOnlineProduct $new, private readonly OnlineProductExtras $extras, private readonly WorkGridService $grids) {}

    /** @var array<int, bool> */
    private array $editsGrid = [];

    /** the shops the user may create a product on, and the drafts not sent yet */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();
        $shops = $this->shops($user);

        return response()->json([
            'shops' => $shops->map(fn (SalesPlatformShop $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'platform' => NewOnlineProduct::platformOf($s),
                'platform_label' => self::PLATFORM_LABEL[NewOnlineProduct::platformOf($s)] ?? '',
            ])->values(),
            'drafts' => $this->draftRows($user, 200, $shops, detailed: false),
        ]);
    }

    /**
     * The new products' drafts not sent yet, on the shops the user may create on (and so open),
     * newest change first — also the ฉบับร่างสินค้า table of ค้นหารายการสินค้ามาร์เกตเพลส.
     *
     * @param  Collection<int, SalesPlatformShop>|null  $shops  shops() of the user, when already known
     * @param  bool  $detailed  also the platform's category / brand names (a query each)
     * @return list<array<string, mixed>>
     */
    public function draftRows(User $user, ?int $limit = null, ?Collection $shops = null, bool $detailed = true): array
    {
        $shops ??= $this->shops($user);
        $drafts = MarketplaceNewListingDraft::with(['shop:id,name', 'product:id,sku', 'category', 'brand', 'creator:id,username,first_name,last_name', 'updater:id,username,first_name,last_name'])
            ->whereIn('sales_platform_shop_id', $shops->pluck('id'))
            ->latest('updated_at')
            ->when($limit, fn ($q) => $q->limit($limit))
            ->get();
        $names = ProductNameLookup::names($drafts->pluck('product_id'));
        // drafts share categories / brands: each name looked up once
        $categoryNames = $brandNames = [];
        $categoryName = function (string $platform, string $id) use (&$categoryNames) {
            return $categoryNames["{$platform}:{$id}"] ??= $this->new->platformCategoryName($platform, $id) ?? $id;
        };
        $brandName = function (string $platform, string $id) use (&$brandNames) {
            return $brandNames["{$platform}:{$id}"] ??= $this->new->platformBrandName($platform, $id) ?? $id;
        };

        return $drafts->map(fn (MarketplaceNewListingDraft $d) => [
            'id' => $d->id,
            'sku' => $d->product?->sku,
            'name' => $d->values['name'] ?? $names[$d->product_id] ?? null,
            'platform' => $d->platform,
            'platform_label' => self::PLATFORM_LABEL[$d->platform] ?? $d->platform,
            'shop' => $d->shop?->name,
            // the platform's category / brand the product goes up with, and the PIM ones they came from
            'platform_category' => $detailed && $d->platform_category_id ? $categoryName($d->platform, (string) $d->platform_category_id) : null,
            'platform_brand' => $detailed && $d->platform_brand_id ? $brandName($d->platform, (string) $d->platform_brand_id) : null,
            'category' => $d->category?->name,
            'brand' => $d->brand?->name,
            'created_by' => $d->creator?->name,
            'created_at' => $d->created_at?->toIso8601String(),
            'updated_by' => $d->updater?->name,
            'updated_at' => $d->updated_at?->toIso8601String(),
        ])->values()->all();
    }

    /** the pickers of the create dialog: PIM products, and the categories / brands bound to the shop's platform */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:product,category,brand'],
            'shop_id' => ['required', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        [$shop, $platform] = $this->shop($request->user(), (int) $data['shop_id']);
        $q = trim((string) ($data['q'] ?? ''));
        $like = '%'.addcslashes($q, '%_\\').'%';

        if ($data['type'] === 'product') {
            if (mb_strlen($q) < 2) {
                return response()->json([]);
            }
            $products = Product::query()
                ->where(fn ($w) => $w->where('sku', 'ilike', $like)
                    ->orWhereExists(fn ($e) => $e->from('product_values as pv')
                        ->join('attributes as a', 'a.id', '=', 'pv.attribute_id')
                        ->whereColumn('pv.product_id', 'products.id')
                        ->where('a.code', 'pname')
                        ->where('pv.value', 'ilike', $like)))
                ->orderByRaw('case when sku ilike ? then 0 else 1 end', [$q.'%'])
                ->orderBy('sku')
                ->limit(20)
                ->get(['id', 'sku', 'type', 'enabled']);
            $names = ProductNameLookup::names($products->pluck('id'));
            $listed = MarketplaceListing::where('sales_platform_shop_id', $shop->id)->whereIn('product_id', $products->pluck('id'))->pluck('product_id')->flip();
            $drafts = MarketplaceNewListingDraft::where('sales_platform_shop_id', $shop->id)->whereIn('product_id', $products->pluck('id'))->pluck('id', 'product_id');

            return response()->json($products->map(fn (Product $p) => [
                'id' => $p->id,
                'code' => $p->sku,
                'name' => $names[$p->id] ?? '',
                // already on the shop: not new there
                'listed' => isset($listed[$p->id]),
                'draft_id' => $drafts[$p->id] ?? null,
                'configurable' => $p->type === 'configurable',
                'disabled' => ! $p->enabled,
            ])->values());
        }

        return response()->json($data['type'] === 'category'
            ? $this->new->searchCategories($shop, $platform, $q)
            : $this->new->searchBrands($shop, $platform, $q));
    }

    /** the platform category / brand a push of the product would use (the dialog starts with them) */
    public function suggest(Request $request): JsonResponse
    {
        $data = $request->validate(['shop_id' => ['required', 'integer'], 'product_id' => ['required', 'integer']]);
        [$shop, $platform] = $this->shop($request->user(), (int) $data['shop_id']);
        $product = Product::findOrFail($data['product_id']);

        return response()->json($this->new->suggestions($product, $shop, $platform));
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'shop_id' => ['required', 'integer'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            // the platform's own (ids as text: TikTok's don't fit a JavaScript number)
            'category_id' => ['required', 'string', 'max:64'],
            'brand_id' => ['required', 'string', 'max:64'],
        ], [], ['shop_id' => 'ร้านค้า', 'product_id' => 'รหัสสินค้า', 'category_id' => 'หมวดหมู่', 'brand_id' => 'แบรนด์']);
        [$shop, $platform] = $this->shop($user, (int) $data['shop_id']);
        $product = Product::findOrFail($data['product_id']);

        $existing = MarketplaceNewListingDraft::where('product_id', $product->id)->where('sales_platform_shop_id', $shop->id)->first();
        if ($existing) {
            return to_route('catalog.onlineProducts.new.edit', $existing)->with('success', 'สินค้านี้มีร่างสำหรับร้านนี้อยู่แล้ว — เปิดร่างเดิม');
        }
        if (MarketplaceListing::where('sales_platform_shop_id', $shop->id)->where('product_id', $product->id)->exists()) {
            throw ValidationException::withMessages(['product_id' => "{$product->sku} มีอยู่บนร้าน {$shop->name} แล้ว — แก้ไขจากรายการเดิมในตารางงานแทน"]);
        }
        if (! $product->enabled) {
            throw ValidationException::withMessages(['product_id' => "{$product->sku} ปิดการเผยแพร่อยู่ใน PIM — เปิดก่อนจึงจะสร้างบนหน้าร้านได้"]);
        }
        if ($product->type === 'configurable') {
            throw ValidationException::withMessages(['product_id' => "{$product->sku} เป็นสินค้าแบบมีตัวเลือก — ยังสร้างจากที่นี่ไม่ได้ เลือกรหัสของตัวเลือกแต่ละตัวแทน"]);
        }
        $categoryId = (string) $data['category_id'];
        $brandId = (string) $data['brand_id'];
        $label = self::PLATFORM_LABEL[$platform];
        if (! $this->new->isCategory($shop, $platform, $categoryId)) {
            throw ValidationException::withMessages(['category_id' => "ไม่พบหมวดหมู่นี้ใน {$label} (ต้องเป็นหมวดหมู่ย่อยสุด)"]);
        }
        if (! $this->new->isBrand($shop, $platform, $brandId)) {
            throw ValidationException::withMessages(['brand_id' => "ไม่พบแบรนด์นี้ใน {$label}"]);
        }

        $warning = $this->syncAttributes($platform, $categoryId, force: false);
        $attributes = $this->new->attributes($platform, $categoryId);

        try {
            $draft = MarketplaceNewListingDraft::create([
                'sales_platform_shop_id' => $shop->id,
                'platform' => $platform,
                'product_id' => $product->id,
                // the PIM ones bound to them, if any
                'category_id' => $this->new->boundPimCategory($shop, $platform, $categoryId)?->id,
                'brand_id' => $this->new->boundPimBrand($shop, $platform, $brandId)?->id,
                'platform_category_id' => $categoryId,
                'platform_brand_id' => $brandId,
                'values' => $this->new->prefill($product, $shop, $platform, $categoryId, $attributes),
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            // made for the same product + shop at the same moment: that one
            $draft = MarketplaceNewListingDraft::where('product_id', $product->id)->where('sales_platform_shop_id', $shop->id)->firstOrFail();
        }

        return to_route('catalog.onlineProducts.new.edit', $draft)->with($warning ? 'error' : 'success', $warning
            ?? 'สร้างร่างสินค้าใหม่แล้ว — เติมข้อมูลให้ครบแล้วบันทึก (ยังไม่ได้ส่งขึ้นหน้าร้าน)');
    }

    public function edit(Request $request, MarketplaceNewListingDraft $draft): Response
    {
        $shop = $this->authorizeDraft($request->user(), $draft);
        $draft->loadMissing(['product', 'category', 'brand', 'creator', 'updater']);
        $platform = $draft->platform;
        $names = ProductNameLookup::names([$draft->product_id]);

        return Inertia::render('catalog/online-products/new-edit', [
            'draft' => [
                'id' => $draft->id,
                'platform' => $platform,
                'platform_label' => self::PLATFORM_LABEL[$platform] ?? $platform,
                'shop' => $shop->name,
                'product' => ['id' => $draft->product_id, 'sku' => $draft->product?->sku, 'name' => $names[$draft->product_id] ?? null],
                'category' => $draft->category?->name,
                'platform_category' => $this->new->platformCategoryName($platform, $draft->platform_category_id) ?? $draft->platform_category_id,
                'brand' => $draft->brand?->name,
                'platform_brand' => $this->new->platformBrandName($platform, $draft->platform_brand_id) ?? $draft->platform_brand_id,
                'values' => (object) ($draft->values ?? []),
                'created_by' => $draft->creator?->name,
                'created_at' => $draft->created_at?->toIso8601String(),
                'updated_by' => $draft->updater?->name,
                'updated_at' => $draft->updated_at?->toIso8601String(),
            ],
            'attributes' => $this->new->attributes($platform, $draft->platform_category_id),
            'attributesSynced' => $this->new->attributesSynced($platform, $draft->platform_category_id),
            'extraFields' => collect($this->extras->fields($platform))
                ->map(fn ($f, $key) => ['key' => $key, 'label' => $f['label'], 'type' => $f['type'], 'options' => $f['options'] ?? null])
                ->values()->all(),
            'maxImages' => OnlineProductFields::MAX_IMAGES[$platform] ?? 9,
            'can' => ['openPim' => $request->user()->hasPermission('products', 'list_products')],
        ]);
    }

    public function update(Request $request, MarketplaceNewListingDraft $draft): RedirectResponse
    {
        $user = $request->user();
        $this->authorizeDraft($user, $draft);
        $request->validate([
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
            'values.short_description' => ['nullable', 'string', 'max:100000'],
            'values.condition' => ['nullable', 'in:NEW,USED'],
            'values.pre_order' => ['nullable', 'in:0,1'],
            'values.days_to_ship' => ['nullable', 'integer', 'min:1', 'max:90'],
            'values.is_cod_allowed' => ['nullable', 'in:0,1'],
        ]);
        // raw: an attribute key (`attr:{id}`) may hold a "." that dot-notation rules would split on
        $values = (array) $request->input('values', []);
        $attributes = collect($this->new->attributes($draft->platform, $draft->platform_category_id))->keyBy('key');
        $allowed = array_flip(array_merge(
            ['name', 'description', 'images', 'price', 'special_price', 'weight', 'length', 'width', 'height'],
            array_keys($this->extras->fields($draft->platform)),
            $attributes->keys()->all(),
        ));
        $clean = [];
        foreach ($values as $key => $value) {
            if (! isset($allowed[$key])) {
                continue;
            }
            if ($value !== null && (! is_scalar($value) || mb_strlen((string) $value) > 100000)) {
                throw ValidationException::withMessages(['values' => "ค่าของ {$key} ไม่ถูกต้อง"]);
            }
            $clean[$key] = $value === null ? null : (string) $value;
            $attribute = $attributes->get($key);
            if ($attribute && $clean[$key] !== null && $clean[$key] !== '' && ! $this->new->isValueOf($attribute, $clean[$key])) {
                throw ValidationException::withMessages(["values.{$key}" => "ค่าของ {$attribute['name']} ไม่ใช่ตัวเลือกของ ".(self::PLATFORM_LABEL[$draft->platform] ?? $draft->platform)]);
            }
        }
        if (array_key_exists('images', $clean)) {
            $this->validateImages($draft->platform, $clean['images']);
            $clean['images'] = OnlineProductFields::encodeImages(OnlineProductFields::decodeImages($clean['images']));
        }

        // an attribute the category no longer has (its attributes fetched again) goes
        $merged = array_filter(
            array_merge($draft->values ?? [], $clean),
            fn ($v, $k) => $v !== null && $v !== '' && (! str_starts_with((string) $k, 'attr:') || $attributes->has($k)),
            ARRAY_FILTER_USE_BOTH,
        );
        $draft->forceFill(['values' => $merged, 'updated_by' => $user->id])->save();

        return back()->with('success', 'บันทึกร่างแล้ว — ยังไม่ได้ส่งขึ้นหน้าร้าน');
    }

    public function destroy(Request $request, MarketplaceNewListingDraft $draft): RedirectResponse
    {
        $this->authorizeDraft($request->user(), $draft);
        $draft->delete();
        Storage::disk('public')->deleteDirectory("online-products/new-{$draft->id}");

        return to_route('catalog.workGrids.index')->with('success', 'ทิ้งร่างสินค้าใหม่แล้ว');
    }

    public function uploadImage(Request $request, MarketplaceNewListingDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request->user(), $draft);
        $file = $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']])['image'];
        $path = $file->store("online-products/new-{$draft->id}", 'public');

        return response()->json(['url' => url(Storage::url($path))]);
    }

    /** reads the category's attributes from the platform again (a read) */
    public function refreshAttributes(Request $request, MarketplaceNewListingDraft $draft): RedirectResponse
    {
        $this->authorizeDraft($request->user(), $draft);
        $warning = $this->syncAttributes($draft->platform, $draft->platform_category_id, force: true);

        return back()->with($warning ? 'error' : 'success', $warning ?? 'ดึงแอตทริบิวต์ของหมวดหมู่ล่าสุดจากแพลตฟอร์มแล้ว');
    }

    /** @return ?string what went wrong, in Thai */
    private function syncAttributes(string $platform, string $categoryId, bool $force): ?string
    {
        if (! $force && $this->new->attributesSynced($platform, $categoryId)) {
            return null;
        }
        try {
            $this->new->syncAttributes($platform, $categoryId);
        } catch (\Throwable $e) {
            report($e);

            return 'ดึงแอตทริบิวต์ของหมวดหมู่จากแพลตฟอร์มไม่สำเร็จ: '.$e->getMessage();
        }

        return null;
    }

    private function validateImages(string $platform, ?string $value): void
    {
        if ($value === null || $value === '') {
            return; // not required until it is sent
        }
        $list = json_decode($value, true);
        $max = OnlineProductFields::MAX_IMAGES[$platform] ?? 9;
        $error = match (true) {
            ! is_array($list) || ! array_is_list($list) => 'รายการรูปภาพไม่ถูกต้อง',
            count($list) > $max => "รูปภาพได้ไม่เกิน {$max} รูปบน ".(self::PLATFORM_LABEL[$platform] ?? $platform),
            collect($list)->contains(fn ($u) => ! is_string($u) || ! preg_match('#^https?://#i', $u)) => 'รูปภาพต้องเป็นลิงก์ http(s)',
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['values.images' => $error]);
        }
    }

    /** @return Collection<int, SalesPlatformShop> */
    private function shops(User $user): Collection
    {
        return SalesPlatformShop::with('platform')->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (SalesPlatformShop $s) => $this->mayCreateOn($user, $s))
            ->sortBy(fn (SalesPlatformShop $s) => [array_search(NewOnlineProduct::platformOf($s), NewOnlineProduct::PLATFORMS, true), $s->name])
            ->values();
    }

    private function mayCreateOn(User $user, SalesPlatformShop $shop): bool
    {
        $platform = NewOnlineProduct::platformOf($shop);

        return $platform !== null && $user->canAccessShop($shop) && $user->hasPermission("marketplace_{$platform}", "push_products_{$platform}")
            && $this->editsAnEcommerceGrid($user);
    }

    /** "สร้างสินค้า" is the E-Commerce grid's: some E-Commerce grid at Edit or up (a View-only user doesn't create) */
    private function editsAnEcommerceGrid(User $user): bool
    {
        return $this->editsGrid[$user->id] ??= WorkGridView::where('is_ecommerce', true)->get()
            ->contains(fn (WorkGridView $view) => $this->grids->allows($user, $view, 'edit'));
    }

    /** @return array{0: SalesPlatformShop, 1: string} */
    private function shop(?User $user, int $shopId): array
    {
        $shop = SalesPlatformShop::with('platform')->find($shopId);
        abort_unless($user && $shop && $shop->is_active && $this->mayCreateOn($user, $shop), 403);

        return [$shop, NewOnlineProduct::platformOf($shop)];
    }

    private function authorizeDraft(?User $user, MarketplaceNewListingDraft $draft): SalesPlatformShop
    {
        $shop = $draft->shop()->with('platform')->first();
        abort_unless($user && $shop && $this->mayCreateOn($user, $shop), 403);

        return $shop;
    }
}
