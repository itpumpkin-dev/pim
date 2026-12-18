<?php

namespace App\Services\WooCommerce;

use App\Models\Brand;
use App\Models\Category;
use App\Models\WooCommerceSite;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Category / brand / product-override mappings to WooCommerce, per site. The primary site's live in
 * the original columns (categories.woocommerce_category_id, brands.woocommerce_brand_id,
 * products.woocommerce_category_id / woocommerce_brand_id) — every older page keeps working on
 * them — other sites' in woocommerce_site_category_maps / _brand_maps / _product_overrides.
 * Values are always woocommerce_categories.id / woocommerce_brands.id (our key, not the term id).
 */
class WooCommerceSiteMappings
{
    public function isPrimary(int $siteId): bool
    {
        return $siteId === WooCommerceSiteContext::current()->primaryId();
    }

    /** @return Collection<int, int> category_id => woocommerce_categories.id */
    public function categoryMap(int $siteId, ?iterable $categoryIds = null): Collection
    {
        $ids = $categoryIds === null ? null : collect($categoryIds)->all();

        $query = $this->isPrimary($siteId)
            ? DB::table('categories')->whereNotNull('woocommerce_category_id')->select('id as category_id', 'woocommerce_category_id')
            : DB::table('woocommerce_site_category_maps')->where('woocommerce_site_id', $siteId)->select('category_id', 'woocommerce_category_id');

        if ($ids !== null) {
            $query->whereIn($this->isPrimary($siteId) ? 'id' : 'category_id', $ids);
        }

        return $query->pluck('woocommerce_category_id', 'category_id')->map(fn ($v) => (int) $v);
    }

    /** @return ?int the previous value */
    public function setCategory(int $siteId, Category $category, ?int $woocommerceCategoryId): ?int
    {
        if ($this->isPrimary($siteId)) {
            $old = $category->woocommerce_category_id;
            $category->update(['woocommerce_category_id' => $woocommerceCategoryId]);

            return $old;
        }

        return $this->setPivot('woocommerce_site_category_maps', 'category_id', $category->id, 'woocommerce_category_id', $siteId, $woocommerceCategoryId);
    }

    /** @return Collection<int, int> brand_id => woocommerce_brands.id */
    public function brandMap(int $siteId, ?iterable $brandIds = null): Collection
    {
        $ids = $brandIds === null ? null : collect($brandIds)->all();

        $query = $this->isPrimary($siteId)
            ? DB::table('brands')->whereNotNull('woocommerce_brand_id')->select('id as brand_id', 'woocommerce_brand_id')
            : DB::table('woocommerce_site_brand_maps')->where('woocommerce_site_id', $siteId)->select('brand_id', 'woocommerce_brand_id');

        if ($ids !== null) {
            $query->whereIn($this->isPrimary($siteId) ? 'id' : 'brand_id', $ids);
        }

        return $query->pluck('woocommerce_brand_id', 'brand_id')->map(fn ($v) => (int) $v);
    }

    /** @return ?int the previous value */
    public function setBrand(int $siteId, Brand $brand, ?int $woocommerceBrandId): ?int
    {
        if ($this->isPrimary($siteId)) {
            $old = $brand->woocommerce_brand_id;
            $brand->update(['woocommerce_brand_id' => $woocommerceBrandId]);

            return $old;
        }

        return $this->setPivot('woocommerce_site_brand_maps', 'brand_id', $brand->id, 'woocommerce_brand_id', $siteId, $woocommerceBrandId);
    }

    /** @return array{category: ?int, brand: ?int} the product's own per-site override */
    public function productOverride(int $siteId, int $productId): array
    {
        $row = $this->isPrimary($siteId)
            ? DB::table('products')->where('id', $productId)->first(['woocommerce_category_id', 'woocommerce_brand_id'])
            : DB::table('woocommerce_site_product_overrides')->where('woocommerce_site_id', $siteId)->where('product_id', $productId)->first(['woocommerce_category_id', 'woocommerce_brand_id']);

        return [
            'category' => $row?->woocommerce_category_id !== null ? (int) $row->woocommerce_category_id : null,
            'brand' => $row?->woocommerce_brand_id !== null ? (int) $row->woocommerce_brand_id : null,
        ];
    }

    /**
     * The primary site changes from $oldId to $newId: the old primary's mappings move out of the
     * single-site columns into the per-site tables, the new primary's move in.
     */
    public function swapPrimary(int $oldId, int $newId): void
    {
        if ($oldId === $newId) {
            return;
        }

        DB::transaction(function () use ($oldId, $newId) {
            $now = now();

            foreach ([
                ['categories', 'woocommerce_site_category_maps', 'category_id', ['woocommerce_category_id']],
                ['brands', 'woocommerce_site_brand_maps', 'brand_id', ['woocommerce_brand_id']],
                ['products', 'woocommerce_site_product_overrides', 'product_id', ['woocommerce_category_id', 'woocommerce_brand_id']],
            ] as [$table, $pivot, $fk, $columns]) {
                $hasAny = fn ($q) => $q->where(fn ($w) => collect($columns)->each(fn ($c) => $w->orWhereNotNull($c)));

                $outgoing = DB::table($table)->where($hasAny)->get(['id', ...$columns]);
                $incoming = DB::table($pivot)->where('woocommerce_site_id', $newId)->get([$fk, ...$columns]);

                DB::table($table)->where($hasAny)->update(array_fill_keys($columns, null));
                foreach ($incoming as $row) {
                    DB::table($table)->where('id', $row->{$fk})->update(collect($columns)->mapWithKeys(fn ($c) => [$c => $row->{$c}])->all());
                }

                DB::table($pivot)->where('woocommerce_site_id', $newId)->delete();
                DB::table($pivot)->where('woocommerce_site_id', $oldId)->delete();
                foreach ($outgoing->chunk(500) as $chunk) {
                    DB::table($pivot)->insert($chunk->map(fn ($row) => [
                        'woocommerce_site_id' => $oldId,
                        $fk => $row->id,
                        ...collect($columns)->mapWithKeys(fn ($c) => [$c => $row->{$c}])->all(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                }
            }

            WooCommerceSite::whereKey($oldId)->update(['is_primary' => false]);
            WooCommerceSite::whereKey($newId)->update(['is_primary' => true]);
            WooCommerceSiteContext::current()->forgetPrimary();
        });

        Category::bumpTreeCacheVersion();
    }

    private function setPivot(string $table, string $fk, int $id, string $column, int $siteId, ?int $value): ?int
    {
        $old = DB::table($table)->where('woocommerce_site_id', $siteId)->where($fk, $id)->value($column);

        if ($value === null) {
            DB::table($table)->where('woocommerce_site_id', $siteId)->where($fk, $id)->delete();
        } else {
            DB::table($table)->upsert(
                [['woocommerce_site_id' => $siteId, $fk => $id, $column => $value, 'created_at' => now(), 'updated_at' => now()]],
                ['woocommerce_site_id', $fk],
                [$column, 'updated_at'],
            );
        }

        return $old !== null ? (int) $old : null;
    }
}
