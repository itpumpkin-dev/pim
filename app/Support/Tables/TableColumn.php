<?php

namespace App\Support\Tables;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;

/**
 * One column of a list page's table (SmartTable) for TableQuery: how its header filter narrows the
 * rows and what its header sort orders them by. The filter widget the page shows must match the
 * type (column-header-filter.tsx):
 *  - text:    "contains" (numbers too, as text);
 *  - option:  equals one value (a code, an id…);
 *  - boolean: 1 / 0;
 *  - date:    "from..to" (Y-m-d, either end may be left out), whole days; period(): overlapping it;
 *  - every type but date also takes EMPTY / FILLED;
 *  - sortOnly: no filter.
 *
 * Over a query the column is a column name or an SQL expression; over a collection of rows
 * (a page that loads every row and filters in PHP) it is the row's key, or valueOf().
 */
final class TableColumn
{
    public const EMPTY = '__empty__';

    public const FILLED = '__filled__';

    /** @var (Closure(mixed, string): void)|null */
    public ?Closure $filterUsing = null;

    /** sort by: null = the column itself, false = not sortable */
    public string|Expression|false|null $sortBy = null;

    /** @var list<mixed> the bindings of a raw sortBy */
    public array $sortBindings = [];

    /** @var (Closure(mixed): mixed)|null */
    public ?Closure $valueOf = null;

    /** date: the period's end column (period()), the column being its start */
    public ?string $periodEnd = null;

    /** text: also matches the row's translations (an Eloquent relation `translations`, this column) */
    public ?string $translationColumn = null;

    private function __construct(
        public readonly string $type,
        public readonly string|Expression|null $column,
    ) {}

    public static function text(string|Expression|null $column = null): self
    {
        return new self('text', $column);
    }

    public static function option(string|Expression|null $column = null): self
    {
        return new self('option', $column);
    }

    public static function boolean(string|Expression|null $column = null): self
    {
        return new self('boolean', $column);
    }

    public static function date(string|Expression|null $column = null): self
    {
        return new self('date', $column);
    }

    /**
     * A period between two date columns (either may be empty: open-ended), as a date filter: the
     * rows whose period overlaps the range asked; sorted by its start.
     */
    public static function period(string $start, string $end): self
    {
        $column = new self('date', $start);
        $column->periodEnd = $end;

        return $column;
    }

    /** sorted by the header, no filter (e.g. a count) */
    public static function sortOnly(string|Expression|null $column = null): self
    {
        return new self('none', $column);
    }

    /**
     * Filters with $filter instead (the value as requested, EMPTY / FILLED included).
     *
     * @param  Closure(mixed, string): void  $filter  (the query, the value)
     */
    public function filterUsing(Closure $filter): self
    {
        $this->filterUsing = $filter;

        return $this;
    }

    /**
     * orders by $sortBy instead of the column; false: the column isn't sortable
     *
     * @param  list<mixed>  $bindings  of an SQL expression's ? placeholders
     */
    public function sortBy(string|Expression|false $sortBy, array $bindings = []): self
    {
        $this->sortBy = $sortBy;
        $this->sortBindings = $bindings;

        return $this;
    }

    /** "contains" also finds a row by its translation's $column (e.g. a translated name) */
    public function orTranslation(string $column = 'label'): self
    {
        $this->translationColumn = $column;

        return $this;
    }

    /**
     * A collection row's value (default: the row's key of the column).
     *
     * @param  Closure(mixed): mixed  $valueOf
     */
    public function valueOf(Closure $valueOf): self
    {
        $this->valueOf = $valueOf;

        return $this;
    }
}
