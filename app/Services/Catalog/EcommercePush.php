<?php

namespace App\Services\Catalog;

use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\Marketplace\MarketplaceSyncDispatcher;
use App\Services\Marketplace\MarketplaceSyncGate;
use Illuminate\Support\Facades\DB;

/**
 * The E-Commerce work grid's "ส่งอัปเดต": pushes a listing's PIM product to the listing's shop as
 * an update of the listing that is there — its stock and status left as they are, never a new
 * listing ({Platform}ProductSyncService::contentOnly()) — then fetches the listing's details again
 * (SyncProductToMarketplaceJob). Queued like every push (MarketplaceSyncDispatcher), at most
 * MAX_LISTINGS at a time.
 *
 * What stops a listing (reasons(), in Thai): a bundle or a pack (one product's values don't fit
 * it); TikTok (its product update replaces the stock too); no push permission or shop; the
 * product not enabled, not published on the shop or without the platform's category or brand;
 * the listing managed on its store page (OnlineProductController); the listing not known on the shop (MarketplaceSyncGate — a push would make a new one); what a
 * push needs missing (EcommerceReadiness); a push of it already queued.
 */
class EcommercePush
{
    public const MAX_LISTINGS = 50;

    /** platforms whose push can leave the stock as it is */
    private const PLATFORMS = ['lazada', 'shopee', 'woocommerce'];

    /**
     * Why each listing can't be pushed now; none: it can.
     *
     * @param  iterable<object>  $listings  id, product_id, platform, sales_platform_shop_id, pack_quantity, managed_on_store
     * @param  array<int, array{fields: array<string, array{state: string}>, attributes: array{filled: int, total: int}}>  $readiness  by listing id
     * @return array<int, list<string>> by listing id
     */
    public function reasons(User $user, iterable $listings, array $readiness): array
    {
        $listings = collect($listings);
        if ($listings->isEmpty()) {
            return [];
        }
        $shops = SalesPlatformShop::with('platform')->whereIn('id', $listings->pluck('sales_platform_shop_id')->unique()->values())->get()->keyBy('id');
        $products = Product::whereIn('id', $listings->pluck('product_id')->filter()->unique()->values())->get()->keyBy('id');
        $published = DB::table('product_platform_shops')
            ->whereIn('product_id', $products->keys())
            ->whereIn('sales_platform_shop_id', $shops->keys())
            ->get(['product_id', 'sales_platform_shop_id'])
            ->mapWithKeys(fn ($r) => [$r->product_id.':'.$r->sales_platform_shop_id => true]);
        $pending = ProductMarketplaceSyncJob::whereIn('product_id', $products->keys())
            ->whereIn('sales_platform_shop_id', $shops->keys())
            ->whereIn('status', ['queued', 'processing'])
            ->where('action', 'push')
            ->get(['product_id', 'sales_platform_shop_id'])
            ->mapWithKeys(fn ($j) => [$j->product_id.':'.$j->sales_platform_shop_id => true]);
        // a push goes to the product on the shop, so another listing of it managed on its store page holds it back too
        $managed = MarketplaceListing::whereIn('product_id', $products->keys())
            ->whereIn('sales_platform_shop_id', $shops->keys())
            ->where('managed_on_store', true)
            ->get(['product_id', 'sales_platform_shop_id', 'seller_sku', 'item_id'])
            ->mapWithKeys(fn ($m) => [$m->product_id.':'.$m->sales_platform_shop_id => $m->seller_sku ?: $m->item_id]);
        $gate = new MarketplaceSyncGate;
        $known = [];
        $memo = [];
        $can = function (string $platform) use ($user, &$memo) {
            return $memo['can:'.$platform] ??= $user->hasPermission("marketplace_{$platform}", "push_products_{$platform}");
        };

        $out = [];
        foreach ($listings as $l) {
            $reasons = [];
            $platform = $l->platform;
            $shop = $shops[$l->sales_platform_shop_id] ?? null;
            $product = $l->product_id ? ($products[$l->product_id] ?? null) : null;
            $ready = $readiness[$l->id] ?? null;

            if ($l->managed_on_store ?? false) {
                $reasons[] = 'รายการนี้จัดการบนหน้าร้าน (มาสเตอร์สินค้าออนไลน์) — คืนให้ PIM ก่อนจึงส่งจาก PIM ได้';
            } elseif ($l->product_id && isset($managed[$l->product_id.':'.$l->sales_platform_shop_id])) {
                $reasons[] = 'อีกรายการของสินค้านี้ในร้านนี้ ('.$managed[$l->product_id.':'.$l->sales_platform_shop_id].') จัดการบนหน้าร้าน — คืนให้ PIM ก่อนจึงส่งได้';
            }
            if (! $product) {
                $reasons[] = 'เป็นสินค้าชุด (ผูกหลายสินค้า) — ส่งจากตารางนี้ไม่ได้';
            } elseif ((int) $l->pack_quantity > 1) {
                $reasons[] = 'ขายเป็นแพ็ก — ราคาและน้ำหนักเป็นของทั้งแพ็ก ส่งจากตารางนี้ไม่ได้';
            }
            if (! in_array($platform, self::PLATFORMS, true)) {
                $reasons[] = 'TikTok ยังส่งแบบไม่แตะสต็อกไม่ได้';
            } elseif (! $can($platform)) {
                $reasons[] = 'ไม่มีสิทธิ์ส่งสินค้าขึ้นแพลตฟอร์มนี้';
            }
            if (! $shop || ! $user->canAccessShop($shop)) {
                $reasons[] = 'ไม่มีสิทธิ์เข้าถึงร้านนี้';
            }
            if ($product && $shop && $reasons === []) {
                $key = $product->id.':'.$shop->id;
                if (! $product->enabled) {
                    $reasons[] = 'สินค้ายังไม่เปิด "การเผยแพร่"';
                }
                if (! isset($published[$key])) {
                    $reasons[] = 'สินค้ายังไม่ได้ติ๊กเผยแพร่ร้านนี้ (หน้า Map สินค้า › Push)';
                }
                if (! $gate->categoryMapped($product, $platform, $shop)) {
                    $reasons[] = 'ยังไม่ได้ผูกหมวดหมู่ของแพลตฟอร์ม';
                }
                if (! $gate->brandMapped($product, $platform, $shop)) {
                    $reasons[] = 'ยังไม่ได้ผูกแบรนด์ของแพลตฟอร์ม';
                }
                if (! ($known[$key] ??= $gate->knownOnShop($product, $shop))) {
                    $reasons[] = 'ร้านนี้ยังไม่รู้จักสินค้านี้ — ส่งแล้วจะกลายเป็นสินค้าใหม่';
                }
                if (isset($pending[$key])) {
                    $reasons[] = 'กำลังส่งอยู่ — รอให้เสร็จก่อน';
                }
            }
            if ($ready) {
                $missing = collect($ready['fields'])->filter(fn ($f) => $f['state'] === 'missing')->count();
                if ($missing > 0) {
                    $reasons[] = "ยังขาดฟิลด์ที่แพลตฟอร์มต้องใช้ {$missing} ช่อง";
                }
                if ($ready['attributes']['filled'] < $ready['attributes']['total']) {
                    $reasons[] = 'แอตทริบิวต์บังคับของหมวดยังไม่ครบ';
                }
            }
            $out[(int) $l->id] = $reasons;
        }

        return $out;
    }

