<?php

namespace App\Support\Tables;

use App\Services\Catalog\WorkGridColumnQuery;
use Carbon\Carbon;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A list page's column header filters and sort (SmartTable, useServerTable on the page):
 * `f[key]=value` narrows the rows, `sort=key&dir=asc|desc` orders them — on the server, over every
 * row, the page showing only one page of them. Only the keys of $columns apply.
 *
 *     $table = TableQuery::make($request, [
 *         'code' => TableColumn::text(),
 *         'name' => TableColumn::text()->orTranslation(),
 *         'is_active' => TableColumn::boolean(),
 *     ]);
 *     Model::query()->...->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('name')))->paginate();
 *     ... 'filters' => [...$table->props(), 'search' => $search]
 *
 * A page that loads every row and builds them in PHP uses filterRows() / sortRows() instead.
 */
final class TableQuery
{
    /** @var array<string, string> key => value, the filters that apply */
    public readonly array $filters;

    /** the sortable column the rows are ordered by, null: none asked */
    public readonly ?string $sort;

    public readonly string $dir;

    /**
     * @param  array<string, TableColumn>  $columns
     */
    private function __construct(Request $request, private readonly array $columns)
    {
        $this->filters = self::requested($request->input('f'), array_keys(array_filter($columns, fn (TableColumn $c) => $c->type !== 'none')));
        $sort = $request->input('sort');
        $this->sort = is_string($sort) && isset($columns[$sort]) && $columns[$sort]->sortBy !== false ? $sort : null;
        $this->dir = strtolower((string) $request->input('dir')) === 'desc' ? 'desc' : 'asc';
    }

    /**
     * @param  array<string, TableColumn>  $columns
     */
    public static function make(Request $request, array $columns): self
    {
        return new self($request, $columns);
    }

    /**
     * The filters of the request that apply: keys of the table, string values, trimmed, not empty.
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

    /** for the page's `filters` prop: f (an object, also when empty), sort, dir */
    public function props(): array
    {
        return [
            'f' => $this->filters === [] ? new \stdClass : $this->filters,
            'sort' => $this->sort ?? '',
            'dir' => $this->sort ? $this->dir : '',
        ];
    }

    /** narrows $query by the requested filters */
    public function filter(EloquentBuilder|Builder $query): self
    {
        foreach ($this->filters as $key => $value) {
            $column = $this->columns[$key];
            if ($column->filterUsing) {
                ($column->filterUsing)($query, $value);

                continue;
            }
            $this->filterColumn($query, $column, $this->sql($query, $column->column ?? $key), $value);
        }

        return $this;
    }

    /**
     * filter() then sort(), or $orderByDefault when no sort was asked.
     *
     * @param  (\Closure(EloquentBuilder|Builder): mixed)|null  $orderByDefault
     */
    public function apply(EloquentBuilder|Builder $query, ?\Closure $orderByDefault = null): void
    {
        $this->filter($query);
        if (! $this->sort($query) && $orderByDefault) {
            $orderByDefault($query);
        }
    }

    /** orders $query by the requested sort; false when none was asked (the page orders it its way) */
    public function sort(EloquentBuilder|Builder $query): bool
    {
        if (! $this->sort) {
            return false;
        }
        $column = $this->columns[$this->sort];
        $sql = $this->sql($query, $column->sortBy ?? $column->column ?? $this->sort);
        $query->orderByRaw("{$sql} {$this->dir} nulls last", $column->sortBindings);

        return true;
    }

