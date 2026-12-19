<?php

namespace App\Services\TikTok;

use App\Models\Product;
use App\Services\Marketplace\BulkEdit\ProductListSheet;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * "Export สินค้า" for TikTok Shop, to look at only: a shop's products as they are on TikTok now
 * (`products/search`, read-only) in a plain xlsx — one row per SKU. With $details every product is
 * also read on its own (`products/{id}`: category, brand, parcel, images, description, properties,
 * about a second each), adding those columns and a sheet of every product's properties. Not
 * Seller Center's batch-edit format: it can't be uploaded back (TikTokBulkEditFiller fills those).
 */
class TikTokProductListExporter
{
    /** Seller Center's product list tabs, as `products/search` statuses ('all' leaves deleted products out). */
    public const FILTERS = ['all', 'ACTIVATE', 'SELLER_DEACTIVATED', 'PLATFORM_DEACTIVATED', 'PENDING', 'FAILED', 'DRAFT', 'DELETED'];

    private const PAGE_SIZE = 100;

    /**
     * @param  list<string>  $sellerSkus  only these SKUs (empty: every product)
     * @param  callable(int $done, int $total): void|null  $progress  after every page / product; may throw to stop
     * @return array{items: int, skus: int}
     */
    public function write(TikTokClient $client, string $filter, array $sellerSkus, bool $details, string $path, ?callable $progress = null): array
    {
        $book = new Spreadsheet;
        $products = new ProductListSheet($book->getActiveSheet()->setTitle(__('Products')));
        $attributes = $details ? new ProductListSheet($book->createSheet()->setTitle(__('Attributes'))) : null;

        $headers = [__('Product ID'), __('Product status'), __('Product name'), __('SKU ID'), __('Seller SKU'), __('SKU status'), __('Price'), __('Stock'), __('In PIM')];
        $wide = ['C' => 50];
        if ($details) {
            array_push($headers, __('Category ID'), __('Category'), __('Brand'), __('Variation'), __('Weight (kg)'), __('Length (cm)'), __('Width (cm)'), __('Height (cm)'), __('Main image'), __('Other images'));
            $wide += ['K' => 40, 'R' => 40, 'S' => 40];
        }
        array_push($headers, __('Created'), __('Updated'));
        if ($details) {
            $headers[] = __('Description');
            $wide[ProductListSheet::letter(count($headers) - 1)] = 60;
        }
        $products->header($headers);
        $attributes?->header([__('Product ID'), __('Seller SKU'), __('Product name'), __('Category'), __('Attribute'), __('Value')]);

        $body = array_filter([
            'status' => $filter === 'all' ? null : $filter,
            'seller_skus' => $sellerSkus === [] ? null : array_values($sellerSkus),
        ]);
        $items = 0;
        $skuRows = 0;
        $token = null;
        do {
            $response = $client->searchProducts($body, self::PAGE_SIZE, $token);
            $page = $response['data']['products'] ?? [];
            $total = (int) ($response['data']['total_count'] ?? 0);
            $token = ($response['data']['next_page_token'] ?? '') ?: null;

            $skus = collect($page)->flatMap(fn ($p) => array_column($p['skus'] ?? [], 'seller_sku'))->filter()->map(fn ($s) => (string) $s)->unique()->values()->all();
            $inPim = $skus === [] ? [] : array_flip(Product::whereIn('sku', $skus)->pluck('sku')->all());

            foreach ($page as $summary) {
                if ($filter === 'all' && ($summary['status'] ?? null) === 'DELETED') {
                    continue;
                }
                $items++;
                $detail = $details ? $this->detail($client, (string) ($summary['id'] ?? '')) : [];
                $product = $detail + $summary;
                $category = $this->categoryPath($product['category_chains'] ?? []);
                $images = collect($product['main_images'] ?? [])->map(fn ($i) => $i['urls'][0] ?? null)->filter()->values()->all();
                $skuDetails = collect($detail['skus'] ?? [])->keyBy('id');

                foreach (($summary['skus'] ?? []) ?: [[]] as $sku) {
                    $sellerSku = (string) ($sku['seller_sku'] ?? '');
                    $full = (array) $skuDetails->get($sku['id'] ?? '', []) + $sku;
                    $row = [
                        (string) ($summary['id'] ?? ''),
                        (string) ($product['status'] ?? $product['product_status'] ?? ''),
                        (string) ($product['title'] ?? ''),
                        (string) ($sku['id'] ?? ''),
                        $sellerSku,
                        (string) ($full['status_info']['status'] ?? ''),
                        ProductListSheet::number($full['price']['sale_price'] ?? $full['price']['tax_exclusive_price'] ?? null),
                        ProductListSheet::number(collect($full['inventory'] ?? [])->sum(fn ($i) => (int) ($i['quantity'] ?? 0))),
                        $sellerSku === '' ? '' : (isset($inPim[$sellerSku]) ? __('Yes') : __('No')),
                    ];
                    if ($details) {
                        $weight = $full['sku_weight'] ?? $product['package_weight'] ?? [];
                        $size = $full['sku_dimensions'] ?? $product['package_dimensions'] ?? [];
                        array_push($row,
                            (string) (collect($product['category_chains'] ?? [])->firstWhere('is_leaf', true)['id'] ?? ''),
                            $category,
                            (string) ($product['brand']['name'] ?? ''),
                            collect($full['sales_attributes'] ?? [])->map(fn ($a) => ($a['name'] ?? '').': '.($a['value_name'] ?? ''))->implode(', '),
                            ProductListSheet::number($this->kilograms($weight)),
                            ProductListSheet::number($this->centimetres($size, 'length')),
                            ProductListSheet::number($this->centimetres($size, 'width')),
                            ProductListSheet::number($this->centimetres($size, 'height')),
                            $images[0] ?? '',
                            implode("\n", array_slice($images, 1)),
                        );
                    }
                    array_push($row, $this->time($product['create_time'] ?? null), $this->time($product['update_time'] ?? null));
                    if ($details) {
                        $row[] = ProductListSheet::text($product['description'] ?? '', html: true);
                    }
                    $products->add($row);
                    $skuRows++;
                }

                foreach ($product['product_attributes'] ?? [] as $attribute) {
                    $values = collect($attribute['values'] ?? [])->pluck('name')->filter()->implode(', ');
                    if ($values !== '') {
                        $attributes?->add([
                            (string) ($summary['id'] ?? ''), (string) ($summary['skus'][0]['seller_sku'] ?? ''), (string) ($product['title'] ?? ''),
                            $category, (string) ($attribute['name'] ?? $attribute['id'] ?? ''), ProductListSheet::text($values),
                        ]);
                    }
                }
                if ($details && $progress) {
                    $progress($items, $total);
                }
            }
            if (! $details && $progress) {
                $progress($items, $total);
            }
        } while ($token !== null && $page !== []);

        $products->finish($wide);
        $attributes?->finish(['C' => 50, 'D' => 40, 'E' => 28, 'F' => 50]);
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return ['items' => $items, 'skus' => $skuRows];
    }