    /**
     * Queues the listings that can be pushed.
     *
     * @param  list<int>  $listingIds
     * @param  array<int, array<string, mixed>>  $readiness  by listing id
     * @return array<int, array{job_id: int|null, reasons: list<string>}> by listing id
     */
    public function push(User $user, array $listingIds, array $readiness): array
    {
        $listings = MarketplaceListing::with('shop')->whereIn('id', $listingIds)->get();
        $reasons = $this->reasons($user, $listings, $readiness);
        $dispatcher = new MarketplaceSyncDispatcher;
        $queued = [];

        $out = [];
        foreach ($listings as $l) {
            $why = $reasons[$l->id] ?? [];
            // two listings of one product on one shop are one push
            $key = $l->product_id.':'.$l->sales_platform_shop_id;
            if ($why === [] && isset($queued[$key])) {
                $out[$l->id] = ['job_id' => $queued[$key], 'reasons' => []];

                continue;
            }
            if ($why !== []) {
                $out[$l->id] = ['job_id' => null, 'reasons' => $why];

                continue;
            }
            $job = $dispatcher->queue(Product::find($l->product_id), $l->shop, $l->platform, 'push', $user->id, [
                'content_only' => true,
                'refresh_item_id' => (string) $l->item_id,
                'listing_id' => $l->id,
            ]);
            $queued[$key] = $job->id;
            $out[$l->id] = ['job_id' => $job->id, 'reasons' => []];
        }

        return $out;
    }
}
