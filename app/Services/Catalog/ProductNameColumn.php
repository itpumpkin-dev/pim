<?php

namespace App\Services\Catalog;

use App\Models\Attribute;
use App\Models\Locale;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Support\Facades\DB;

/**
 * A list's product name column for TableQuery: the name (pname) in product_values, filtered in any
 * language and sorted by the one the row shows (the user's language first, LocaleFallback).
 */
final class ProductNameColumn
{
    /** @param  string  $productId  the query's product id column, e.g. products.id */
    public static function make(string $productId): TableColumn
    {
        $attributeId = (int) Attribute::idForCode('pname');
        $values = fn ($e) => $e->from('product_values as pn')
            ->whereColumn('pn.product_id', $productId)
            ->where('pn.attribute_id', $attributeId)
            ->whereNull('pn.channel_id')
            ->whereRaw("btrim(coalesce(pn.value, '')) <> ''");

        [$localeOrder, $localeBindings] = LocaleFallback::orderBy(Locale::idForCode(app()->getLocale()), 'pn.locale_id');

        return TableColumn::text()
            ->filterUsing(fn ($query, string $value) => match ($value) {
                TableColumn::EMPTY => $query->whereNotExists($values),
                TableColumn::FILLED => $query->whereExists($values),
                default => $query->whereExists(fn ($e) => $values($e)->where('pn.value', 'ilike', '%'.TableQuery::escapeLike($value).'%')),
            })
            ->sortBy(
                DB::raw("(select pn.value from product_values as pn where pn.product_id = {$productId} and pn.attribute_id = {$attributeId}"
                    ." and pn.channel_id is null and btrim(coalesce(pn.value, '')) <> '' order by {$localeOrder} limit 1)"),
                $localeBindings,
            );
    }
}
