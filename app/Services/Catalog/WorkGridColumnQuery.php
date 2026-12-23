<?php

namespace App\Services\Catalog;

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Locale;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * The work grid's column header filters and sorting (ตารางงานแผนก): `f[key]=value` narrows the
 * rows, `sort=key&dir=asc|desc` orders them, on the server over every row (the page has only 25).
 *
 * A key is a fixed column of the grid (`sku`, `name`, …: the caller says what each does) or one
 * of the grid's attribute columns the user may see (`attr_{id}`), its value read from
 * product_values (channel-less, any language — the cells show the user's language first).
 * Every filter takes EMPTY / FILLED; besides, by the attribute's type:
 *  - text, textarea, number, price, date: "contains";
 *  - select / multiselect: one option's code; boolean: 1 / 0;
 *  - image, file, gallery, video: only EMPTY / FILLED.
 */
class WorkGridColumnQuery
{
    public const EMPTY = '__empty__';

    public const FILLED = '__filled__';

    /** a value counts as filled like the grid's progress counts it (WorkGridService::rows) */
    public const BLANK_SQL = "btrim(pv.value) not in ('', '[]', '{}', 'null')";

    private const TEXT_TYPES = ['text', 'textarea', 'number', 'price', 'date'];

    private const OPTION_TYPES = ['select', 'multiselect'];

    private const NUMERIC_TYPES = ['number', 'price'];

    private const MEDIA_TYPES = ['image', 'file', 'gallery', 'video'];

    /** the filter widget of an attribute column: text, option, boolean or presence */
    public static function filterType(Attribute $attribute): string
    {
        return match (true) {
            in_array($attribute->type, self::OPTION_TYPES, true) => 'option',
            $attribute->type === 'boolean' => 'boolean',
            in_array($attribute->type, self::MEDIA_TYPES, true) => 'presence',
            default => 'text',
        };
    }

    /** media columns aren't sorted: there is nothing to order them by */
    public static function sortable(Attribute $attribute): bool
    {
        return ! in_array($attribute->type, self::MEDIA_TYPES, true);
    }

    /**
     * The filters of the request that apply: keys the grid has, string values, trimmed, not empty.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function requested(mixed $input, array $keys): array
    {
        if (! is_array($input)) {
            return [];
        }
        $out = [];
        foreach ($keys as $key) {
            $value = $input[$key] ?? null;
            if (is_string($value) && ($value = trim($value)) !== '' && mb_strlen($value) <= 200) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Narrows $query by $filters.
     *
     * @param  array<string, string>  $filters  key => value (requested())
     * @param  Collection<int, Attribute>  $attributes  the attribute columns the user may filter, by id
     * @param  string  $productId  the query's product id column (p.id, l.product_id)
     * @param  array<string, Closure(Builder, string): void>  $fixed  the grid's own columns
     */
    public function filter(Builder $query, array $filters, Collection $attributes, string $productId, array $fixed): void
    {
        foreach ($filters as $key => $value) {
            if (isset($fixed[$key])) {
                $fixed[$key]($query, $value);

                continue;
            }
            $attribute = str_starts_with($key, 'attr_') ? $attributes->get((int) substr($key, 5)) : null;
            if ($attribute) {
                $this->filterAttribute($query, $attribute, $value, $productId);
            }
        }
    }

    private function filterAttribute(Builder $query, Attribute $attribute, string $value, string $productId): void
    {
        $values = fn (Builder $e) => $e->from('product_values as pv')
            ->whereColumn('pv.product_id', $productId)
            ->where('pv.attribute_id', $attribute->id)
            ->whereNull('pv.channel_id')
            ->whereNotNull('pv.value')
            ->whereRaw(self::BLANK_SQL);

        if ($value === self::EMPTY) {
            $query->whereNotExists($values);

            return;
        }
        if ($value === self::FILLED) {
            $query->whereExists($values);

            return;
        }

        match (self::filterType($attribute)) {
            'option' => $query->whereExists(fn ($e) => $attribute->type === 'multiselect'
                // a JSON list of codes: ["a","b"]
                ? $values($e)->where('pv.value', 'like', '%"'.self::escapeLike($value).'"%')
                : $values($e)->where('pv.value', $value)),
            'boolean' => in_array($value, ['0', '1'], true) ? $query->whereExists(fn ($e) => $values($e)->where('pv.value', $value)) : null,
            'text' => $query->whereExists(fn ($e) => $values($e)->where('pv.value', 'ilike', '%'.self::escapeLike($value).'%')),
            default => null,
        };
    }

    /**
     * Orders $query (the grid's rows as `r`) by $key; false when the key isn't a sortable column.
     *
     * @param  Collection<int, Attribute>  $attributes  by id
     * @param  string  $productId  the product id column of `r` (r.id, r.product_id)
     * @param  array<string, string>  $fixed  key => an SQL expression over `r`
     */
    public function sort(Builder $query, string $key, string $direction, Collection $attributes, string $productId, array $fixed): bool
    {
        $direction = $direction === 'desc' ? 'desc' : 'asc';
        if (isset($fixed[$key])) {
            $query->orderByRaw("{$fixed[$key]} {$direction} nulls last");

            return true;
        }
        $attribute = str_starts_with($key, 'attr_') ? $attributes->get((int) substr($key, 5)) : null;
        if (! $attribute || ! self::sortable($attribute)) {
            return false;
        }

        // the value the cell shows: the user's language first (LocaleFallback), like the cells
        [$localeOrder, $localeBindings] = LocaleFallback::orderBy(Locale::idForCode(app()->getLocale()), 'pv.locale_id');
        $value = "select btrim(pv.value) as v from product_values as pv where pv.product_id = {$productId} and pv.attribute_id = ?"
            .' and pv.channel_id is null and pv.value is not null and '.self::BLANK_SQL." order by {$localeOrder} limit 1";
        $bindings = [$attribute->id, ...$localeBindings];

        $expression = match (true) {
            // numbers as numbers (10 after 9), what doesn't read as one last
            in_array($attribute->type, self::NUMERIC_TYPES, true) => "(select case when s.v ~ '^-?[0-9]+(\\.[0-9]+)?$' then s.v::numeric end from ({$value}) as s)",
            // an option by the name it shows, not its code
            $attribute->type === 'select' => "(select coalesce(nullif(o.admin_label, ''), s.v) from ({$value}) as s left join attribute_options as o on o.attribute_id = ? and o.code = s.v limit 1)",
            default => "({$value})",
        };
        if ($attribute->type === 'select') {
            $bindings[] = $attribute->id;
        }
        $query->orderByRaw("{$expression} {$direction} nulls last", $bindings);

        return true;
    }

    /**
     * The options of the grid's select / multiselect columns, for their filters: id => [{value, label}],
     * labelled like the cells (the user's language, else the admin label, else the code).
     *
     * @param  Collection<int, Attribute>  $attributes
     * @return array<int, list<array{value: string, label: string}>>
     */
    public function options(Collection $attributes): array
    {
        $ids = $attributes->filter(fn (Attribute $a) => in_array($a->type, self::OPTION_TYPES, true))->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $localeId = Locale::idForCode(app()->getLocale());

        return AttributeOption::whereIn('attribute_id', $ids)
            ->with('translations')
            ->orderBy('attribute_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'attribute_id', 'code', 'admin_label', 'sort_order'])
            ->groupBy('attribute_id')
            ->map(fn (Collection $options) => $options->map(fn (AttributeOption $o) => [
                'value' => (string) $o->code,
                'label' => (string) ($o->translations->firstWhere('locale_id', $localeId)?->label ?: ($o->admin_label ?: $o->code)),
            ])->values()->all())
            ->all();
    }

    /** "from..to", either end may be left out: dates as Y-m-d, or null */
    public static function dateRange(string $value): ?array
    {
        [$from, $to] = array_pad(explode('..', $value, 2), 2, '');
        $valid = fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $from = $valid(trim($from)) ? trim($from) : null;
        $to = $valid(trim($to)) ? trim($to) : null;

        return $from || $to ? [$from, $to] : null;
    }

    /** a date range filter over a timestamp column, or an SQL expression (whole days, the app's time zone) */
    public static function whereDateRange(Builder $query, string|Expression $column, string $value): void
    {
        $range = self::dateRange($value);
        if (! $range) {
            return;
        }
        [$from, $to] = $range;
        if ($from) {
            $query->where($column, '>=', $from.' 00:00:00');
        }
        if ($to) {
            $query->where($column, '<', Carbon::parse($to)->addDay()->toDateString().' 00:00:00');
        }
    }

    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
