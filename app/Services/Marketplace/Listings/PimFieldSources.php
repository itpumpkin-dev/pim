<?php

namespace App\Services\Marketplace\Listings;

use App\Http\Controllers\Catalog\MarketplaceAttributeBindingController;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Services\Marketplace\ResolvesProductAttributeValues;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * มาสเตอร์สินค้าออนไลน์: where each field of a listing comes from in PIM — the PIM attributes bound to
 * it ({platform}_attribute_mappings: a main field by target_field, a platform attribute by its key)
 * and what the matched PIM product has there, as the store would show it (a select option as the
 * platform choice it is paired with, else its label). The show / edit pages tag each field with it.
 *
 * A main field takes the first of its PIM attributes with a value (as the push does); `differs`
 * says both have a value and the store's isn't PIM's. HTML (description, short description) and the
 * images are never compared. `rule`: no binding decides it, the push always takes it from there —
 * the images (the `pgallery` gallery, else `pimage`), Lazada's short description when nothing is
 * bound to it (the name).
 *
 * notSent(): what the push never sends (the PIM → store update), so PIM can't feed it.
 */
class PimFieldSources
{
    use ResolvesProductAttributeValues;

    /** the main fields bound by target_field */
    public const FIELDS = ['name', 'description', 'price', 'weight', 'length', 'width', 'height'];

    private const NUMBERS = ['price', 'special_price', 'weight', 'length', 'width', 'height'];

    /** never compared with the store: HTML, and store-hosted vs PIM-hosted image URLs */
    private const UNCOMPARED = ['description', 'short_description', 'images'];

    /**
     * The page's fields the push (LazadaProductSyncService::buildPayload() and the others) never
     * sends: the special price (but on Lazada), and the extra fields it has nothing for.
     */
    /** the page's fields as Lazada attributes: one bound to them goes up instead of the field */
    private const LAZADA_NAMES = [
        'name' => 'name', 'description' => 'description', 'short_description' => 'short_description',
        'price' => 'price', 'special_price' => 'special_price',
        'weight' => 'package_weight', 'length' => 'package_length', 'width' => 'package_width', 'height' => 'package_height',
    ];

    private const NOT_SENT = [
        // Lazada: the special price goes up when bound to its special_price attribute
        'lazada' => [],
        'shopee' => ['special_price', 'condition', 'pre_order', 'days_to_ship'],
        'tiktok' => ['special_price', 'is_cod_allowed'],
        'woocommerce' => ['special_price'],
    ];

    /**
     * What the push never sends, of the page's fields: key => 'field' (the push has no place for
     * it) or 'unbindable' (a platform attribute nothing can be bound to — see unbindable()).
     *
     * @param  list<string>  $keys
     * @return array<string, 'field'|'unbindable'>
     */
    public function notSent(MarketplaceListing $listing, array $keys): array
    {
        $fields = array_values(array_intersect(self::NOT_SENT[(string) $listing->platform] ?? [], $keys));

        return array_fill_keys($fields, 'field') + array_fill_keys($this->unbindable($listing, $keys), 'unbindable');
    }

    /**
     * The page's platform attributes ผูกแอตทริบิวต์สินค้า has no row for, so none can be bound: ones
     * the platform doesn't list among a category's attributes (Lazada's preorder, …) — a category
     * bound to a PIM product group, as that page lists them — or WooCommerce's not on the site.
     *
     * @param  list<string>  $keys  the page's fields (only attr:{id} are looked at)
     * @return list<string>
     */
    public function unbindable(MarketplaceListing $listing, array $keys): array
    {
        $platform = (string) $listing->platform;
        $ids = collect($keys)->filter(fn ($k) => str_starts_with($k, 'attr:'))->map(fn ($k) => substr($k, 5))->values();
        if ($ids->isEmpty() || ! isset(MarketplaceAttributeBindingController::PLATFORMS[$platform])) {
            return [];
        }
        if ($platform === 'woocommerce') {
            $listing->loadMissing('shop');
            $known = DB::table('woocommerce_attributes')->where('woocommerce_site_id', $listing->shop?->woocommerce_site_id)
                ->whereIn(DB::raw('id::text'), $ids)->pluck('id')->map(fn ($id) => (string) $id);
        } else {
            $column = $platform === 'lazada' ? 'lazada_attribute_name' : "{$platform}_attribute_id";
            $known = DB::table("{$platform}_category_attributes")
                ->whereIn('category_id', DB::table('categories')->whereNotNull("{$platform}_category_id")->select("{$platform}_category_id"))
                ->whereIn(DB::raw("{$column}::text"), $ids)
                ->distinct()->pluck($column)->map(fn ($id) => (string) $id);
        }

        return $ids->diff($known)->map(fn ($id) => "attr:{$id}")->values()->all();
    }

