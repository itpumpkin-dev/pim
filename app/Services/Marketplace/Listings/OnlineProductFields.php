<?php

namespace App\Services\Marketplace\Listings;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\MarketplaceListingDraft;

/**
 * มาสเตอร์สินค้าออนไลน์: a marketplace listing as its store has it — what the last sync stored
 * (marketplace_listings + the item's marketplace_listing_details) — with the edits not sent yet
 * (marketplace_listing_drafts) over it. The page that shows and edits it is OnlineProductController.
 *
 * Editable (EDITABLE): the name, description, images (`images`: a JSON list of URLs, the first the
 * main one), price, sale price, package weight / size, and the value of each platform attribute
 * the item has (`attr:{id}`), plus the platform's extra fields (OnlineProductExtras). Shown only: stock (the stock system's), video, brand, category,
 * status, the item's other variants. The name, description, images, package and attributes are
 * the item's — every variant of it shares them; the price is the variant's.
 */
class OnlineProductFields
{
    public const EDITABLE = ['name', 'description', 'images', 'price', 'special_price', 'weight', 'length', 'width', 'height'];

    /** item-level: shared by every variant of the item */
    public const ITEM_LEVEL = ['name', 'description', 'images', 'weight', 'length', 'width', 'height'];

    /** HTML fields: compared as they read (htmlCanonical()) */
    public const HTML = ['description', 'short_description'];

    /** the most images an item takes on each platform */
    public const MAX_IMAGES = ['lazada' => 8, 'shopee' => 9, 'tiktok' => 9, 'woocommerce' => 20];

    private const PACKAGE_KEYS = ['weight' => 'weight_kg', 'length' => 'length_cm', 'width' => 'width_cm', 'height' => 'height_cm'];

    public function __construct(private readonly OnlineProductExtras $extras) {}

    public function detail(MarketplaceListing $listing): ?MarketplaceListingDetail
    {
        return MarketplaceListingDetail::where('sales_platform_shop_id', $listing->sales_platform_shop_id)
            ->where('item_id', $listing->item_id)->first();
    }

    /**
     * What the store has for each editable field (null: none), attributes as `attr:{id}` =>
     * comma-joined values.
     *
     * @return array<string, string|null>
     */
    public function storeValues(MarketplaceListing $listing, ?MarketplaceListingDetail $detail): array
    {
        $package = is_array($detail?->package) ? $detail->package : [];
        // the variant's price from the details when they are newer than the listing sync
        $variant = $detail?->fetched_at && (! $listing->last_synced_at || $detail->fetched_at->gte($listing->last_synced_at))
            ? $this->variant($listing, $detail) : null;
        $text = fn ($v) => is_scalar($v) && $v !== '' ? (string) $v : null;

        $values = [
            'name' => $text($detail?->name ?: $listing->name),
            'description' => $text($detail?->description ?: $detail?->description_text),
            'images' => self::encodeImages($detail?->images ?? []),
            'price' => $text($variant['price'] ?? $listing->price),
            'special_price' => $text($variant['special_price'] ?? null),
        ];
        foreach (self::PACKAGE_KEYS as $field => $key) {
            $values[$field] = $text($package[$key] ?? null);
        }
        foreach ($this->attributes($detail) as $attribute) {
            $values['attr:'.$attribute['id']] = $text(implode(', ', $attribute['values']));
        }

        return $values + $this->extras->storeValues((string) $listing->platform, $detail);
    }

    /** @return list<array{id: string, name: string, values: list<string>}> the item's platform attributes */
    public function attributes(?MarketplaceListingDetail $detail): array
    {
        return collect(is_array($detail?->attributes) ? $detail->attributes : [])
            ->filter(fn ($a) => is_array($a) && is_scalar($a['id'] ?? $a['name'] ?? null))
            ->map(fn ($a) => [
                'id' => (string) ($a['id'] ?? $a['name']),
                'name' => (string) (is_scalar($a['name'] ?? null) ? $a['name'] : $a['id']),
                'values' => collect(is_array($a['values'] ?? null) ? $a['values'] : [])->filter(fn ($v) => is_scalar($v) && $v !== '')->map(fn ($v) => (string) $v)->values()->all(),
            ])
            ->values()->all();
    }

    /** @return array<string, mixed>|null the listing's own variant in the details */
    public function variant(MarketplaceListing $listing, ?MarketplaceListingDetail $detail): ?array
    {
        return collect($detail?->variants ?? [])->first(fn ($v) => (string) ($v['variant_id'] ?? '') === (string) $listing->variant_id);
    }

    /** a field key this page can edit for the listing: a main field, an attribute or an extra field the item has */
    public function editable(string $key, array $storeValues): bool
    {
        return in_array($key, self::EDITABLE, true) || array_key_exists($key, $storeValues);
    }

