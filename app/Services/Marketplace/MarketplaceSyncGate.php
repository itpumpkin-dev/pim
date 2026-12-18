<?php

namespace App\Services\Marketplace;

use App\Models\Attribute;
use App\Models\Brand;
use App\Models\LazadaAttributeMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\ProductValue;
use App\Models\SalesPlatformShop;
use App\Services\WooCommerce\WooCommerceSiteMappings;
use Illuminate\Support\Facades\DB;

/**
 * The "is this product actually ready to push to {platform}?" checks, shared
 * between ProductController's synchronous pre-flight (fail fast before even
 * queuing a job — see queueMarketplaceSync()) and the auto-sync path (see
 * AutoSyncProductToMarketplaceJob), which needs the exact same category/brand
 * gating but has no HTTP request to return a 422 from — it just skips the
 * auto-push silently and leaves the real error for the user to discover the
 * next time they push manually.
 *
 * Moved out of ProductController verbatim (was hasMarketplaceCategoryMapped()/
 * hasMarketplaceBrandMapped()) rather than duplicated, so the two call sites
 * can't drift out of sync with each other.
 */
class MarketplaceSyncGate
{
    /**
     * เช็คแบบเดียวกับที่ Shopee/Lazada/TikTok/WooCommerceProductSyncService::
     * resolve*CategoryId() ใช้จริงตอน build payload: ใช้ค่า override เฉพาะสินค้า
     * (products.{platform}_category_id) ถ้ามี ไม่งั้น fallback ไปดูว่า
     * PIM category ที่สินค้าผูกอยู่ มี mapping ของ platform นี้หรือเปล่า
     */
    public function categoryMapped(Product $product, string $platform, ?SalesPlatformShop $shop = null): bool
    {
        if ($siteId = $this->otherWooCommerceSite($platform, $shop)) {
            $mappings = app(WooCommerceSiteMappings::class);

            return $mappings->productOverride($siteId, $product->id)['category'] !== null
                || $mappings->categoryMap($siteId, $product->categories()->pluck('categories.id'))->isNotEmpty();
        }

        $column = "{$platform}_category_id";
        if ($product->{$column}) {
            return true;
        }

        return $product->categories()->whereNotNull($column)->exists();
    }

