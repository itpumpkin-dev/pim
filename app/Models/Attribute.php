<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class Attribute extends Model
{
    use Auditable, SoftDeletes;

    protected $with = ['translations'];

    /**
     * Bound to a catalog Master (`master_source`: its options mirror that master) — the
     * "ผูกกับมาสเตอร์" column of the attribute list. Not a table column: the list sorts and
     * filters on master_source itself (AttributeController::HAS_MASTER_SQL).
     */
    protected function hasMaster(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: fn () => ($this->master_source ?? '') !== '',
        );
    }

    protected function name(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function ($value) {
                if ($this->relationLoaded('translations')) {
                    $localeId = Locale::idForCode(app()->getLocale());
                    if ($localeId) {
                        $translation = $this->translations->firstWhere('locale_id', $localeId);
                        if ($translation && ! empty(trim((string) $translation->label))) {
                            return $translation->label;
                        }
                    }
                }

                return $value;
            }
        );
    }

    protected $fillable = [
        'code',
        'name',
        'type',
        'swatch_type',
        'master_source',
        'api_source_id',
        'auto_created_platform',
        'is_required',
        'is_unique',
        'is_locale_based',
        'is_ai_translate',
        'is_channel_based',
        'is_filterable',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'is_unique' => 'boolean',
            'is_locale_based' => 'boolean',
            'is_ai_translate' => 'boolean',
            'is_channel_based' => 'boolean',
            'is_filterable' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function apiSource(): BelongsTo
    {
        return $this->belongsTo(AttributeApiSource::class, 'api_source_id');
    }

    public function options(): HasMany
    {
        // Without an explicit order, Postgres has no guaranteed row order
        // (unlike MySQL's incidental primary-key ordering), so every select
        // dropdown built from this relation was showing options in an
        // effectively arbitrary order instead of the intended sort_order
        // sequence used for reordering them in the admin UI. Ties (master-mirrored
        // options are all sort_order 0) fall back to A→Z by label, then id.
        return $this->hasMany(AttributeOption::class)->orderBy('sort_order')->orderBy('admin_label')->orderBy('id');
    }

    public function families(): BelongsToMany
    {
        return $this->belongsToMany(AttributeFamily::class, 'family_attributes', 'attribute_id', 'family_id')
            ->using(FamilyAttribute::class)
            ->withPivot('attribute_group_id', 'sort_order')
            ->orderByPivot('sort_order');
    }

    public function values(): HasMany
    {
        return $this->hasMany(ProductValue::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(AttributeTranslation::class);
    }

    private const CODE_MAP_VERSION_KEY = 'attributes:code_map:version';

    /**
     * Cached code => id lookup, for the many call sites that only need an
     * attribute's id (e.g. resolving 'pname'/'price'/'qty' to a column id
     * for a query) and previously ran a fresh `where('code', ...)->value('id')`
     * query on every request. Only create/delete and a code rename (the
     * `attributes.edit_code` permission, AttributeController::update()) change
     * it — each bumps the version, see bumpCodeMapVersion().
     */
    public static function idForCode(string $code): ?int
    {
        return static::codeToIdMap()[$code] ?? null;
    }

    public static function codeToIdMap(): array
    {
        return Cache::rememberForever(
            'attributes.code_to_id:v'.static::codeMapVersion(),
            fn () => static::query()->pluck('id', 'code')->all()
        );
    }

    public static function codeMapVersion(): int
    {
        return (int) Cache::get(self::CODE_MAP_VERSION_KEY, 1);
    }

    /**
     * Call after creating, deleting or renaming an attribute (see
     * AttributeController::store()/update()/destroy()) so idForCode()/codeToIdMap()
     * stop serving a stale set of codes.
     */
    public static function bumpCodeMapVersion(): void
    {
        Cache::forever(self::CODE_MAP_VERSION_KEY, self::codeMapVersion() + 1);
    }

    private const LIST_VERSION_KEY = 'attributes:list:version';

    /**
     * Cached id/code/name/type/is_filterable list for every attribute —
     * used by ProductController::index() for the grid's per-row
     * attribute_values map and "Add Filter" dropdown, previously re-queried
     * on every grid page/sort/filter/search. Unlike codeToIdMap() above,
     * name/type/is_filterable can change on update (not just create/
     * delete), so update() also bumps this — see
     * AttributeController::store()/update()/destroy().
     *
     * Scoped to a single cache entry PER LOCALE (key suffix `:l{localeId}`),
     * each holding only that locale's `translations` row per attribute —
     * NOT the model's default `$with = ['translations']` (every locale, on
     * every attribute). That used to bake every locale's translation into
     * one `rememberForever` blob, so this cache's serialized size scaled
     * with attributes × locales, unbounded — on a catalog with many
     * attributes and several admin UI locales, unserializing that single
     * blob (Illuminate\Cache\RedisStore::unserialize()) could exhaust PHP's
     * memory_limit well before the request finished, taking down every page
     * that calls this (ProductController::index() first, on every load).
     * One locale's translation per attribute here keeps the per-locale
     * entry's size proportional to attribute count only.
     */
    public static function cachedList(): Collection
    {
        $localeId = Locale::idForCode(app()->getLocale());

        return Cache::rememberForever(
            'attributes.list:v'.static::listVersion().':l'.($localeId ?? 0),
            fn () => static::query()
                ->with(['translations' => fn ($q) => $localeId
                    ? $q->where('locale_id', $localeId)
                    : $q->whereRaw('1 = 0')])
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'type', 'is_filterable'])
        );
    }

    public static function listVersion(): int
    {
        return (int) Cache::get(self::LIST_VERSION_KEY, 1);
    }

    public static function bumpListVersion(): void
    {
        Cache::forever(self::LIST_VERSION_KEY, self::listVersion() + 1);
    }
}
