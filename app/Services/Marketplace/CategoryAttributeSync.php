<?php

namespace App\Services\Marketplace;

use App\Http\Controllers\Catalog\LazadaAttributeMappingController;
use App\Http\Controllers\Catalog\ShopeeAttributeMappingController;
use App\Http\Controllers\Catalog\TikTokAttributeMappingController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ดึงแอตทริบิวต์ของหมวดหมู่หนึ่งของแพลตฟอร์ม (a read from the platform: its attributes, their
 * choices and which are mandatory in that category) — through the platform's own
 * sync{Platform}AttributesForCategory(), the action of the per-platform category mapping pages.
 * Used after ผูกหมวดหมู่สินค้า saves a category and by ผูกแอตทริบิวต์สินค้า's category filter.
 *
 * Never throws: a failure (no seller account, the platform down, …) comes back as a message.
 */
class CategoryAttributeSync
{
    /** platform → [its controller and action, the request's category key, the per-category table and its attribute column] */
    public const PLATFORMS = [
        'lazada' => [LazadaAttributeMappingController::class, 'syncLazadaAttributesForCategory', 'lazada_category_id', 'lazada_category_attributes'],
        'shopee' => [ShopeeAttributeMappingController::class, 'syncShopeeAttributesForCategory', 'shopee_category_id', 'shopee_category_attributes'],
        'tiktok' => [TikTokAttributeMappingController::class, 'syncTikTokAttributesForCategory', 'tiktok_category_id', 'tiktok_category_attributes'],
    ];

    public static function supports(string $platform): bool
    {
        return isset(self::PLATFORMS[$platform]);
    }

    public static function mayRun(?User $user, string $platform): bool
    {
        return self::supports($platform) && (bool) $user?->hasPermission("marketplace_{$platform}", "edit_attribute_mapping_{$platform}");
    }

    /**
     * @return array{ok: bool, count: int, mandatory: int, message: ?string}
     */
    public function sync(string $platform, int $categoryId, ?User $user): array
    {
        if (! self::supports($platform)) {
            return ['ok' => false, 'count' => 0, 'mandatory' => 0, 'message' => 'แพลตฟอร์มนี้ไม่มีแอตทริบิวต์รายหมวดหมู่'];
        }
        if (! self::mayRun($user, $platform)) {
            return ['ok' => false, 'count' => 0, 'mandatory' => 0, 'message' => 'ไม่ได้ดึงแอตทริบิวต์ — ต้องมีสิทธิ์แมพแอตทริบิวต์ของแพลตฟอร์มนี้'];
        }

        [$controller, $action, $key] = self::PLATFORMS[$platform];
        $inner = Request::create('/', 'POST', [$key => $categoryId]);
        $inner->headers->set('Accept', 'application/json');
        $inner->setUserResolver(fn () => $user);

        try {
            $response = app($controller)->{$action}($inner);
        } catch (ValidationException $e) {
            return ['ok' => false, 'count' => 0, 'mandatory' => 0, 'message' => collect($e->errors())->flatten()->first() ?? $e->getMessage()];
        } catch (Throwable $e) {
            Log::warning('category attribute sync failed', ['platform' => $platform, 'category_id' => $categoryId, 'error' => $e->getMessage()]);

            return ['ok' => false, 'count' => 0, 'mandatory' => 0, 'message' => 'ดึงแอตทริบิวต์ไม่สำเร็จ: '.$e->getMessage()];
        }

        $body = (array) $response->getData(true);
        if ($response->getStatusCode() >= 400) {
            return ['ok' => false, 'count' => 0, 'mandatory' => 0, 'message' => (string) ($body['message'] ?? "ดึงแอตทริบิวต์ไม่สำเร็จ ({$response->getStatusCode()})")];
        }

        return ['ok' => true, ...$this->counts($platform, $categoryId), 'message' => null];
    }

    /**
     * the attributes synced for the category so far, and how many are mandatory there
     *
     * @return array{count: int, mandatory: int}
     */
    public function counts(string $platform, int $categoryId): array
    {
        if (! self::supports($platform)) {
            return ['count' => 0, 'mandatory' => 0];
        }
        $row = DB::table(self::PLATFORMS[$platform][3])
            ->where('category_id', $categoryId)
            ->selectRaw('count(*) as total, count(*) filter (where mandatory) as mandatory')
            ->first();

        return ['count' => (int) ($row->total ?? 0), 'mandatory' => (int) ($row->mandatory ?? 0)];
    }
}
