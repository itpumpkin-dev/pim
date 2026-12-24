<?php

namespace App\Services\Marketplace;

use App\Models\Attribute;
use App\Services\Marketplace\Listings\ProductMatchStatus;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The column header filters and sort of a platform's "สินค้า" list (its Product Mapping page:
 * Lazada / Shopee / TikTok / WooCommerce), the same rules as the page's own search and filters:
 *
 *  - product: the SKU or the name contains the text; sorted by SKU
 *  - matching: matched / unmatched on a shop of the platform (ProductMatchStatus)
 *  - {platform}_category: FILLED = mapped to a platform category (its own or its PIM category's), EMPTY = not
 */
final class PlatformProductsTable
{
    public static function make(Request $request, string $platform): TableQuery
    {
        return TableQuery::make($request, [
            'product' => TableColumn::text('products.sku')
                ->filterUsing(function (Builder $query, string $value) {
                    if (! in_array($value, [TableColumn::EMPTY, TableColumn::FILLED], true)) {
                        self::search($query, $value);
                    }
                }),
            'matching' => TableColumn::option()
                ->filterUsing(function (Builder $query, string $value) use ($platform, $request) {
                    if (in_array($value, ['matched', 'unmatched'], true)) {
                        ProductMatchStatus::applyMatchingFilter($query, $platform, $request->user(), $value === 'matched');
                    }
                })
                ->sortBy(false),
            "{$platform}_category" => TableColumn::option()
                ->filterUsing(function (Builder $query, string $value) use ($platform) {
                    if (in_array($value, [TableColumn::EMPTY, TableColumn::FILLED], true)) {
                        self::mapped($query, "{$platform}_category_id", $value === TableColumn::FILLED);
                    }
                })
                ->sortBy(false),
        ]);
    }

    /** the SKU or the name (any locale) contains $search */
    public static function search(Builder $query, string $search): void
    {
        $like = '%'.TableQuery::escapeLike($search).'%';
        $nameAttrId = Attribute::idForCode('pname');
        $query->where(function ($q) use ($like, $nameAttrId) {
            $q->where('products.sku', 'ilike', $like);
            if ($nameAttrId) {
                $q->orWhereHas('values', fn ($vq) => $vq->where('attribute_id', $nameAttrId)->where('value', 'ilike', $like));
            }
        });
    }

    /** mapped: the product, or one of its PIM categories, has a $column (e.g. lazada_category_id) */
    public static function mapped(Builder $query, string $column, bool $mapped): void
    {
        if ($mapped) {
            $query->where(fn ($q) => $q->whereNotNull("products.{$column}")
                ->orWhereHas('categories', fn ($cq) => $cq->whereNotNull("categories.{$column}")));
        } else {
            $query->whereNull("products.{$column}")
                ->whereDoesntHave('categories', fn ($cq) => $cq->whereNotNull("categories.{$column}"));
        }
    }
}
