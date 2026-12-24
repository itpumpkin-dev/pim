<?php

namespace App\Services;

use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

class GridManager
{
    protected string $name;

    protected array $config;

    /** @var array<string, TableColumn|false> the caller's own header filters (withHeaderColumns()) */
    protected array $headerOverrides = [];

    public function __construct(string $name)
    {
        $this->name = $name;
        $path = resource_path("grids/{$name}.yml");

        if (! File::exists($path)) {
            throw new \Exception("Grid configuration file not found: {$path}");
        }

        // Every list page (Users, Roles, Products, Attribute Groups/Families,
        // ...) instantiates a GridManager on every single request, and this
        // YAML file never changes at runtime — parsing it fresh each time
        // was pure repeated work. Keyed on the file's mtime so editing a
        // grid's YAML during development is picked up automatically, no
        // manual cache:clear needed.
        $yaml = Cache::rememberForever(
            "grid_config:{$name}:".File::lastModified($path),
            fn () => Yaml::parseFile($path),
        );

        if (! isset($yaml['datagrid'][$name])) {
            throw new \Exception("Grid definition '{$name}' not found in YAML file.");
        }

        $this->config = $yaml['datagrid'][$name];
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Header filters the YAML can't express: a column's own TableColumn (e.g. a computed one), or
     * false for none.
     *
     * @param  array<string, TableColumn|false>  $columns
     */
    public function withHeaderColumns(array $columns): static
    {
        $this->headerOverrides = $columns + $this->headerOverrides;

        return $this;
    }

    /**
     * The column header filters (TableQuery, `f[key]=value`) of the YAML's columns: every sortable
     * column — a real column of the table — by its type (string / number: contains, boolean,
     * date / datetime: a date range, select: one value); `header_filter: false` turns one off,
     * `header_filter: text|option|…` picks the widget, `translated: true` also matches the row's
     * translations (label). The page builds the same filters from gridConfig (use-grid-query.ts).
     *
     * @return array<string, TableColumn>
     */
    public function headerColumns(): array
    {
        $modelClass = $this->config['source']['class'] ?? null;
        $model = $modelClass ? new $modelClass : null;
        $columns = [];
        foreach ($this->config['columns'] as $key => $column) {
            $type = $column['header_filter'] ?? null;
            if ($type === false || (! $type && ! ($column['sortable'] ?? false))) {
                continue;
            }
            $type ??= match ($column['type'] ?? 'string') {
                'boolean' => 'boolean',
                'date', 'datetime' => 'date',
                'select' => 'option',
                default => 'text',
            };
            $sql = $model ? $model->qualifyColumn($key) : $key;
            $tableColumn = match ($type) {
                'boolean' => TableColumn::boolean($sql),
                'date' => TableColumn::date($sql),
                'option' => TableColumn::option($sql),
                default => TableColumn::text($sql),
            };
            $columns[$key] = ($column['translated'] ?? false) ? $tableColumn->orTranslation() : $tableColumn;
        }
        foreach ($this->headerOverrides as $key => $column) {
            if ($column === false) {
                unset($columns[$key]);
            } else {
                $columns[$key] = $column;
            }
        }

        return $columns;
    }

    /** the requested header filters, for the page's `filters` prop (f) */
    public function headerFilters(Request $request): array
    {
        return TableQuery::make($request, $this->headerColumns())->filters;
    }

    /**
     * @param  callable(Builder): void|null  $extra  Optional extra query constraints
     *                                               applied before pagination — for callers that need filtering GridManager
     *                                               itself can't express (e.g. Products' EAV attribute-value filters).
     */
    public function getData(Request $request, ?callable $extra = null)
    {
        $query = $this->filteredQuery($request, $extra);

        // Handle Sorting
        $sortField = $request->input('sort');
        $sortDir = $request->input('dir', 'asc');

        if ($sortField && isset($this->config['columns'][$sortField]) && ($this->config['columns'][$sortField]['sortable'] ?? false)) {
            $query->orderBy($sortField, strtolower($sortDir) === 'desc' ? 'desc' : 'asc');
        } elseif (! $sortField) {
            // No explicit sort requested — fall back to this grid's own
            // `default_sort` (opt-in per grid via its YAML, e.g.
            // product_grid.yml's `updated_at desc`) rather than leaving the
            // query with no ORDER BY at all, which left row order to
            // whatever the database happened to return (effectively
            // undefined, not a real "default"). Grids with no `default_sort`
            // configured keep their previous unordered behavior unchanged.
            $default = $this->config['default_sort'] ?? null;
            $defaultField = $default['field'] ?? null;
            if ($defaultField && isset($this->config['columns'][$defaultField])) {
                $query->orderBy($defaultField, strtolower($default['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc');
            }
        }

        // `per_page` ใน YAML ของแต่ละ grid เป็น opt-in เหมือน `default_sort` —
        // grid ที่ไม่ได้ตั้งไว้ยังได้ 10 / [10, 25, 50] เหมือนเดิม
        $perPageDefault = (int) ($this->config['per_page']['default'] ?? 10);
        $perPageOptions = array_map('intval', $this->config['per_page']['options'] ?? [10, 25, 50]);
        $perPage = (int) $request->input('per_page', $perPageDefault);
        if (! in_array($perPage, $perPageOptions, true)) {
            $perPage = $perPageDefault;
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * The grid's rows as a query — global search, per-field filters and `$extra` — before sorting and
     * paging. getData() pages it; an export takes every row of the same list from it.
     */
    public function filteredQuery(Request $request, ?callable $extra = null): Builder
    {
        $sourceType = $this->config['source']['type'] ?? 'eloquent';
        $modelClass = $this->config['source']['class'] ?? null;

        if ($sourceType !== 'eloquent' || ! $modelClass) {
            throw new \Exception('Unsupported data source.');
        }

        $query = $modelClass::query();

        // Handle Global Search Filter
        $search = $request->input('search');
        if ($search && isset($this->config['filters']['global']['fields'])) {
            $fields = $this->config['filters']['global']['fields'];

            $query->where(function ($q) use ($fields, $search) {
                foreach ($fields as $index => $field) {
                    if ($index === 0) {
                        $q->where($field, 'like', "%{$search}%");
                    } else {
                        $q->orWhere($field, 'like', "%{$search}%");
                    }
                }
            });
        }

        // Handle per-field Filters (only columns explicitly marked filterable: true)
        // Cast, not just a `, []` default — Laravel's ConvertEmptyStringsToNull
        // middleware turns an empty `filters` query param (`?filters=`) into a
        // literal null, and Request::input()'s default only applies when the
        // key is missing entirely, not when it's present-but-null. `(array)`
        // normalizes both that case and null to [] without changing the
        // already-correct array case.
        self::applyFilters($query, $this->config['columns'], (array) $request->input('filters', []));

        // the column header filters (f[key]=value)
        TableQuery::make($request, $this->headerColumns())->filter($query);

        if ($extra) {
            $extra($query);
        }

        return $query;
    }

    /**
     * Apply per-field where-clauses to a query, given a set of column
     * definitions (each needing at least a `type` and `filterable: true`)
     * and the raw `filters` request input. Shared by grids driven through
     * this class and by controllers that build their own query directly
     * (e.g. Categories/Channels, which have no YAML grid config) so the
     * same filtering behavior/UI (GridFilterDrawer) works everywhere.
     *
     * @param  array<string, array{type?: string, filterable?: bool}>  $columns
     * @param  array<string, mixed>  $filters
     */
    public static function applyFilters(Builder $query, array $columns, array $filters): void
    {
        foreach ($filters as $field => $value) {
            $column = $columns[$field] ?? null;
            if (! $column || ! ($column['filterable'] ?? false)) {
                continue;
            }

            $type = $column['type'] ?? 'string';

            if (in_array($type, ['datetime', 'date'], true)) {
                if (! is_array($value)) {
                    continue;
                }
                if (! empty($value['from'])) {
                    $query->whereDate($field, '>=', $value['from']);
                }
                if (! empty($value['to'])) {
                    $query->whereDate($field, '<=', $value['to']);
                }
            } elseif ($type === 'boolean') {
                if ($value === '' || $value === null) {
                    continue;
                }
                $query->where($field, $value === '1' || $value === 1 || $value === true);
            } elseif ($type === 'select') {
                if ($value === '' || $value === null) {
                    continue;
                }
                $query->where($field, $value);
            } else {
                if ($value === '' || $value === null) {
                    continue;
                }
                $query->where($field, 'like', "%{$value}%");
            }
        }
    }
}
