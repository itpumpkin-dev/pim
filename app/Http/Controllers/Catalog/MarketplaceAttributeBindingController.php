<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaAttributeOptionMapping;
use App\Models\ShopeeAttribute;
use App\Models\ShopeeAttributeMapping;
use App\Models\ShopeeAttributeOptionMapping;
use App\Models\TikTokAttribute;
use App\Models\TikTokAttributeMapping;
use App\Models\TikTokAttributeOptionMapping;
use App\Models\User;
use App\Models\WooCommerceAttribute;
use App\Models\WooCommerceAttributeMapping;
use App\Services\WooCommerce\WooCommerceSiteContext;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ผูกแอตทริบิวต์สินค้า: every PIM attribute with what it feeds on each marketplace — one of the
 * platform's own payload fields (ชื่อสินค้า, ราคา, …) or one of its attributes — from
 * {platform}_attribute_mappings (one row per PIM attribute, the same rows the per-platform
 * จับคู่เนื้อหา pages edit). Saving goes through that platform's own
 * {Platform}AttributeMappingController::update(), so its rules (a video field takes a video
 * attribute only, a choice field a select attribute, …) stay in one place.
 *
 * WooCommerce is the primary site's mappings (the default WooCommerceSiteContext), like the
 * product group's edit page.
 *
 * A PIM select / multiselect attribute bound to a platform attribute with its own choices also
 * pairs each of its options with one of those (จับคู่ตัวเลือก — {platform}_attribute_option_mappings,
 * through the platform controller's updateOptionMappings()). WooCommerce has no such pairing.
 *
 * แก้ไขล่าสุดเมื่อ / โดย is the latest of the attribute's mapping rows (updated_at / updated_by); a
 * mapping removed leaves no row, so it doesn't count.
 */
class MarketplaceAttributeBindingController extends Controller
{
    public const PLATFORMS = [
        'lazada' => [
            'label' => 'Lazada',
            'table' => 'lazada_attribute_mappings',
            'model' => LazadaAttributeMapping::class,
            'attribute_model' => LazadaAttribute::class,
            'key' => 'lazada_attribute_name',
            'attribute_target' => 'lazada_attribute',
            'controller' => LazadaAttributeMappingController::class,
            'fields' => ['name', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'],
            'option_model' => LazadaAttributeOptionMapping::class,
        ],
        'shopee' => [
            'label' => 'Shopee',
            'table' => 'shopee_attribute_mappings',
            'model' => ShopeeAttributeMapping::class,
            'attribute_model' => ShopeeAttribute::class,
            'key' => 'shopee_attribute_id',
            'attribute_target' => 'shopee_attribute',
            'controller' => ShopeeAttributeMappingController::class,
            'fields' => ['name', 'price', 'qty', 'weight', 'length', 'width', 'height', 'description', 'video'],
            'option_model' => ShopeeAttributeOptionMapping::class,
        ],
        'tiktok' => [
            'label' => 'TikTok',
            'table' => 'tiktok_attribute_mappings',
            'model' => TikTokAttributeMapping::class,
            'attribute_model' => TikTokAttribute::class,
            'key' => 'tiktok_attribute_id',
            'attribute_target' => 'tiktok_attribute',
            'controller' => TikTokAttributeMappingController::class,
            'fields' => ['name', 'price', 'qty', 'weight', 'length', 'width', 'height', 'description', 'video'],
            'option_model' => TikTokAttributeOptionMapping::class,
        ],
        'woocommerce' => [
            'label' => 'WooCommerce',
            'table' => 'woocommerce_attribute_mappings',
            'model' => WooCommerceAttributeMapping::class,
            'attribute_model' => WooCommerceAttribute::class,
            'key' => 'woocommerce_attribute_id',
            'attribute_target' => 'wc_attribute',
            'controller' => WooCommerceAttributeMappingController::class,
            'fields' => ['name', 'description', 'short_description', 'price', 'image', 'qty', 'weight', 'length', 'width', 'height', 'video'],
            'option_model' => null,
        ],
    ];

    /** the platforms' own payload fields (target_field other than {platform}_attribute) */
    public const FIELD_LABEL = [
        'name' => 'ชื่อสินค้า',
        'price' => 'ราคา',
        'qty' => 'จำนวนสต็อก',
        'weight' => 'น้ำหนัก',
        'length' => 'ความยาว',
        'width' => 'ความกว้าง',
        'height' => 'ความสูง',
        'description' => 'รายละเอียดสินค้า',
        'short_description' => 'รายละเอียดสั้น',
        'image' => 'รูปภาพ',
        'video' => 'วิดีโอ',
    ];

    /** Shopee's input_type */
    private const SHOPEE_INPUT_TYPE = [
        1 => 'ตัวเลือกเดียว',
        2 => 'ตัวเลือกเดียว / พิมพ์เองได้',
        3 => 'ข้อความ',
        4 => 'หลายตัวเลือก',
        5 => 'หลายตัวเลือก / พิมพ์เองได้',
    ];

    /** who made the latest change (users as mapper) */
    private const MAPPER_NAME = "coalesce(nullif(trim(concat_ws(' ', mapper.first_name, mapper.last_name)), ''), mapper.username)";

    public function index(Request $request): Response
    {
        $perPage = (int) $request->input('per_page', 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }

        $table = TableQuery::make($request, [
            'attribute' => TableColumn::text('pr.attr_name'),
            'type' => TableColumn::option('pr.attr_type'),
            'platform' => TableColumn::option('pr.platform'),
            'category' => TableColumn::text('pr.category_name'),
            // แมพแล้ว first when sorted ascending
            'pim' => TableColumn::option('pr.pim_count')
                ->filterUsing(function ($query, string $value) {
                    match ($value) {
                        'mapped', TableColumn::FILLED => $query->where('pr.pim_count', '>', 0),
                        'unmapped', TableColumn::EMPTY => $query->where('pr.pim_count', 0),
                        default => null,
                    };
                })
                ->sortBy(DB::raw('(pr.pim_count = 0)')),
        ]);

        $search = trim((string) $request->input('search', ''));
        $like = '%'.TableQuery::escapeLike($search).'%';
        $rows = $this->platformRowsQuery()
            ->when($search !== '', fn ($q) => $q->where(fn ($qq) => $qq
                ->where('pr.attr_name', 'ilike', $like)
                ->orWhere('pr.attr_key', 'ilike', $like)
                ->orWhere('pr.category_name', 'ilike', $like)
                ->orWhereRaw('pr.pim::text ilike ?', [$like])))
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q
                ->orderBy('pr.platform_order')
                ->orderBy('pr.category_name')
                ->orderByDesc('pr.mandatory')
                ->orderBy('pr.attr_name')))
            ->paginate($perPage)
            ->withQueryString();
        $rows->getCollection()->transform(fn (object $row) => $this->platformRow($row));

        $user = $request->user();

        return Inertia::render('catalog/marketplace/attribute-binding', [
            'rows' => $rows,
            'platforms' => collect(self::PLATFORMS)->map(fn (array $p, string $key) => [
                'value' => $key,
                'label' => $p['label'],
                'can_edit' => $this->mayEdit($user, $key),
                // target_field of one of the platform's attributes
                'attribute_target' => $p['attribute_target'],
            ])->values(),
            'types' => $this->platformRowsQuery()->distinct()->orderBy('pr.attr_type')->pluck('pr.attr_type')->filter()->values(),
            'filters' => ['search' => $search, 'per_page' => $perPage, ...$table->props()],
        ]);
    }

    /**
     * the dialog's right side: PIM attributes by name / code (the first 50), each with what it
     * feeds on the platform now — mapping one already bound elsewhere moves it here
     */
    public function pimAttributes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'string', 'in:'.implode(',', array_keys(self::PLATFORMS))],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($validated['q'] ?? ''));
        $like = '%'.TableQuery::escapeLike($search).'%';
        $attributes = $this->rowsQuery()
            ->when($search !== '', fn ($q) => $q->where(fn ($qq) => $qq
                ->where('attributes.code', 'ilike', $like)
                ->orWhere('attributes.name', 'ilike', $like)
                ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', $like))))
            ->orderBy('attributes.code')
            ->limit(50)
            ->get();
        $targets = $this->targetNames($attributes);

        return response()->json($attributes->map(function (Attribute $attribute) use ($targets, $validated) {
            $row = $this->row($attribute, $targets);

            return ['id' => $row['id'], 'code' => $row['code'], 'name' => $row['name'], 'type' => $row['type'], 'binding' => $row['bindings'][$validated['platform']]];
        })->values());
    }

    /**
     * binds the PIM attribute to one of the platform's payload fields (target_field) or to one of its
     * attributes (target_field {platform}_attribute + platform_attribute) — through the platform's own
     * mapping controller
     */
    public function update(Request $request, Attribute $attribute): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'string', 'in:'.implode(',', array_keys(self::PLATFORMS))],
            // null: ยกเลิกการแมพ (the mapping row and its option pairs go)
            'target_field' => ['present', 'nullable', 'string'],
            'platform_attribute' => ['nullable', 'string'],
            // the table's row the dialog came from (its platform attribute, in its category), answered fresh as `row`
            'row_attribute' => ['nullable', 'string'],
            'row_category_id' => ['nullable', 'integer'],
        ]);
        $platform = $validated['platform'];
        abort_unless($this->mayEdit($request->user(), $platform), 403);

        $config = self::PLATFORMS[$platform];
        $toAttribute = $validated['target_field'] === $config['attribute_target'];
        $entry = [
            'attribute_id' => $attribute->id,
            'target_field' => $validated['target_field'],
            $config['key'] => $toAttribute ? ($validated['platform_attribute'] ?? null) : null,
            // the order among the PIM attributes feeding one field (the first with a value wins) stays
            'sort_order' => (int) ($config['model']::where('attribute_id', $attribute->id)->value('sort_order') ?? 0),
        ];
        if (in_array($platform, ['shopee', 'woocommerce'], true) && $entry[$config['key']] !== null) {
            $entry[$config['key']] = (int) $entry[$config['key']];
        }

        app($config['controller'])->update($this->innerRequest($request, ['mappings' => [$entry]]));

        $row = isset($validated['row_attribute']) ? $this->freshPlatformRow($platform, $validated['row_attribute'], $validated['row_category_id'] ?? null) : null;

        return response()->json(['attribute' => $this->freshRow($attribute), 'row' => $row]);
    }

    /**
     * จับคู่ตัวเลือก: the PIM attribute's options, the choices of the platform attribute it is bound
     * to and the pairs so far — `needed` false when there is nothing to pair (not bound to a platform
     * attribute with choices, or the PIM attribute has no options)
     */
    public function options(Attribute $attribute, string $platform): JsonResponse
    {
        abort_unless(isset(self::PLATFORMS[$platform]), 404);

        return response()->json($this->optionsData($attribute, $platform));
    }

    /** saves the pairs (value null: no pair) through the platform's own updateOptionMappings() */
    public function updateOptions(Request $request, Attribute $attribute, string $platform): JsonResponse
    {
        abort_unless(isset(self::PLATFORMS[$platform]), 404);
        abort_unless($this->mayEdit($request->user(), $platform), 403);
        $validated = $request->validate([
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.attribute_option_id' => ['required', 'integer'],
            'mappings.*.value' => ['nullable', 'string'],
        ]);

        $data = $this->optionsData($attribute, $platform);
        if (! $data['needed']) {
            return response()->json(['message' => 'แอตทริบิวต์นี้ยังไม่ได้แมพกับแอตทริบิวต์แบบตัวเลือกของ '.self::PLATFORMS[$platform]['label']], 422);
        }
        $pimOptionIds = collect($data['pim_options'])->pluck('id');
        $labels = collect($data['platform_options'])->pluck('label', 'value');
        $entries = [];
        foreach ($validated['mappings'] as $index => $pair) {
            $value = $pair['value'] ?? null;
            if (! $pimOptionIds->contains($pair['attribute_option_id']) || ($value !== null && ! $labels->has($value))) {
                return response()->json(['message' => 'ตัวเลือกที่ส่งมาไม่ตรงกับแอตทริบิวต์นี้', 'errors' => ["mappings.{$index}" => ['ตัวเลือกไม่ถูกต้อง']]], 422);
            }
            $entries[] = [
                "{$platform}_attribute_mapping_id" => $data['mapping_id'],
                'attribute_option_id' => (int) $pair['attribute_option_id'],
                "{$platform}_option_value" => $value,
                "{$platform}_option_label" => $value !== null ? $labels[$value] : null,
            ];
        }

        app(self::PLATFORMS[$platform]['controller'])->updateOptionMappings($this->innerRequest($request, ['mappings' => $entries]));

        return response()->json($this->optionsData($attribute, $platform));
    }

    public function mayEdit(?User $user, string $platform): bool
    {
        return (bool) $user?->hasPermission("marketplace_{$platform}", "edit_attribute_mapping_{$platform}");
    }

    /** the platform controller's own request: the mappings as posted, JSON answered, same user */
    private function innerRequest(Request $request, array $input): Request
    {
        $inner = Request::create($request->url(), 'POST', $input);
        $inner->headers->set('Accept', 'application/json');
        $inner->setUserResolver(fn () => $request->user());

        return $inner;
    }

    /** @return array<string, mixed> */
    private function freshRow(Attribute $attribute): array
    {
        $row = $this->rowsQuery()->where('attributes.id', $attribute->id)->firstOrFail();

        return $this->row($row, $this->targetNames(collect([$row])));
    }

    /** @return array<string, mixed> */
    private function optionsData(Attribute $attribute, string $platform): array
    {
        $config = self::PLATFORMS[$platform];
        $none = ['needed' => false, 'mapping_id' => null, 'pim_options' => [], 'platform_options' => [], 'pairs' => (object) []];
        if (! $config['option_model']) {
            return $none;
        }
        /** @var Model|null $mapping */
        $mapping = $config['model']::where('attribute_id', $attribute->id)->where('target_field', $config['attribute_target'])->first();
        $platformOptions = $mapping ? $this->platformOptions($platform, (string) $mapping->{$config['key']}) : [];
        $pimOptions = $attribute->options()->orderBy('sort_order')->get()
            ->map(fn ($o) => ['id' => $o->id, 'code' => $o->code, 'label' => $o->admin_label ?: $o->code])->values()->all();
        if (! $mapping || $platformOptions === [] || $pimOptions === []) {
            return [...$none, 'platform_options' => $platformOptions, 'pim_options' => $pimOptions];
        }

        return [
            'needed' => true,
            'mapping_id' => $mapping->id,
            'pim_options' => $pimOptions,
            'platform_options' => $platformOptions,
            // attribute option id → the platform choice's value
            'pairs' => (object) $config['option_model']::where("{$platform}_attribute_mapping_id", $mapping->id)
                ->pluck("{$platform}_option_value", 'attribute_option_id')->all(),
        ];
    }

    /**
     * a platform attribute's own choices as value / label — the same values the per-platform
     * จับคู่ตัวเลือก dialogs send; [] when it takes a free value
     *
     * @return list<array{value: string, label: string}>
     */
    private function platformOptions(string $platform, string $key): array
    {
        $attribute = $platform === 'lazada'
            ? LazadaAttribute::find($key)
            : self::PLATFORMS[$platform]['attribute_model']::find($key);
        if (! $attribute) {
            return [];
        }
        $isChoice = match ($platform) {
            'lazada' => in_array($attribute->input_type, ['singleSelect', 'multiSelect', 'enumInput', 'multiEnumInput'], true),
            'shopee' => in_array((int) $attribute->input_type, [1, 2, 4, 5], true),
            'tiktok' => ! $attribute->is_customizable,
            default => false,
        };
        if (! $isChoice) {
            return [];
        }

        return collect($attribute->options ?? [])
            ->filter(fn ($o) => is_array($o) && (isset($o['value_id']) || isset($o['id'])))
            ->map(fn ($o) => [
                'value' => (string) ($o['value_id'] ?? $o['id']),
                'label' => (string) ($o['original_value_name'] ?? $o['name'] ?? ($o['value_id'] ?? $o['id'])),
            ])
            ->unique('value')
            ->values()
            ->all();
    }

    /**
     * the table's rows: each platform attribute in each platform category bound to a PIM product group
     * (their attributes fetched — {platform}_category_attributes), WooCommerce's attributes (every
     * category's, of the primary site) once each — with the PIM attributes bound to it
     */
    private function platformRowsQuery(): QueryBuilder
    {
        $wooSite = (int) WooCommerceSiteContext::id();
        $pim = fn (string $table, string $column, string $target, string $value, string $extra = '') => "cross join lateral (
            select count(*)::int as n, coalesce(json_agg(json_build_object('id', pa.id, 'code', pa.code, 'name', pa.name) order by pa.code), '[]'::json) as list
            from {$table} m join attributes pa on pa.id = m.attribute_id
            where m.target_field = '{$target}' and m.{$column} = {$value}{$extra}
        ) pim";
        $bound = fn (string $platform) => "ca.category_id in (select {$platform}_category_id from categories where {$platform}_category_id is not null)";
        $category = fn (string $platform) => "join {$platform}_categories c on c.id = ca.category_id left join {$platform}_categories cp on cp.id = c.parent_id";
        $columns = 'ca.category_id::bigint as category_id, c.name as category_name, cp.name as category_parent, ca.mandatory, pim.n as pim_count, pim.list as pim';

        $sql = implode(' union all ', [
            "select 'lazada' as platform, 1 as platform_order, ca.lazada_attribute_name as attr_key,
                coalesce(nullif(a.label_th, ''), nullif(a.label, ''), a.name) as attr_name,
                case a.input_type when 'singleSelect' then 'ตัวเลือกเดียว' when 'multiSelect' then 'หลายตัวเลือก'
                    when 'enumInput' then 'ตัวเลือกเดียว / พิมพ์เองได้' when 'multiEnumInput' then 'หลายตัวเลือก / พิมพ์เองได้'
                    when 'text' then 'ข้อความ' when 'richText' then 'ข้อความจัดรูปแบบ' when 'numeric' then 'ตัวเลข' when 'date' then 'วันที่' when 'img' then 'รูปภาพ'
                    else a.input_type end as attr_type, {$columns}
             from lazada_category_attributes ca join lazada_attributes a on a.name = ca.lazada_attribute_name {$category('lazada')}
             {$pim('lazada_attribute_mappings', 'lazada_attribute_name', 'lazada_attribute', 'ca.lazada_attribute_name')}
             where {$bound('lazada')}",
            "select 'shopee', 2, ca.shopee_attribute_id::text, a.name,
                case a.input_type when 1 then 'ตัวเลือกเดียว' when 2 then 'ตัวเลือกเดียว / พิมพ์เองได้' when 3 then 'ข้อความ'
                    when 4 then 'หลายตัวเลือก' when 5 then 'หลายตัวเลือก / พิมพ์เองได้' else a.input_type::text end, {$columns}
             from shopee_category_attributes ca join shopee_attributes a on a.id = ca.shopee_attribute_id {$category('shopee')}
             {$pim('shopee_attribute_mappings', 'shopee_attribute_id', 'shopee_attribute', 'ca.shopee_attribute_id')}
             where {$bound('shopee')}",
            "select 'tiktok', 3, ca.tiktok_attribute_id::text, a.name,
                case when a.is_multiple_selection then 'หลายตัวเลือก' else 'ตัวเลือกเดียว' end
                    || case when a.is_customizable then ' / พิมพ์เองได้' else '' end, {$columns}
             from tiktok_category_attributes ca join tiktok_attributes a on a.id::text = ca.tiktok_attribute_id::text {$category('tiktok')}
             {$pim('tiktok_attribute_mappings', 'tiktok_attribute_id', 'tiktok_attribute', 'ca.tiktok_attribute_id', '')}
             where {$bound('tiktok')}",
            "select 'woocommerce', 4, a.id::text, a.name,
                case a.type when 'select' then 'ตัวเลือก' else a.type end, null::bigint, null, null, false, pim.n, pim.list
             from woocommerce_attributes a
             {$pim('woocommerce_attribute_mappings', 'woocommerce_attribute_id', 'wc_attribute', 'a.id', " and m.woocommerce_site_id = {$wooSite}")}
             where a.woocommerce_site_id = {$wooSite}",
        ]);

        return DB::query()->fromSub(DB::query()->fromRaw("({$sql}) as u"), 'pr');
    }

    /** @return array<string, mixed>|null */
    private function freshPlatformRow(string $platform, string $key, ?int $categoryId): ?array
    {
        $row = $this->platformRowsQuery()
            ->where('pr.platform', $platform)
            ->where('pr.attr_key', $key)
            ->when($categoryId !== null, fn ($q) => $q->where('pr.category_id', $categoryId), fn ($q) => $q->whereNull('pr.category_id'))
            ->first();

        return $row ? $this->platformRow($row) : null;
    }

    /** @return array<string, mixed> */
    private function platformRow(object $row): array
    {
        return [
            'key' => "{$row->platform}:".($row->category_id ?? '*').":{$row->attr_key}",
            'platform' => $row->platform,
            'attribute_key' => (string) $row->attr_key,
            'attribute_name' => $row->attr_name,
            'type' => $row->attr_type,
            'mandatory' => (bool) $row->mandatory,
            // null: WooCommerce (its attributes are every category's)
            'category' => $row->category_id !== null
                ? ['id' => (int) $row->category_id, 'name' => $row->category_name, 'parent' => $row->category_parent]
                : null,
            // the PIM attributes bound to it (the mapping is the platform attribute's, in every category)
            'pim' => json_decode((string) $row->pim, true) ?: [],
        ];
    }

    /** the attributes with their mapping row on each platform and the latest change of those */
    private function rowsQuery(): Builder
    {
        $query = Attribute::query()->select('attributes.*');
        $wooSite = WooCommerceSiteContext::id();
        foreach (self::PLATFORMS as $key => $p) {
            $query->leftJoin("{$p['table']} as {$key}_map", function (JoinClause $join) use ($key, $wooSite) {
                $join->on("{$key}_map.attribute_id", '=', 'attributes.id');
                if ($key === 'woocommerce') {
                    $join->where("{$key}_map.woocommerce_site_id", '=', $wooSite);
                }
            })
                ->addSelect([
                    "{$key}_map.id as {$key}_map_id",
                    "{$key}_map.target_field as {$key}_target_field",
                    "{$key}_map.{$p['key']} as {$key}_target_key",
                ]);
        }
        $changes = collect(array_keys(self::PLATFORMS))
            ->map(fn (string $key) => "({$key}_map.updated_at, {$key}_map.updated_by)")
            ->implode(', ');

        return $query
            ->leftJoinLateral("select changed_at, changed_by from (values {$changes}) as v(changed_at, changed_by) where changed_at is not null order by changed_at desc limit 1", 'last_change')
            ->leftJoin('users as mapper', 'mapper.id', '=', 'last_change.changed_by')
            ->addSelect(['last_change.changed_at as mapping_updated_at', DB::raw(self::MAPPER_NAME.' as mapping_updated_by')]);
    }

    /**
     * the platform attributes the rows are bound to: platform → its key → its name
     *
     * @param  Collection<int, Attribute>  $rows
     * @return array<string, array<string, string>>
     */
    private function targetNames($rows): array
    {
        $names = [];
        foreach (self::PLATFORMS as $key => $p) {
            $ids = $rows->pluck("{$key}_target_key")->filter()->unique()->values();
            $names[$key] = $ids->isEmpty() ? [] : match ($key) {
                'lazada' => LazadaAttribute::whereIn('name', $ids)->get()
                    ->mapWithKeys(fn (LazadaAttribute $a) => [$a->name => $a->label_th ?: ($a->label ?: $a->name)])->all(),
                default => $p['attribute_model']::whereIn('id', $ids)->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(string) $id => $name])->all(),
            };
        }

        return $names;
    }

    /**
     * @param  array<string, array<string, string>>  $targets
     * @return array<string, mixed>
     */
    private function row(Attribute $attribute, array $targets): array
    {
        return [
            'id' => $attribute->id,
            'code' => $attribute->code,
            'name' => $attribute->name,
            'type' => $attribute->type,
            // per platform: what it is bound to, null when not bound
            'bindings' => collect(self::PLATFORMS)->map(function (array $p, string $key) use ($attribute, $targets) {
                if (! $attribute->{"{$key}_map_id"}) {
                    return null;
                }
                $field = (string) $attribute->{"{$key}_target_field"};
                $target = $attribute->{"{$key}_target_key"} !== null ? (string) $attribute->{"{$key}_target_key"} : null;

                return $field === $p['attribute_target']
                    ? ['target_field' => $field, 'platform_attribute' => $target, 'label' => $targets[$key][$target] ?? $target]
                    : ['target_field' => $field, 'platform_attribute' => null, 'label' => 'ฟิลด์: '.(self::FIELD_LABEL[$field] ?? $field)];
            })->all(),
            'updated_at' => $attribute->mapping_updated_at ? Carbon::parse($attribute->mapping_updated_at)->toIso8601String() : null,
            'updated_by' => $attribute->mapping_updated_by,
        ];
    }
}