    /** One product on its own; a product TikTok won't show is listed from the search alone. */
    private function detail(TikTokClient $client, string $productId): array
    {
        if ($productId === '') {
            return [];
        }
        try {
            return (array) ($client->getProduct($productId)['data'] ?? []);
        } catch (\RuntimeException) {
            return [];
        }
    }

    private function categoryPath(array $chains): string
    {
        return collect($chains)->pluck('local_name')->filter()->implode(' > ');
    }

    private function kilograms(array $weight): ?float
    {
        $value = $weight['value'] ?? null;
        if (! is_numeric($value)) {
            return null;
        }

        return match (strtoupper((string) ($weight['unit'] ?? 'KILOGRAM'))) {
            'GRAM' => (float) $value / 1000,
            'POUND' => round((float) $value * 0.45359237, 3),
            default => (float) $value,
        };
    }

    private function centimetres(array $size, string $side): ?float
    {
        $value = $size[$side] ?? null;
        if (! is_numeric($value)) {
            return null;
        }

        return strtoupper((string) ($size['unit'] ?? 'CENTIMETER')) === 'INCH' ? round((float) $value * 2.54, 2) : (float) $value;
    }

    /** TikTok sends seconds since the epoch. */
    private function time(mixed $seconds): string
    {
        return is_numeric($seconds) && (int) $seconds > 0
            ? Carbon::createFromTimestamp((int) $seconds)->setTimezone('Asia/Bangkok')->format('Y-m-d H:i')
            : '';
    }
}