    /**
     * @param  array<string, string|null>  $store  the store's values (OnlineProductFields::storeValues())
     * @param  list<string>  $keys  the page's fields: the main ones, images, short_description and attr:{id}
     * @return array<string, array{pim: list<array{code: string, name: string}>, value: ?string, differs: bool, rule: bool}|null> null: not bound
     */
    public function forListing(MarketplaceListing $listing, array $store, array $keys): array
    {
        $platform = (string) $listing->platform;
        $config = MarketplaceAttributeBindingController::PLATFORMS[$platform] ?? null;
        if (! $config) {
            return [];
        }
        $listing->loadMissing('shop', 'product');
        $query = $config['model']::query()->with('attribute')->orderBy('sort_order');
        if ($platform === 'woocommerce') {
            $query->withoutGlobalScopes()->where('woocommerce_site_id', $listing->shop?->woocommerce_site_id);
        }
        /** @var Collection<int, Model> $mappings */
        $mappings = $query->get()->filter(fn ($m) => $m->attribute !== null);
        $product = $listing->product;
        $channelId = $listing->shop?->channel_id;

        $out = [];
        foreach ($keys as $key) {
            if ($key === 'images') {
                $out[$key] = $this->images($platform, $mappings, $product, $channelId);

                continue;
            }
            $rule = false;
            if ($platform === 'lazada' && isset(self::LAZADA_NAMES[$key])) {
                // what is bound to the Lazada attribute of the same name wins: the push lays it over
                // the field (LazadaProductSyncService::buildPayload())
                $bound = $mappings->filter(fn ($m) => $m->target_field === 'lazada_attribute' && $m->lazada_attribute_name === self::LAZADA_NAMES[$key])
                    ->concat(in_array($key, self::FIELDS, true) ? $mappings->where('target_field', $key) : [])->values();
                // the push puts the name in the short description when nothing is bound to it
                if ($bound->isEmpty() && $key === 'short_description') {
                    $bound = $mappings->filter(fn ($m) => $m->target_field === 'lazada_attribute' && $m->lazada_attribute_name === 'name')
                        ->concat($mappings->where('target_field', 'name'))->values();
                    $rule = $bound->isNotEmpty();
                }
            } elseif ($key === 'short_description' && $platform === 'woocommerce') {
                $bound = $mappings->where('target_field', 'short_description');
            } elseif (str_starts_with($key, 'attr:')) {
                $id = substr($key, 5);
                $bound = $mappings->filter(fn ($m) => $m->target_field === $config['attribute_target'] && (string) $m->{$config['key']} === $id);
            } elseif (in_array($key, self::FIELDS, true)) {
                $bound = $mappings->where('target_field', $key);
            } else {
                continue;
            }
            if ($bound->isEmpty()) {
                $out[$key] = null;

                continue;
            }

            $value = null;
            if ($product) {
                foreach ($bound as $mapping) {
                    $value = $this->display($product, $mapping, $platform, $channelId);
                    if ($value !== null) {
                        break;
                    }
                }
            }
            $out[$key] = [
                'pim' => $bound->map(fn ($m) => ['code' => $m->attribute->code, 'name' => $m->attribute->name])->values()->all(),
                'value' => $value,
                'differs' => $product !== null && ! in_array($key, self::UNCOMPARED, true) && $this->differs($key, $value, $store[$key] ?? null),
                'rule' => $rule,
            ];
        }

        return $out;
    }