    /**
     * Saves the edited values as the listing's draft: only what differs from the store; nothing
     * left: no draft. A field not in $input keeps its draft value (the page sends only the fields
     * edited); one already in the draft keeps the store value it was first changed from (`base`),
     * unless it is edited again.
     *
     * @param  array<string, string|null>  $input  field key => value
     */
    public function saveDraft(MarketplaceListing $listing, array $input, int $userId): ?MarketplaceListingDraft
    {
        $store = $this->storeValues($listing, $this->detail($listing));
        $draft = MarketplaceListingDraft::firstWhere('marketplace_listing_id', $listing->id);
        $oldBase = $draft?->base ?? [];
        $old = $draft?->values ?? [];
        // a field edited again (another value than its draft's) is based on the store as it is now:
        // the person saw it — that clears its conflict
        $edited = array_filter($input, fn ($v, $k) => ! array_key_exists($k, $old) || $this->differs($k, $old[$k], $v === null ? null : (string) $v), ARRAY_FILTER_USE_BOTH);
        $input = array_replace($old, $input);

        $values = [];
        $base = [];
        foreach ($input as $key => $value) {
            if (! $this->editable($key, $store)) {
                continue;
            }
            $value = $value === null ? null : trim((string) $value);
            $value = $value === '' ? null : $value;
            if ($key === 'images') {
                $value = self::encodeImages(self::decodeImages($value));
            }
            if (! $this->differs($key, $value, $store[$key] ?? null)) {
                continue;
            }
            $values[$key] = $value;
            $base[$key] = array_key_exists($key, $oldBase) && ! array_key_exists($key, $edited) ? $oldBase[$key] : ($store[$key] ?? null);
        }

        if ($values === []) {
            $draft?->delete();

            return null;
        }

        return MarketplaceListingDraft::updateOrCreate(
            ['marketplace_listing_id' => $listing->id],
            ['values' => $values, 'base' => $base, 'updated_by' => $userId],
        );
    }

    public function differs(string $key, ?string $a, ?string $b): bool
    {
        if ($key === 'images') {
            return self::decodeImages($a) !== self::decodeImages($b);
        }
        if ($a === null || $b === null) {
            return $a !== $b;
        }
        if (in_array($key, self::HTML, true)) {
            return self::htmlCanonical($a) !== self::htmlCanonical($b);
        }
        $numeric = in_array($key, ['price', 'special_price', 'weight', 'length', 'width', 'height', 'days_to_ship'], true);
        if ($numeric && is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) >= 0.0005;
        }

        return trim($a) !== trim($b);
    }

    /**
     * HTML as it reads, so the editor's own reformatting (TinyMCE wraps plain text in <p>, writes an
     * empty line as <p>&nbsp;</p> where the store has <p><br></p>, breaks lines between blocks) isn't
     * an edit: paragraphs and <br> as line breaks, whitespace collapsed, entities decoded, tags
     * lower-case with only a link's href and a style kept, <b>/<i> as <strong>/<em>. Kept in step
     * with htmlCanonical() in resources/js/pages/catalog/online-products/types.ts.
     */
    public static function htmlCanonical(string $html): string
    {
        $s = preg_replace('/\s+/u', ' ', $html) ?? $html;
        $s = preg_replace('#<br\s*/?>|</?(?:p|div)\b[^>]*>#i', "\n", $s) ?? $s;
        $s = preg_replace_callback('#<(/?)([a-z][a-z0-9]*)\b([^>]*)>#i', function (array $m) {
            $tag = strtolower($m[2]);
            $tag = ['b' => 'strong', 'i' => 'em'][$tag] ?? $tag;
            $kept = '';
            foreach (['href', 'style'] as $name) {
                if ($m[1] === '' && preg_match('/\b'.$name.'\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', $m[3], $h)) {
                    $value = trim($h[1], '"\'');
                    $kept .= ' '.$name.'='.($name === 'style' ? rtrim(strtolower(preg_replace('/\s+/', '', $value) ?? $value), ';') : $value);
                }
            }

            return "<{$m[1]}{$tag}{$kept}>";
        }, $s) ?? $s;
        $s = str_replace("\u{00A0}", ' ', html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $s = preg_replace('/[ \t]+/u', ' ', $s) ?? $s;
        $s = preg_replace('/\s*\n\s*/u', "\n", $s) ?? $s;

        return trim($s);
    }

    /** an image list as the draft keeps it: a JSON list of URLs; none: null */
    public static function encodeImages(array $urls): ?string
    {
        $urls = array_values(array_filter(array_map(fn ($u) => is_string($u) ? trim($u) : '', $urls), fn ($u) => $u !== ''));

        return $urls === [] ? null : json_encode($urls, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return list<string> */
    public static function decodeImages(?string $value): array
    {
        $list = $value === null ? [] : json_decode($value, true);

        return is_array($list) ? array_values(array_filter($list, fn ($u) => is_string($u) && $u !== '')) : [];
    }
}
