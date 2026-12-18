<?php

namespace App\Services\Marketplace;

use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Locale;
use App\Models\Product;
use App\Models\ProductValue;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\Catalog\EffectiveFamilyAttributeResolver;
use Illuminate\Support\Collection;

/**
 * Shared by LazadaProductSyncService and ShopeeProductSyncService — resolving
 * one of our own attribute values for a product/channel has nothing
 * marketplace-specific about it, so both platforms' buildPayload() reuse this
 * exact lookup rather than each keeping their own copy.
 */
trait ResolvesProductAttributeValues
{
    /**
     * Off by default: a long read-only run over many products (LazadaBulkEditFiller) turns it on so
     * attribute / locale / family lookups and each product's stored values are read once per
     * instance instead of once per mapped attribute (~580 queries a product otherwise). Not for
     * an instance that writes product values or categories and then reads them back.
     */
    private bool $rememberLookups = false;

    /** @var array<string, mixed> */
    private array $lookupMemo = [];

    public function rememberLookups(): static
    {
        $this->rememberLookups = true;

        return $this;
    }

    private function memo(string $key, callable $resolve): mixed
    {
        if (! $this->rememberLookups) {
            return $resolve();
        }

        return array_key_exists($key, $this->lookupMemo) ? $this->lookupMemo[$key] : ($this->lookupMemo[$key] = $resolve());
    }

    /**
     * Shared lookup behind attributeValue()/attributeImageUrls() below —
     * resolves one attribute's stored value for this product/channel/locale
     * and runs it through AttributeValueFormatter, which is what turns a
     * `gallery` attribute's raw JSON path array into a list of public URLs
     * (everything else stays a plain scalar).
     */
    private function resolveFormattedAttributeValue(Product $product, string $attributeCode, ?int $channelId, ?string $localeCode = null): mixed
    {
        $attribute = $this->memo("attribute:{$attributeCode}", fn () => Attribute::where('code', $attributeCode)->first());
        if (! $attribute) {
            return null;
        }

        $localeId = $attribute->is_locale_based && $localeCode
            ? $this->memo("locale:{$localeCode}", fn () => Locale::where('code', $localeCode)->value('id'))
            : null;

        // ตั้งแต่ 1 attribute อยู่ได้หลาย attribute_group_id พร้อมกัน (ดู
        // migration 2026_09_23_000001_add_attribute_group_id_to_product_values_table)
        // ตัวนี้อาจมีมากกว่า 1 แถวต่อ product+channel+locale แล้ว — marketplace
        // sync ยังไม่รองรับ "หลายค่า" ต่อ attribute เดียว (field mapping เป็น
        // attribute เดียวตัวเดียวเสมอ) เลยเลือก "ค่าหลัก" แบบ deterministic
        // เดียวกับทุกจุดที่ยังไม่ group-aware แทนที่จะปล่อยให้ DB สุ่มคืนแถวไหน
        // มาก่อนก็ได้ — ดู primaryGroupIdFor()
        $resolver = app(EffectiveFamilyAttributeResolver::class);
        $familyIds = $this->memo("families:{$product->id}", fn () => $resolver->effectiveFamilyIds($product));
        $groupId = $this->memo('group:'.implode(',', $familyIds).":{$attribute->id}", fn () => $resolver->primaryGroupIdFor($attribute->id, $familyIds));

        $lookup = $this->rememberLookups
            ? function (?int $forChannelId, ?int $forLocaleId) use ($product, $attribute, $groupId) {
                // every stored value of the product, read once
                $values = $this->memo("values:{$product->id}", fn () => ProductValue::where('product_id', $product->id)
                    ->get(['attribute_id', 'attribute_group_id', 'channel_id', 'locale_id', 'value'])
                    ->mapWithKeys(fn ($v) => ["{$v->attribute_id}|{$v->attribute_group_id}|{$v->channel_id}|{$v->locale_id}" => $v->value])
                    ->all());

                return $values["{$attribute->id}|{$groupId}|{$forChannelId}|{$forLocaleId}"] ?? null;
            }
        : fn (?int $forChannelId, ?int $forLocaleId) => ProductValue::where('product_id', $product->id)
            ->where('attribute_id', $attribute->id)
            ->where('attribute_group_id', $groupId)
            ->where('channel_id', $forChannelId)
            ->where('locale_id', $forLocaleId)
            ->value('value');

        $raw = $lookup($attribute->is_channel_based ? $channelId : null, $localeId);

        // A channel with no value of its own falls back to the product's
        // Default (channel_id = null) — set via the Edit Product page's
        // "Default (All Channels)" scope, so it actually acts as a default
        // instead of just being data nobody reads.
        if ($raw === null && $attribute->is_channel_based && $channelId !== null) {
            $raw = $lookup(null, $localeId);
        }

        // แถว locale_id = NULL คือเนื้อหาภาษาไทย (bulk import เขียนลงแถวนี้เสมอ — ดู
        // ProductController::foldGlobalValueIntoThai()) ถ้าไม่มีแถว th ของตัวเองให้ใช้แถวนี้แทน
        // ไม่งั้นสินค้าที่ import มาจะ push ชื่อ/รายละเอียดว่าง ภาษาอื่น (en ฯลฯ) ไม่ fallback
        // ไม่งั้นจะส่งข้อความไทยไปในช่องภาษาอังกฤษ
        if ($raw === null && $localeId !== null && $localeCode === 'th') {
            $raw = $lookup($attribute->is_channel_based ? $channelId : null, null);

            if ($raw === null && $attribute->is_channel_based && $channelId !== null) {
                $raw = $lookup(null, null);
            }
        }

        return AttributeValueFormatter::format($attribute, $raw);
    }