    /**
     * The rows (arrays or objects) that pass the requested filters.
     *
     * @template T
     *
     * @param  Collection<int, T>  $rows
     * @return Collection<int, T>
     */
    public function filterRows(Collection $rows): Collection
    {
        if ($this->filters === []) {
            return $rows;
        }

        return $rows->filter(function ($row) {
            foreach ($this->filters as $key => $value) {
                if (! $this->rowMatches($this->columns[$key], $this->rowValue($row, $key), $value)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * The rows in the requested order (empty values last, text naturally, case ignored);
     * null when no sort was asked.
     *
     * @template T
     *
     * @param  Collection<int, T>  $rows
     * @return Collection<int, T>|null
     */
    public function sortRows(Collection $rows): ?Collection
    {
        if (! $this->sort) {
            return null;
        }
        $column = $this->columns[$this->sort];
        $key = is_string($column->sortBy) ? $column->sortBy : $this->sort;
        $valueOf = is_string($column->sortBy) ? fn ($row) => data_get($row, $key) : fn ($row) => $this->rowValue($row, $this->sort);
        $sign = $this->dir === 'desc' ? -1 : 1;

        return $rows->sort(function ($a, $b) use ($valueOf, $sign) {
            $x = $valueOf($a);
            $y = $valueOf($b);
            $xBlank = self::isBlank($x);
            $yBlank = self::isBlank($y);
            if ($xBlank || $yBlank) {
                // empty values last, either direction
                return $xBlank <=> $yBlank;
            }
            if (is_bool($x) || is_bool($y) || (is_numeric($x) && is_numeric($y))) {
                return $sign * ((float) $x <=> (float) $y);
            }

            return $sign * strnatcasecmp((string) $x, (string) $y);
        })->values();
    }

    private function filterColumn(EloquentBuilder|Builder $query, TableColumn $column, string $sql, string $value): void
    {
        $blank = "({$sql} is null or btrim(({$sql})::text) = '')";
        if ($value === TableColumn::EMPTY && $column->type !== 'date') {
            $query->whereRaw($blank);

            return;
        }
        if ($value === TableColumn::FILLED && $column->type !== 'date') {
            $query->whereRaw("not {$blank}");

            return;
        }

        match ($column->type) {
            'text' => $this->whereContains($query, $column, $sql, $value),
            'option' => $query->whereRaw("({$sql})::text = ?", [$value]),
            'boolean' => match ($value) {
                '1' => $query->whereRaw("({$sql}) is true"),
                '0' => $query->whereRaw("({$sql}) is false"),
                default => null,
            },
            'date' => $column->periodEnd
                ? $this->wherePeriodOverlaps($query, $sql, $this->sql($query, $column->periodEnd), $value)
                : $this->whereDateRange($query, $sql, $value),
            default => null,
        };
    }

    private function whereContains(EloquentBuilder|Builder $query, TableColumn $column, string $sql, string $value): void
    {
        $like = '%'.self::escapeLike($value).'%';
        if ($column->translationColumn && $query instanceof EloquentBuilder) {
            $translation = $column->translationColumn;
            $query->where(fn (EloquentBuilder $q) => $q->whereRaw("({$sql})::text ilike ?", [$like])
                ->orWhereHas('translations', fn ($t) => $t->where($translation, 'ilike', $like)));

            return;
        }
        $query->whereRaw("({$sql})::text ilike ?", [$like]);
    }

    private function whereDateRange(EloquentBuilder|Builder $query, string $sql, string $value): void
    {
        $range = WorkGridColumnQuery::dateRange($value);
        if (! $range) {
            return;
        }
        [$from, $to] = $range;
        if ($from) {
            $query->whereRaw("{$sql} >= ?", [$from.' 00:00:00']);
        }
        if ($to) {
            $query->whereRaw("{$sql} < ?", [Carbon::parse($to)->addDay()->toDateString().' 00:00:00']);
        }
    }

    /** the period start..end (either may be empty) overlaps the range asked */
    private function wherePeriodOverlaps(EloquentBuilder|Builder $query, string $start, string $end, string $value): void
    {
        $range = WorkGridColumnQuery::dateRange($value);
        if (! $range) {
            return;
        }
        [$from, $to] = $range;
        if ($to) {
            $query->whereRaw("({$start} is null or {$start} < ?)", [Carbon::parse($to)->addDay()->toDateString().' 00:00:00']);
        }
        if ($from) {
            $query->whereRaw("({$end} is null or {$end} >= ?)", [$from]);
        }
    }

    private function rowMatches(TableColumn $column, mixed $cell, string $value): bool
    {
        if ($column->type !== 'date') {
            if ($value === TableColumn::EMPTY) {
                return self::isBlank($cell);
            }
            if ($value === TableColumn::FILLED) {
                return ! self::isBlank($cell);
            }
        }

        return match ($column->type) {
            'text' => ! self::isBlank($cell) && mb_stripos(self::text($cell), $value) !== false,
            // a list cell (e.g. the locales a row misses): one of its values is it
            'option' => ! self::isBlank($cell) && (is_array($cell)
                ? in_array($value, array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $cell), true)
                : self::text($cell) === $value),
            'boolean' => in_array($value, ['0', '1'], true) && $cell !== null && (bool) $cell === ($value === '1'),
            'date' => $this->dateMatches($cell, $value),
            default => true,
        };
    }

    private function dateMatches(mixed $cell, string $value): bool
    {
        $range = WorkGridColumnQuery::dateRange($value);
        if (! $range) {
            return true;
        }
        if (self::isBlank($cell)) {
            return false;
        }
        $day = Carbon::parse($cell)->timezone(config('app.timezone'))->toDateString();
        [$from, $to] = $range;

        return (! $from || $day >= $from) && (! $to || $day <= $to);
    }

    private function rowValue(mixed $row, string $key): mixed
    {
        $column = $this->columns[$key];

        return $column->valueOf ? ($column->valueOf)($row) : data_get($row, $key);
    }

    private function sql(EloquentBuilder|Builder $query, string|Expression $column): string
    {
        $grammar = ($query instanceof EloquentBuilder ? $query->getQuery() : $query)->getGrammar();

        return $column instanceof Expression ? (string) $column->getValue($grammar) : $grammar->wrap($column);
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '') || (is_array($value) && $value === []);
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_array($value) => implode(' ', array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $value)),
            default => (string) $value,
        };
    }

    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
