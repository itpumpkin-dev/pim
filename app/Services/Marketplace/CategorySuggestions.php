<?php

namespace App\Services\Marketplace;

use App\Http\Controllers\Catalog\LazadaAttributeMappingController;
use App\Http\Controllers\Catalog\ShopeeAttributeMappingController;
use App\Http\Controllers\Catalog\TikTokAttributeMappingController;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductValue;
use App\Services\Catalog\AttributeValueFormatter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * แนะนำหมวดหมู่ของแพลตฟอร์มให้กลุ่มสินค้า PIM: asks the platform's own per-product suggestion
 * (categorySuggestions() of the platform's attribute mapping controller — a read) for a few of the
 * group's products and ranks the categories by how many of them it was suggested for.
 *
 * Never throws: when no product got a suggestion the last product's message comes back.
 */
class CategorySuggestions
{
    public const PLATFORMS = [
        'lazada' => LazadaAttributeMappingController::class,
        'shopee' => ShopeeAttributeMappingController::class,
        'tiktok' => TikTokAttributeMappingController::class,
    ];

    /** products asked at most (one API call each) */
    public const MAX_TRIES = 5;

    /** products whose suggestions are enough */
    public const ENOUGH = 3;

    public static function supports(string $platform): bool
    {
        return isset(self::PLATFORMS[$platform]);
    }

    /**
     * @return array{data: list<array{category_id: int, name: ?string, path: mixed, hits: int}>, asked: int, answered: int, message: ?string}
     */
    public function forGroup(string $platform, Category $group): array
    {
        if (! self::supports($platform)) {
            return ['data' => [], 'asked' => 0, 'answered' => 0, 'message' => 'แพลตฟอร์มนี้ไม่มีการแนะนำหมวดหมู่'];
        }

        // the group's main products (not variants), those with a picture first (Lazada suggests from
        // the name and a picture), newest first
        $imageAttributes = array_values(array_filter([Attribute::idForCode('pimage'), Attribute::idForCode('pgallery')]));
        $products = Product::query()
            ->whereNull('parent_id')
            ->whereHas('categories', fn ($q) => $q->whereKey($group->id))
            ->when($imageAttributes !== [], fn ($q) => $q->orderByDesc(
                ProductValue::query()
                    ->selectRaw('count(*) > 0')
                    ->whereColumn('product_values.product_id', 'products.id')
                    ->whereIn('product_values.attribute_id', $imageAttributes)
                    ->whereNotNull('product_values.value')
                    ->whereNotIn('product_values.value', ['', '[]'])
            ))
            ->orderByDesc('id')
            ->limit(self::MAX_TRIES)
            ->get();
        if ($products->isEmpty()) {
            return ['data' => [], 'asked' => 0, 'answered' => 0, 'message' => 'กลุ่มสินค้านี้ยังไม่มีสินค้า — ต้องมีสินค้าอย่างน้อย 1 ตัวถึงจะแนะนำหมวดหมู่ได้'];
        }

        $controller = app(self::PLATFORMS[$platform]);
        // a product with no picture goes with the group's (Lazada only needs one)
        $groupImage = AttributeValueFormatter::resolveStorageUrl($group->thumbnail);
        $found = [];
        $asked = 0;
        $answered = 0;
        $message = null;
        foreach ($products as $product) {
            if ($answered >= self::ENOUGH) {
                break;
            }
            $asked++;
            try {
                $response = $platform === 'lazada'
                    ? $controller->categorySuggestions($product, $groupImage)
                    : $controller->categorySuggestions($product);
            } catch (Throwable $e) {
                Log::warning('category suggestion failed', ['platform' => $platform, 'product_id' => $product->id, 'error' => $e->getMessage()]);
                $message = $e->getMessage();

                continue;
            }
            $body = (array) $response->getData(true);
            if ($response->getStatusCode() >= 400) {
                $message = (string) ($body['message'] ?? "แนะนำหมวดหมู่ไม่สำเร็จ ({$response->getStatusCode()})");

                continue;
            }
            $answered++;
            foreach (array_values($body['data'] ?? []) as $rank => $s) {
                $id = (int) $s['category_id'];
                $found[$id] ??= ['category_id' => $id, 'name' => $s['name'] ?? null, 'path' => $s['path'] ?? null, 'hits' => 0, 'rank' => $rank];
                $found[$id]['hits']++;
                $found[$id]['rank'] = min($found[$id]['rank'], $rank);
            }
        }

        $data = collect($found)
            ->sortBy([['hits', 'desc'], ['rank', 'asc']])
            ->map(fn (array $s) => collect($s)->except('rank')->all())
            ->values()
            ->all();

        return [
            'data' => $data,
            'asked' => $asked,
            'answered' => $answered,
            'message' => $data === [] ? ($message ?? 'แพลตฟอร์มไม่มีหมวดหมู่แนะนำสำหรับสินค้าในกลุ่มนี้') : null,
        ];
    }
}