    /**
     * เช็คแบบเดียวกับที่ mappedBrandOptionId() (ResolvesProductAttributeValues
     * trait ที่ sync service ทุกตัวใช้ตอน build payload จริง) ใช้: ค่า override
     * เฉพาะสินค้า (products.{platform}_brand_id) ถ้ามี ไม่งั้น fallback ไปดูว่า
     * ค่า attribute `pbrand` ของสินค้านี้ ชี้ไปที่ Brand (ตาราง `brands` — master
     * จริงตั้งแต่ migration create_brands_table) ที่มี mapping ของ platform นี้
     * หรือเปล่า
     *
     * เดิมเช็คที่ attribute_options.{platform}_brand_id แทน — คอลัมน์ที่ไม่มีวัน
     * ถูกเขียนอีกต่อไปตั้งแต่ brands กลายเป็น master (ดู
     * MasterAttributeOptionSync::brandRow()'s docblock ที่บอกไว้ตรงๆ ว่า
     * marketplace brand id "ไม่เกี่ยวกับตัวเลือกใน select field เลย" —
     * BrandController/ResolvesProductAttributeValues อ่านตรงจาก brands โดยไม่
     * ผ่าน AttributeOption แล้ว) ทำให้ gate นี้ปฏิเสธ push อยู่เสมอแม้
     * mappedBrandOptionId() จะ resolve แบรนด์ได้จริงและ preview ก็โชว์ค่าถูกต้อง
     * — เจอจริงจาก error "This product has no shopee brand set" ทั้งที่ preview
     * เห็นแบรนด์ชัดเจน แก้ให้เช็คตาราง brands ตรงๆ แบบเดียวกับ
     * mappedBrandOptionId() แล้ว
     *
     * Lazada เท่านั้น: มีอีกเส้นทางหนึ่งที่ทำให้ brand resolve ได้โดยไม่ต้องพึ่งหน้า
     * Master Brand เลย — แอดมิน map PIM attribute ตรงเข้ากับ Lazada attribute
     * ชื่อ `brand` ผ่านหน้า Attribute Mapping ทั่วไปแทนได้ (ดู
     * LazadaProductSyncService::buildPayload()'s $brandName ที่ยอมรับทั้งสอง
     * เส้นทางแล้ว)
     */
    public function brandMapped(Product $product, string $platform, ?SalesPlatformShop $shop = null): bool
    {
        if ($siteId = $this->otherWooCommerceSite($platform, $shop)) {
            $mappings = app(WooCommerceSiteMappings::class);
            if ($mappings->productOverride($siteId, $product->id)['brand'] !== null) {
                return true;
            }
            $brandCode = ProductValue::where('product_id', $product->id)->where('attribute_id', Attribute::idForCode('pbrand'))
                ->whereNull('channel_id')->whereNull('locale_id')->value('value');
            $brandId = $brandCode ? Brand::where('code', $brandCode)->value('id') : null;

            return $brandId !== null && $mappings->brandMap($siteId, [$brandId])->isNotEmpty();
        }

        $column = "{$platform}_brand_id";
        if ($product->{$column}) {
            return true;
        }

        $pbrandAttributeId = Attribute::idForCode('pbrand');
        if ($pbrandAttributeId) {
            $brandCode = ProductValue::where('product_id', $product->id)
                ->where('attribute_id', $pbrandAttributeId)
                ->whereNull('channel_id')
                ->whereNull('locale_id')
                ->value('value');

            if ($brandCode && Brand::where('code', $brandCode)->whereNotNull($column)->exists()) {
                return true;
            }

            // TikTok, uniquely among these four, can create a brand via API
            // (TikTokClient::createCustomBrand()) — see
            // TikTokProductSyncService::ensureTikTokBrandMapped(), called
            // right before buildPayload() on every push. So a Brand row
            // existing for this pbrand code is enough to let the push
            // proceed even with no tiktok_brand_id mapped yet; push() fills
            // that mapping in itself instead of failing here the way the
            // whereNotNull($column) check above requires for every other
            // platform.
            if ($platform === 'tiktok' && $brandCode && Brand::where('code', $brandCode)->exists()) {
                return true;
            }
        }

        if ($platform === 'lazada') {
            $mappingAttributeIds = LazadaAttributeMapping::where('target_field', 'lazada_attribute')
                ->where('lazada_attribute_name', 'brand')
                ->pluck('attribute_id');

            if ($mappingAttributeIds->isNotEmpty()
                && ProductValue::where('product_id', $product->id)
                    ->whereIn('attribute_id', $mappingAttributeIds)
                    ->whereNotNull('value')
                    ->where('value', '!=', '')
                    ->exists()
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * กติกา "push ต้องผ่าน Product Matching ก่อน": สินค้านี้รู้จักบนร้านนี้แล้ว
     * หรือยัง — ถ้ายัง การ push จะไปสร้าง listing ใหม่บน platform ซึ่งต้องให้
     * ผู้ใช้ยืนยันเองว่า "เป็นสินค้าใหม่จริง" (confirm_new_listing) ไม่งั้นเสี่ยง
     * สร้างซ้ำกับ listing เดิมที่แค่ยังไม่ได้จับคู่ (Lazada/WooCommerce หา
     * listing เดิมด้วย SKU เท่านั้น — seller SKU ไม่ตรงก็สร้างใหม่ทันที)
     *
     * "รู้จักแล้ว" = อย่างใดอย่างหนึ่ง:
     *  - มี listing บนร้านนี้ผูกตรงกับสินค้า/variant ของมัน (product_id —
     *    ไม่นับการเป็นส่วนหนึ่งของ bundle เพราะ bundle เป็นคนละ item กัน)
     *  - PIM มี platform_item_id ของร้านนี้ cache ไว้แล้ว
     *  - เคย push จาก PIM ไปร้านนี้สำเร็จมาแล้ว (ProductMarketplaceSyncJob
     *    completed) — Lazada/WooCommerce ไม่ cache platform_item_id ตอน push
     *
     * @param  iterable<SalesPlatformShop>|null  $shops  null = ทุกร้าน
     * @return list<int> ids ของร้าน (ใน $shops) ที่สินค้านี้รู้จักแล้ว
     */
    public function knownShopIds(Product $product, ?iterable $shops = null): array
    {
        $productIds = Product::where('id', $product->id)->orWhere('parent_id', $product->id)->pluck('id')->all();
        $shopIds = $shops === null ? null : collect($shops)->map(fn ($s) => (int) ($s instanceof SalesPlatformShop ? $s->id : $s))->all();
        $scope = fn ($q, string $column) => $shopIds === null ? $q : $q->whereIn($column, $shopIds);

        return collect()
            ->merge($scope(MarketplaceListing::query(), 'sales_platform_shop_id')
                ->whereIn('product_id', $productIds)->whereNull('ignored_at')->pluck('sales_platform_shop_id'))
            ->merge($scope(DB::table('product_platform_shops'), 'sales_platform_shop_id')
                ->where('product_id', $product->id)->whereNotNull('platform_item_id')->pluck('sales_platform_shop_id'))
            ->merge($scope(ProductMarketplaceSyncJob::query(), 'sales_platform_shop_id')
                ->where('product_id', $product->id)->where('action', 'push')->where('status', 'completed')->pluck('sales_platform_shop_id'))
            ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    public function knownOnShop(Product $product, SalesPlatformShop $shop): bool
    {
        return $this->knownShopIds($product, [$shop]) !== [];
    }

    /**
     * A WooCommerce shop on a site other than the primary: its mappings live in the per-site tables
     * (WooCommerceSiteMappings), not the {platform}_*_id columns checked for everything else.
     */
    private function otherWooCommerceSite(string $platform, ?SalesPlatformShop $shop): ?int
    {
        $siteId = $shop?->woocommerce_site_id;
        if ($platform !== 'woocommerce' || ! $siteId) {
            return null;
        }

        return app(WooCommerceSiteMappings::class)->isPrimary($siteId) ? null : $siteId;
    }
}
