<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Locale;
use App\Models\Product;
use App\Models\ProductValue;
use App\Models\Role;
use App\Models\WorkGridView;
use App\Services\Catalog\AttributeAccessPolicy;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\Catalog\LocaleFallback;
use App\Services\Catalog\WorkGridService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ตารางงานแผนก" (/catalog/work-grids): Lark-Base-like grid views over the products — one tab per
 * grid, each showing its own attribute columns (Customize Field), shared with chosen roles,
 * with a work status per product (WorkGridService). Columns a user's role can't view
 * (AttributeAccessPolicy) are left out of what they see.
 */
class WorkGridController extends Controller
{
    private const PER_PAGE = [25, 50, 100];

    private const STATUS_FILTERS = ['all', 'not_started', 'in_progress', 'done'];

    public function __construct(private WorkGridService $grids, private AttributeAccessPolicy $access) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $views = $this->grids->visibleTo($user);
        $current = $views->firstWhere('id', $request->integer('view')) ?? $views->first();

        $search = trim((string) $request->input('search', ''));
        $status = in_array($request->input('status'), self::STATUS_FILTERS, true) ? $request->input('status') : 'all';
        $perPage = in_array($request->integer('per_page'), self::PER_PAGE, true) ? $request->integer('per_page') : 25;

        $canEdit = $user->hasPermission('work_grids', 'edit_work_grids');

        $props = [
            'views' => $views->map(fn (WorkGridView $v) => [
                'id' => $v->id,
                'name' => $v->name,
                'roles' => $v->roles->map(fn (Role $r) => ['id' => $r->id, 'label' => $r->label])->values(),
            ])->values(),
            'current' => null,
            'rows' => null,
            'counts' => null,
            'filters' => ['search' => $search, 'status' => $status, 'per_page' => $perPage],
            'can' => [
                'create' => $user->hasPermission('work_grids', 'create_work_grids'),
                'edit' => $canEdit,
                'delete' => $user->hasPermission('work_grids', 'delete_work_grids'),
                'setStatus' => $user->hasPermission('work_grids', 'edit_work_status'),
            ],
            // for the Customize Field and sharing dialogs
            'attributeOptions' => $canEdit ? fn () => Attribute::orderBy('code')->get(['id', 'code', 'name', 'type'])
                ->map(fn (Attribute $a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name ?: $a->code])->values() : [],
            'roleOptions' => $canEdit || $user->hasPermission('work_grids', 'create_work_grids')
                ? Role::where('is_active', true)->orderBy('label')->get(['id', 'label'])->map(fn (Role $r) => ['id' => $r->id, 'label' => $r->label])->values()
                : [],
        ];

        if ($current) {
            $columnIds = $current->columnIds();
            $attributes = Attribute::whereIn('id', $columnIds)->get()->keyBy('id');
            $ordered = collect($columnIds)->map(fn ($id) => $attributes->get($id))->filter()->values();
            $visible = $this->access->filterAttributes($user, $ordered, 'view')->values();

            $query = $this->grids->rows($current, $search);
            if ($status !== 'all') {
                $query = DB::query()->fromSub($query, 'r')->where('work_status', $status)->select('r.*');
            }
            $page = $query->orderBy('sku')->paginate($perPage)->withQueryString();

            $pageIds = collect($page->items())->pluck('id')->all();
            $cells = $this->cells($pageIds, $visible);
            $history = $this->history($pageIds, $current);
            $page->setCollection(collect($page->items())->map(fn ($row) => [
                'id' => $row->id,
                'sku' => $row->sku,
                'product_status' => $row->status,
                'name' => $cells['names'][$row->id] ?? null,
                'image' => $cells['images'][$row->id] ?? null,
                'filled' => (int) $row->filled,
                'work_status' => $row->work_status,
                'manual' => $row->manual_status !== null,
                'cells' => (object) ($cells['values'][$row->id] ?? []),
                ...$history($row),
            ]));

            $props['current'] = [
                'id' => $current->id,
                'name' => $current->name,
                'role_ids' => $current->roles->pluck('id')->values(),
                'column_ids' => $ordered->pluck('id')->values(),
                'columns' => $visible->map(fn (Attribute $a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name ?: $a->code, 'type' => $a->type])->values(),
                'total_columns' => $ordered->count(),
                'hidden_columns' => $ordered->count() - $visible->count(),
            ];
            $props['rows'] = $page;
            $props['counts'] = $this->grids->counts($current, $search);
        }