    private function attributeValue(Product $product, string $attributeCode, ?int $channelId, ?string $localeCode = null): ?string
    {
        $formatted = $this->resolveFormattedAttributeValue($product, $attributeCode, $channelId, $localeCode);

        return is_array($formatted) ? ($formatted[0] ?? null) : $formatted;
    }

    /**
     * Every image URL for a `gallery`-type attribute (empty array if the
     * product has none) — unlike attributeValue(), which only ever returns
     * the first item of an array-shaped value, marketplace pushes need the
     * whole set to list more than one product image.
     */
    private function attributeImageUrls(Product $product, string $attributeCode, ?int $channelId): array
    {
        $formatted = $this->resolveFormattedAttributeValue($product, $attributeCode, $channelId);

        if (is_array($formatted)) {
            return array_values(array_filter($formatted));
        }

        return $formatted !== null && $formatted !== '' ? [$formatted] : [];
    }

    /**
     * Every image URL to push for this product/channel — the `pgallery`
     * attribute's full list when the product has one, falling back to the
     * legacy single-image `pimage` attribute for products not yet given any
     * gallery images. Shared by Lazada/Shopee/TikTok's buildPayload(), which
     * each used to read `pimage` alone and only ever send 1 image.
     */
    private function resolveProductImageUrls(Product $product, ?int $channelId): array
    {
        $galleryUrls = $this->attributeImageUrls($product, 'pgallery', $channelId);
        if (! empty($galleryUrls)) {
            return $galleryUrls;
        }

        $single = $this->attributeValue($product, 'pimage', $channelId);

        return $single ? [$single] : [];
    }

    /**
     * Single-value marketplace push fields (name/price/qty/weight/length/
     * width/height/description/video/...) — "first match wins": walks every
     * attribute an admin has mapped to $targetField (any of
     * WooCommerceAttributeMapping/ShopeeAttributeMapping/
     * LazadaAttributeMapping/TikTokAttributeMapping — they all share this
     * same `target_field` + `attribute` shape), in sort_order, and returns
     * the first one with an actual value for this product.
     *
     * Used to live as four near-identical private copies, one per
     * *ProductSyncService — consolidated here after the copies drifted (one
     * still hardcoded `localeCode: 'th'` while the others took it as a
     * parameter) and one of them shipped with a `if ($value)` truthy check
     * that silently dropped a legitimately-mapped "0" value (e.g. a real
     * zero weight/dimension) — explicit null/empty check here instead, so
     * that class of bug can't recur per-copy.
     *
     * @param  Collection<int, object{target_field: ?string, attribute: ?Attribute}>  $mappings
     */
    private function resolveMappedField(Collection $mappings, string $targetField, Product $product, ?int $channelId, ?string $localeCode = null): ?string
    {
        foreach ($mappings->where('target_field', $targetField) as $mapping) {
            if (! $mapping->attribute) {
                continue;
            }

            $value = $this->attributeValue($product, $mapping->attribute->code, $channelId, $localeCode);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Marketplace brand id (e.g. shopee_brand_id/lazada_brand_id/
     * tiktok_brand_id/woocommerce_brand_id) mapped to this product's
     * `pbrand` attribute value's Brand row — null if the product has no
     * `pbrand` value set, or that brand has no mapping for this platform's
     * $column yet. Shared by every {Platform}ProductSyncService's
     * resolve*BrandId(), each of which prefers a per-product override
     * (products.{platform}_brand_id) over this shared, brand-level default
     * when the product has one of its own.
     *
     * Looks up by Brand.code (not id) — matches how `pbrand`'s ProductValue
     * is stored (ProductValue.value = Brand.code, mirrored from this same
     * code into the attribute's AttributeOption rows — see
     * MasterAttributeOptionSync). Used to read straight from `brands`
     * instead of `attribute_options` (brands table is the master since
     * migration create_brands_table).
     */
    private function mappedBrandOptionId(Product $product, string $column): ?int
    {
        $brandCode = $this->attributeValue($product, 'pbrand', null);
        if (! $brandCode) {
            return null;
        }

        $mapped = Brand::where('code', $brandCode)->value($column);

        return $mapped !== null ? (int) $mapped : null;
    }
}
