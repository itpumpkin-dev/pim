<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\LazadaProduct;
use App\Models\SalesPlatformShop;
use App\Services\Lazada\LazadaProductSyncService;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Master Product List" — การ์ดที่ 4 ของ platform-hub.tsx (Lazada เท่านั้น
 * ตอนนี้) — โชว์ทุก listing ที่จริงๆ อยู่บน Lazada (cache ไว้ในตาราง
 * lazada_products โดย LazadaProductSyncService::syncMasterProductList())
 * ไม่ผูกกับ PIM Product เลย ต่างจากหน้า lazada-products.tsx (Product Mapping)
 * ที่เริ่มจากฝั่ง PIM Product แล้วไปหาว่า mapping ไป Lazada ไว้ยังไง — หน้านี้
 * เริ่มจากฝั่ง Lazada แล้วโชว์ว่าจริงๆ มีอะไรอยู่บนนั้นบ้าง
 *
 * mirror ของ SalesPlatformController::syncLiveStatus()/syncShopLiveStatus()
 * สำหรับ action ที่เขียนข้อมูล — ต่างกันที่ sync() ด้านล่าง sync ครบทุกร้าน
 * ในคำขอเดียว (ไม่มี route ต่อร้านแยกใน v1 นี้ — จำนวน listing ต่อร้านที่ยืนยัน
 * แล้ว ~265 ตัวยังอยู่ในระดับที่ time limit เดียวรับได้สบายๆ เหมือนที่
 * syncLiveStatus() ทำอยู่แล้วทุกวันนี้)
 */
class LazadaMasterProductsController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));
        $shopId = $request->input('shop_id');
        $perPage = (int) $request->input('per_page', 25);
        if (!in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 25;
        }

        // เฉพาะร้านที่ role ของผู้ใช้คนนี้เข้าถึงได้ — mirror ของ
        // LazadaAttributeMappingController::lazadaProducts() เป๊ะ (ดู
        // User::canAccessShop()) เมื่อก่อนหน้านี้หน้านี้ไม่มี guard นี้เลย ทำให้
        // user ที่ role ถูกจำกัดไว้แค่บางร้าน (ผ่าน role_sales_platform_restrictions)
        // ยังเห็น/ค้นหาข้อมูลของทุกร้านได้หมด (แม้แต่ระบุ shop_id ของร้านที่ตัวเอง
        // ไม่มีสิทธิ์ตรงๆ ทาง URL ก็ยังได้)
        $shops = SalesPlatformShop::linkedToLazada()
            ->orderBy('name')
            ->get(['id', 'name', 'sales_platform_id'])
            ->filter(fn (SalesPlatformShop $shop) => $request->user()?->canAccessShop($shop))
            ->values();
        $allowedShopIds = $shops->pluck('id');

        $query = LazadaProduct::query()->with('shop:id,name')
            ->whereIn('sales_platform_shop_id', $allowedShopIds);

        if ($shopId) {
            $query->where('sales_platform_shop_id', $shopId);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('seller_sku', 'ilike', "%{$search}%")
                    ->orWhere('name', 'ilike', "%{$search}%");
            });
        }

        // the column header filters and sort (TableQuery); the product cell shows the name, else the SKU, over the SKU
        $table = TableQuery::make($request, [
            'product' => TableColumn::text(DB::raw("concat_ws(' ', lazada_products.name, lazada_products.seller_sku)"))
                ->sortBy(DB::raw('coalesce(lazada_products.name, lazada_products.seller_sku)')),
            'shop' => TableColumn::option('lazada_products.sales_platform_shop_id')
                ->sortBy(DB::raw('(select s.name from sales_platform_shops s where s.id = lazada_products.sales_platform_shop_id)')),
            'status' => TableColumn::text('lazada_products.status'),
            'quantity' => TableColumn::text('lazada_products.quantity'),
            'price' => TableColumn::text('lazada_products.price'),
            'item_id' => TableColumn::text('lazada_products.item_id'),
        ]);

        $products = $query->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderByDesc('last_synced_at')))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (LazadaProduct $product) => [
                'id' => $product->id,
                'item_id' => (string) $product->item_id,
                'seller_sku' => $product->seller_sku,
                'shop_sku' => $product->shop_sku,
                'name' => $product->name,
                'status' => $product->status,
                'quantity' => $product->quantity,
                'price' => $product->price,
                'image_url' => $product->image_url,
                'lazada_url' => $product->lazada_url,
                'last_synced_at' => $product->last_synced_at,
                'shop' => $product->shop ? ['id' => $product->shop->id, 'name' => $product->shop->name] : null,
            ]);

        return Inertia::render('catalog/marketplace/lazada-master-products', [
            'products' => $products,
            'shops' => $shops->map(fn (SalesPlatformShop $shop) => ['id' => $shop->id, 'name' => $shop->name])->values(),
            'filters' => [
                'search' => $search,
                'shop_id' => $shopId ? (int) $shopId : null,
                'per_page' => $perPage,
                ...$table->props(),
            ],
            'totalCached' => LazadaProduct::whereIn('sales_platform_shop_id', $allowedShopIds)->count(),
        ]);
    }

    /**
     * Sync ทุกร้าน Lazada ที่ผู้ใช้คนนี้มีสิทธิ์เข้าถึงในคำขอเดียว — mirror ของ
     * SalesPlatformController::syncLiveStatus() เป๊ะ (per-shop try/catch,
     * ร้านหนึ่งพังไม่ทำให้ร้านอื่นหยุด, usleep ระหว่างร้านกัน rate limit) บวก
     * กรองด้วย canAccessShop() เหมือน index() ด้านบน — ไม่งั้น user ที่ role
     * ถูกจำกัดไว้แค่บางร้านจะ trigger sync ของร้านอื่นที่ตัวเองไม่มีสิทธิ์ได้ด้วย
     */
    public function sync(Request $request): RedirectResponse
    {
        set_time_limit(300);

        $shops = SalesPlatformShop::linkedToLazada()
            ->get(['id', 'name', 'lazada_seller_account_id', 'marketplace_token_id', 'sales_platform_id'])
            ->filter(fn (SalesPlatformShop $shop) => $request->user()?->canAccessShop($shop))
            ->values();

        $totalSynced = 0;
        $failed = 0;
        foreach ($shops as $shop) {
            try {
                $result = LazadaProductSyncService::forShop($shop)->syncMasterProductList($shop);
                $totalSynced += $result['synced'];
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Lazada master-product-list sync failed for shop', [
                    'shop_id' => $shop->id,
                    'shop_name' => $shop->name,
                    'error' => $e->getMessage(),
                ]);
            }

            usleep(300_000);
        }

        $message = 'Synced '.($shops->count() - $failed)." of {$shops->count()} shop(s), {$totalSynced} product listing(s) cached.";
        if ($failed > 0) {
            $message .= " {$failed} shop(s) failed — check storage/logs/laravel.log.";
        }

        return back()->with('success', $message);
    }
}