        return Inertia::render('catalog/work-grids/index', $props);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateView($request);
        $view = DB::transaction(function () use ($data, $request) {
            $view = WorkGridView::create([
                'name' => $data['name'],
                'columns' => $data['columns'] ?? [],
                'position' => (int) WorkGridView::max('position') + 1,
                'created_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
            ]);
            $view->roles()->sync($data['role_ids'] ?? []);

            return $view;
        });

        return redirect()->route('catalog.workGrids.index', ['view' => $view->id])
            ->with('success', __("Grid ':name' created.", ['name' => $view->name]));
    }

    public function update(Request $request, WorkGridView $workGridView): RedirectResponse
    {
        $data = $this->validateView($request);
        DB::transaction(function () use ($data, $request, $workGridView) {
            $workGridView->update(['name' => $data['name'], 'updated_by' => $request->user()->id]);
            $workGridView->roles()->sync($data['role_ids'] ?? []);
        });

        return back()->with('success', __("Grid ':name' saved.", ['name' => $workGridView->name]));
    }

    /** Customize Field: the grid's attribute columns, in order. */
    public function updateColumns(Request $request, WorkGridView $workGridView): RedirectResponse
    {
        $data = $request->validate([
            'columns' => ['present', 'array', 'max:300'],
            'columns.*' => ['integer', 'distinct', 'exists:attributes,id'],
        ]);
        $workGridView->update(['columns' => array_values(array_map('intval', $data['columns'])), 'updated_by' => $request->user()->id]);

        return back()->with('success', __("Grid ':name' saved.", ['name' => $workGridView->name]));
    }

    public function destroy(WorkGridView $workGridView): RedirectResponse
    {
        $name = $workGridView->name;
        $workGridView->delete();

        return redirect()->route('catalog.workGrids.index')->with('success', __("Grid ':name' deleted.", ['name' => $name]));
    }

    /** Sets a product's status by hand, or `auto` to go back to the worked-out one. */
    public function setStatus(Request $request, WorkGridView $workGridView): RedirectResponse
    {
        abort_unless($this->grids->canSee($request->user(), $workGridView), 403);
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'status' => ['required', Rule::in(['auto', ...WorkGridView::STATUSES])],
        ]);

        if ($data['status'] === 'auto') {
            DB::table('work_grid_statuses')->where('work_grid_view_id', $workGridView->id)->where('product_id', $data['product_id'])->delete();
        } else {
            DB::table('work_grid_statuses')->updateOrInsert(
                ['work_grid_view_id' => $workGridView->id, 'product_id' => $data['product_id']],
                ['status' => $data['status'], 'updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()],
            );
        }

        return back();
    }

    /**
     * Who made each product and when, who changed it last and when (the audit log — products
     * carry no created_by), and who set its work status by hand in this grid.
     *
     * @param  list<int>  $productIds
     * @return \Closure(object): array<string, mixed>
     */
    private function history(array $productIds, WorkGridView $view): \Closure
    {
        $userName = "coalesce(nullif(trim(concat_ws(' ', u.first_name, u.last_name)), ''), u.username)";
        $logs = fn (string $direction, array $events = []) => DB::table('audit_logs as al')
            ->leftJoin('users as u', 'u.id', '=', 'al.user_id')
            ->where('al.auditable_type', Product::class)
            ->whereIn('al.auditable_id', $productIds === [] ? [0] : $productIds)
            ->when($events !== [], fn ($q) => $q->whereIn('al.event', $events))
            ->orderBy('al.auditable_id')
            ->orderBy('al.id', $direction)
            ->selectRaw("distinct on (al.auditable_id) al.auditable_id, al.created_at, {$userName} as name")
            ->get()
            ->keyBy('auditable_id');

        $created = $logs('asc', ['created', 'duplicated']);
        $updated = $logs('desc');
        $statusBy = DB::table('work_grid_statuses as s')
            ->leftJoin('users as u', 'u.id', '=', 's.updated_by')
            ->where('s.work_grid_view_id', $view->id)
            ->whereIn('s.product_id', $productIds === [] ? [0] : $productIds)
            ->selectRaw("s.product_id, s.updated_at, {$userName} as name")
            ->get()
            ->keyBy('product_id');
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        return function (object $row) use ($created, $updated, $statusBy, $iso) {
            $last = $updated->get($row->id);
            // the newer of the product row's own timestamp and its last logged change
            // (value-only edits are logged without touching products.updated_at)
            $updatedAt = $last && (! $row->updated_at || strtotime($last->created_at) > strtotime($row->updated_at)) ? $last->created_at : $row->updated_at;

            return [
                'created_by' => $created->get($row->id)?->name,
                'created_at' => $iso($row->created_at),
                'updated_by' => $last?->name,
                'updated_at' => $iso($updatedAt),
                'status_by' => $statusBy->get($row->id)?->name,
                'status_at' => $iso($statusBy->get($row->id)?->updated_at),
            ];
        };
    }

    /** @return array{name: string, role_ids?: list<int>, columns?: list<int>} */
    private function validateView(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'role_ids' => ['nullable', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
            'columns' => ['nullable', 'array', 'max:300'],
            'columns.*' => ['integer', 'distinct', 'exists:attributes,id'],
        ]);
    }

    /**
     * The page's cells, as shown: text (no HTML, shortened), option labels, a file/image link
     * with how many there are. Also the product name and first picture of each row.
     *
     * @param  list<int>  $productIds
     * @param  Collection<int, Attribute>  $attributes
     * @return array{values: array<int, array<int, array<string, mixed>>>, names: array<int, string>, images: array<int, string>}
     */
    private function cells(array $productIds, Collection $attributes): array
    {
        $out = ['values' => [], 'names' => [], 'images' => []];
        if ($productIds === []) {
            return $out;
        }

        $nameId = Attribute::idForCode('pname');
        $imageId = Attribute::idForCode('pimage');
        $byId = $attributes->keyBy('id');
        $ids = $byId->keys()->merge(array_filter([$nameId, $imageId]))->unique()->values()->all();

        $activeLocaleId = Locale::idForCode(app()->getLocale());
        $raw = [];
        ProductValue::whereIn('product_id', $productIds)
            ->whereIn('attribute_id', $ids)
            ->whereNull('channel_id')
            ->whereNotNull('value')
            ->where('value', '!=', '')
            ->orderByRaw(...LocaleFallback::orderBy($activeLocaleId))
            ->get(['product_id', 'attribute_id', 'value'])
            ->each(function ($v) use (&$raw) {
                $raw[$v->product_id][$v->attribute_id] ??= $v->value;
            });

        $optionAttrIds = $attributes->whereIn('type', ['select', 'multiselect'])->pluck('id')->all();
        $labels = $optionAttrIds === [] ? collect() : AttributeOption::whereIn('attribute_id', $optionAttrIds)
            ->with('translations')
            ->get(['id', 'attribute_id', 'code', 'admin_label'])
            ->mapWithKeys(fn ($o) => [$o->attribute_id.'|'.$o->code => $o->translations->firstWhere('locale_id', $activeLocaleId)?->label ?: ($o->admin_label ?: $o->code)]);

        foreach ($raw as $productId => $values) {
            if ($nameId && isset($values[$nameId])) {
                $out['names'][$productId] = $values[$nameId];
            }
            if ($imageId && isset($values[$imageId])) {
                $out['images'][$productId] = AttributeValueFormatter::resolveStorageUrl($values[$imageId]);
            }
            foreach ($values as $attributeId => $value) {
                $attribute = $byId->get($attributeId);
                if ($attribute) {
                    $cell = $this->cell($attribute, $value, $labels);
                    if ($cell !== null) {
                        $out['values'][$productId][$attributeId] = $cell;
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{text?: string, url?: string, image?: bool, count?: int}|null */
    private function cell(Attribute $attribute, string $value, Collection $labels): ?array
    {
        switch ($attribute->type) {
            case 'image':
                return ['url' => AttributeValueFormatter::resolveStorageUrl($value), 'image' => true, 'count' => 1];
            case 'file':
                return ['url' => AttributeValueFormatter::resolveStorageUrl($value), 'count' => 1];
            case 'gallery':
            case 'video':
                $urls = AttributeValueFormatter::format($attribute, $value) ?: [];
                if ($urls === []) {
                    return null;
                }

                return ['url' => $urls[0], 'image' => $attribute->type === 'gallery', 'count' => count($urls)];
            case 'select':
                return ['text' => $labels->get($attribute->id.'|'.$value, $value)];
            case 'multiselect':
                $codes = json_decode($value, true);
                $codes = is_array($codes) ? $codes : array_filter(array_map('trim', explode(';', $value)));
                if ($codes === []) {
                    return null;
                }

                return ['text' => collect($codes)->map(fn ($c) => $labels->get($attribute->id.'|'.$c, $c))->implode(', ')];
            case 'boolean':
                return ['text' => in_array(strtolower($value), ['1', 'true', 'yes'], true) ? '✓' : '✗'];
            default:
                $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

                return $text === '' ? null : ['text' => Str::limit($text, 120)];
        }
    }
}
