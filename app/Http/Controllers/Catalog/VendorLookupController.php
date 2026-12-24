<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Services\CodeRenameGuard;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "งานตั้งค่าข้อมูลด้านเวนเดอร์" — CRUD of the code lists the vendor form takes its options
 * from (vendors/vendor-form.tsx, VendorController::formOptions). One page set for both
 * (catalog/vendor-lookups/index + form); each subclass names its model, permission resource,
 * URL and the vendors columns that store its code:
 *  - VendorPaymentTypeController  → vendors.payment_code (+ default_price_term, the same code)
 *  - VendorBusinessTypeController → vendors.business_type_code
 *
 * Vendors store the code as a string, so renaming a code (needs `{resource}.edit_code`, like
 * every other editable code — see CodeRenameGuard) rewrites it on those vendors too, and a
 * code still in use can't be deleted.
 */
abstract class VendorLookupController extends Controller
{
    /** @return class-string<Model> */
    abstract protected function model(): string;

    /** permission resource = table name, e.g. vendor_payment_types */
    abstract protected function resource(): string;

    /** e.g. /catalog/vendor-payment-types */
    abstract protected function url(): string;

    /** the i18n key group of the page texts (catalog.vendorLookups.{kind}.*) */
    abstract protected function kind(): string;

    /** @return array<int, string> vendors columns holding this code — the first one is counted */
    abstract protected function vendorColumns(): array;

    public function index(Request $request): Response
    {
        $model = $this->model();
        $table = (new $model)->getTable();
        $search = trim((string) $request->input('search', ''));

        // the column header filters and sort (TableQuery)
        $columns = TableQuery::make($request, [
            'code' => TableColumn::text(),
            'name' => TableColumn::text(),
            'description' => TableColumn::text(),
            'vendors_count' => TableColumn::sortOnly(),
            'sort_order' => TableColumn::sortOnly(),
            'is_active' => TableColumn::boolean(),
        ]);

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $items = $model::query()
            ->select("{$table}.*")
            ->selectSub(
                Vendor::query()->selectRaw('count(*)')->whereColumn('vendors.'.$this->vendorColumns()[0], "{$table}.code"),
                'vendors_count',
            )
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('code', 'ilike', "%{$search}%")
                ->orWhere('name', 'ilike', "%{$search}%")
                ->orWhere('description', 'ilike', "%{$search}%")))
            ->tap(fn ($q) => $columns->apply($q, fn ($q) => $q->orderBy('sort_order')))
            ->orderBy('code')
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('catalog/vendor-lookups/index', [
            'lookup' => $this->lookupProps(),
            'items' => $items,
            'filters' => ['search' => $search, ...$columns->props()],
        ]);
    }

    public function create(): Response
    {
        $model = $this->model();

        return Inertia::render('catalog/vendor-lookups/form', [
            'lookup' => $this->lookupProps(),
            'item' => null,
            'nextSortOrder' => ((int) $model::max('sort_order')) + 10,
            'canEditCode' => true,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $model = $this->model();
        $model::create($this->validatePayload($request));

        return redirect($this->url())->with('success', __('Saved successfully.'));
    }

    public function edit(int $id): Response
    {
        $item = $this->find($id);

        return Inertia::render('catalog/vendor-lookups/form', [
            'lookup' => $this->lookupProps(),
            'item' => $item->only(['id', 'code', 'name', 'description', 'sort_order', 'is_active']),
            'nextSortOrder' => $item->sort_order,
            'canEditCode' => CodeRenameGuard::canEdit($this->resource(), $item->code),
            'vendorsCount' => Vendor::where($this->vendorColumns()[0], $item->code)->count(),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $item = $this->find($id);
        $oldCode = $item->code;
        $validated = $this->validatePayload($request, $item);

        if ($validated['code'] !== $oldCode) {
            abort_unless(CodeRenameGuard::canEdit($this->resource(), $oldCode), 403, 'You do not have permission to change this code.');
        }

        DB::transaction(function () use ($item, $validated, $oldCode) {
            $item->update($validated);

            if ($validated['code'] !== $oldCode) {
                foreach ($this->vendorColumns() as $column) {
                    Vendor::where($column, $oldCode)->update([$column => $validated['code']]);
                }
            }
        });

        return redirect($this->url())->with('success', __('Saved successfully.'));
    }

    public function destroy(int $id): RedirectResponse
    {
        $item = $this->find($id);
        $inUse = Vendor::where($this->vendorColumns()[0], $item->code)->count();

        if ($inUse > 0) {
            return back()->with('error', __('":code" is used by :count vendor(s) and cannot be deleted. Mark it inactive instead.', [
                'code' => $item->code,
                'count' => $inUse,
            ]));
        }

        $item->delete();

        return redirect($this->url())->with('success', __('Deleted successfully.'));
    }

    private function find(int $id): Model
    {
        $model = $this->model();

        return $model::findOrFail($id);
    }

    /** @return array<string, string> */
    private function lookupProps(): array
    {
        return ['kind' => $this->kind(), 'url' => $this->url(), 'resource' => $this->resource()];
    }

    /** @return array<string, mixed> */
    private function validatePayload(Request $request, ?Model $item = null): array
    {
        $validated = $request->validate([
            // ERP codes, e.g. "C&F" — no spaces, anything else goes
            'code' => ['required', 'string', 'max:50', 'regex:/^\S+$/', Rule::unique($this->resource(), 'code')->ignore($item?->getKey())],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'is_active' => ['boolean'],
        ], [
            'code.regex' => __('The code may not contain spaces.'),
        ]);

        $validated['code'] = trim($validated['code']);
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active', true);

        return $validated;
    }
}