    /**
     * The images, as the push takes them: the `pgallery` gallery, else `pimage` (WooCommerce: what
     * is bound to its `image` field first); the value is their URLs as the page keeps a list
     * (OnlineProductFields::encodeImages()), at most what the platform takes.
     *
     * @param  Collection<int, Model>  $mappings
     * @return array{pim: list<array{code: string, name: string}>, value: ?string, differs: bool, rule: bool}
     */
    private function images(string $platform, Collection $mappings, ?Product $product, ?int $channelId): array
    {
        $bound = $platform === 'woocommerce' ? $mappings->where('target_field', 'image')->values() : collect();
        $pim = $bound->map(fn ($m) => ['code' => $m->attribute->code, 'name' => $m->attribute->name])
            ->concat(Attribute::whereIn('code', ['pgallery', 'pimage'])->orderByRaw("code = 'pimage'")->get(['code', 'name'])
                ->map(fn ($a) => ['code' => $a->code, 'name' => $a->name]))
            ->unique('code')->values()->all();

        $urls = [];
        if ($product) {
            $urls = $this->resolveProductImageUrls($product, $channelId);
            foreach ($bound as $mapping) {
                $first = $this->resolveFormattedAttributeValue($product, $mapping->attribute->code, $channelId, 'th');
                $first = is_array($first) ? ($first[0] ?? null) : $first;
                if (is_string($first) && $first !== '') {
                    $urls = [$first, ...array_values(array_diff($urls, [$first]))];
                    break;
                }
            }
        }
        $urls = array_slice($urls, 0, OnlineProductFields::MAX_IMAGES[$platform] ?? 9);

        return ['pim' => $pim, 'value' => OnlineProductFields::encodeImages($urls), 'differs' => false, 'rule' => true];
    }

    /** the PIM value of one mapping as the store shows it; null: none */
    private function display(Product $product, Model $mapping, string $platform, ?int $channelId): ?string
    {
        /** @var Attribute $attribute */
        $attribute = $mapping->attribute;
        $formatted = $this->resolveFormattedAttributeValue($product, $attribute->code, $channelId, 'th');
        if ($formatted === null || $formatted === '' || $formatted === []) {
            return null;
        }
        if (! in_array($attribute->type, ['select', 'multiselect'], true)) {
            return is_array($formatted) ? implode(', ', array_filter($formatted, 'is_scalar')) : (string) $formatted;
        }

        $codes = is_array($formatted) ? $formatted : (str_starts_with(trim((string) $formatted), '[') ? (json_decode((string) $formatted, true) ?: []) : explode(',', (string) $formatted));
        $codes = collect($codes)->filter(fn ($c) => is_scalar($c) && trim((string) $c) !== '')->map(fn ($c) => trim((string) $c))->values();
        $options = AttributeOption::where('attribute_id', $attribute->id)->whereIn('code', $codes)->get()->keyBy('code');
        // the platform choice each option is paired with (จับคู่ตัวเลือก)
        $optionModel = MarketplaceAttributeBindingController::PLATFORMS[$platform]['option_model'] ?? null;
        $paired = $optionModel && $options->isNotEmpty()
            ? $optionModel::where("{$platform}_attribute_mapping_id", $mapping->getKey())
                ->whereIn('attribute_option_id', $options->pluck('id'))
                ->pluck("{$platform}_option_label", 'attribute_option_id')
            : collect();

        $labels = $codes->map(function (string $code) use ($options, $paired) {
            $option = $options->get($code);

            return $option ? ($paired->get($option->id) ?: ($option->admin_label ?: $code)) : $code;
        })->filter()->values();

        return $labels->isEmpty() ? null : $labels->implode(', ');
    }

    private function differs(string $key, ?string $pim, ?string $store): bool
    {
        // PIM has none (the page says so on its own), or the store has none: nothing to compare
        if ($pim === null || $store === null) {
            return false;
        }
        if (in_array($key, self::NUMBERS, true)) {
            $a = str_replace([',', ' '], '', $pim);
            $b = str_replace([',', ' '], '', $store);
            if (is_numeric($a) && is_numeric($b)) {
                return abs((float) $a - (float) $b) >= 0.0005;
            }
        }
        $set = fn (string $v) => collect(explode(',', $v))->map(fn ($s) => mb_strtolower(trim($s)))->filter(fn ($s) => $s !== '')->sort()->values()->all();

        return str_starts_with($key, 'attr:') ? $set($pim) !== $set($store) : trim($pim) !== trim($store);
    }
}
