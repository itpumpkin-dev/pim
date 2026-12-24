<?php

use App\Http\Controllers\Catalog\AttributeApiSourceController;
use App\Http\Controllers\Catalog\AttributeController;
use App\Http\Controllers\Catalog\AttributeFamilyController;
use App\Http\Controllers\Catalog\AttributeGroupController;
use App\Http\Controllers\Catalog\AttributeOptionController;
use App\Http\Controllers\Catalog\BaseUnitController;
use App\Http\Controllers\Catalog\BomController;
use App\Http\Controllers\Catalog\BrandController;
use App\Http\Controllers\Catalog\BusinessTypeController;
use App\Http\Controllers\Catalog\CategoryController;
use App\Http\Controllers\Catalog\CategoryFieldController;
use App\Http\Controllers\Catalog\ChannelController;
use App\Http\Controllers\Catalog\CommissionGroupController;
use App\Http\Controllers\Catalog\CurrencyController;
use App\Http\Controllers\Catalog\FamilyBindingController;
use App\Http\Controllers\Catalog\LazadaAttributeMappingController;
use App\Http\Controllers\Catalog\LazadaConnectionController;
use App\Http\Controllers\Catalog\LazadaMasterProductsController;
use App\Http\Controllers\Catalog\ListingImportController;
use App\Http\Controllers\Catalog\MarketplaceAttributeBindingController;
use App\Http\Controllers\Catalog\MarketplaceAttributeMappingController;
use App\Http\Controllers\Catalog\MarketplaceCategoryBindingController;
use App\Http\Controllers\Catalog\MarketplaceExportController;
use App\Http\Controllers\Catalog\MarketplaceListingAttributeController;
use App\Http\Controllers\Catalog\MarketplaceListingMappingController;
use App\Http\Controllers\Catalog\MarketplaceListingSearchController;
use App\Http\Controllers\Catalog\MarketplaceListingSyncController;
use App\Http\Controllers\Catalog\MarketplaceProductMappingController;
use App\Http\Controllers\Catalog\MarketplaceProductMasterController;
use App\Http\Controllers\Catalog\MarketplacePushHistoryController;
use App\Http\Controllers\Catalog\MarketplaceSettingsController;
use App\Http\Controllers\Catalog\MasterExportController;
use App\Http\Controllers\Catalog\OnlineProductController;
use App\Http\Controllers\Catalog\OnlineProductCreateController;
use App\Http\Controllers\Catalog\PlatformPushController;
use App\Http\Controllers\Catalog\PointController;
use App\Http\Controllers\Catalog\ProductCategoryTraceController;
use App\Http\Controllers\Catalog\ProductController;
use App\Http\Controllers\Catalog\ProductGradeController;
use App\Http\Controllers\Catalog\ProductGroupController;
use App\Http\Controllers\Catalog\ProductGroupFamilyController;
use App\Http\Controllers\Catalog\ProductMatchingActionsController;
use App\Http\Controllers\Catalog\ProductMatchingController;
use App\Http\Controllers\Catalog\ProductMatchingDetailController;
use App\Http\Controllers\Catalog\ProductTypeController;
use App\Http\Controllers\Catalog\RawMaterialController;
use App\Http\Controllers\Catalog\SalesPlatformController;
use App\Http\Controllers\Catalog\ShopeeAttributeMappingController;
use App\Http\Controllers\Catalog\ShopeeConnectionController;
use App\Http\Controllers\Catalog\SubcategoryController;
use App\Http\Controllers\Catalog\TikTokAttributeMappingController;
use App\Http\Controllers\Catalog\TikTokConnectionController;
use App\Http\Controllers\Catalog\VendorBusinessTypeController;
use App\Http\Controllers\Catalog\VendorController;
use App\Http\Controllers\Catalog\VendorPaymentTypeController;
use App\Http\Controllers\Catalog\WooCommerceAttributeMappingController;
use App\Http\Controllers\Catalog\WooCommerceConnectionController;
use App\Http\Controllers\Catalog\WorkGridController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware(['auth'])->prefix('catalog')->name('catalog.')->group(function () {
    // หน้ารวม static ที่ลิงก์ไปหน้ารายการคำแปลที่ขาดหาย และหน้า
    // marketplace-sync ของ Categories/Brands — route พวกนั้นมีการเช็คสิทธิ์
    // ของตัวเองอยู่แล้ว ฝั่ง frontend จะซ่อน tile ที่ user คนนั้นเข้าไม่ได้เอง
    // ตัวหน้ารวมใช้สิทธิ์ของมันเอง (management.view_management) แยกจาก
    // products.list_products — ดู migration split_marketplace_and_management_permissions
    Route::get('management', fn () => Inertia::render('catalog/management/index'))->name('management')->middleware('permission:management,view_management');
    Route::get('products', [ProductController::class, 'index'])->name('products.index')->middleware('permission:products,list_products,work_grids,view_products');
    // a select attribute column's header filter options (products list)
    Route::get('products/filter-options/{attribute}', [ProductController::class, 'filterOptions'])->name('products.filterOptions')->middleware('permission:products,list_products,work_grids,view_products');
    Route::get('products/summary', [ProductController::class, 'summary'])->name('products.summary')->middleware('permission:products,list_products,work_grids,view_products');
    Route::get('products/search', [ProductController::class, 'search'])->name('products.search')->middleware('permission:products,list_products,work_grids,view_products');
    Route::get('products/check-sku', [ProductController::class, 'checkSku'])->name('products.checkSku')->middleware('permission:products,create_products,work_grids,create_products');
    Route::get('products/category-path', [ProductController::class, 'categoryPathBySku'])->name('products.categoryPath')->middleware('permission:products,list_products,work_grids,view_products');
    // Cascading lookup for the "Master Categories" panel's หมวดหมู่ย่อย/กลุ่มสินค้า
    // fields (edit.tsx) — fetches just the children of a given parent code
    // on demand instead of shipping all ~1,100 options up front on every
    // Edit Product load. See ProductController::masterCategoryOptions().
    Route::get('products/master-category-options', [ProductController::class, 'masterCategoryOptions'])->name('products.masterCategoryOptions')->middleware('permission:products,edit_products,work_grids,edit_products');
    Route::get('products/resolve-category-by-code', [ProductController::class, 'resolveCategoryByCode'])->name('products.resolveCategoryByCode')->middleware('permission:products,edit_products,work_grids,edit_products');
    Route::get('products/quick-export', [ProductController::class, 'quickExport'])->name('products.quickExport')->middleware('permission:products,list_products');
    Route::post('products/export-data', [ProductController::class, 'exportData'])->name('products.exportData')->middleware('permission:products,list_products');
    Route::get('products/export-data/{jobTracker}/download', [ProductController::class, 'downloadExportData'])->name('products.exportData.download')->middleware('permission:products,list_products');
    Route::get('products/export-category-tree', [ProductController::class, 'exportCategoryTree'])->name('products.exportCategoryTree')->middleware('permission:products,list_products');
    // master pages' download (per-type permission checked in the controller)
    Route::get('master-export/{type}', MasterExportController::class)->name('masterExport');

    // ตั้งค่ามาร์เก็ตเพลส (card page) — channels.list_channels OR
    // marketplace_connections.list_marketplace_connections, checked in the controller
    Route::get('marketplace-settings', [MarketplaceSettingsController::class, 'index'])->name('marketplaceSettings.index');
    Route::get('marketplace-settings/token-health', [MarketplaceSettingsController::class, 'tokenHealth'])->name('marketplaceSettings.tokenHealth')->middleware('permission:marketplace_connections,list_marketplace_connections');

    // Shopee Access Token — this app's own shop connections (ShopeeConnectionController)
    Route::get('marketplace-connections/shopee', [ShopeeConnectionController::class, 'index'])->name('marketplaceConnections.shopee.index')->middleware('permission:marketplace_connections,list_marketplace_connections');
    Route::put('marketplace-connections/shopee/apps/{environment}', [ShopeeConnectionController::class, 'saveApp'])->name('marketplaceConnections.shopee.saveApp')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/shopee/connect/{environment}', [ShopeeConnectionController::class, 'connect'])->name('marketplaceConnections.shopee.connect')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/shopee/callback', [ShopeeConnectionController::class, 'callback'])->name('marketplaceConnections.shopee.callback')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::post('marketplace-connections/shopee/tokens/{token}/refresh', [ShopeeConnectionController::class, 'refresh'])->name('marketplaceConnections.shopee.refresh')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::delete('marketplace-connections/shopee/tokens/{token}', [ShopeeConnectionController::class, 'destroy'])->name('marketplaceConnections.shopee.destroy')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    // Lazada Access Token — same idea, one Seller In-house App (LazadaConnectionController)
    Route::get('marketplace-connections/lazada', [LazadaConnectionController::class, 'index'])->name('marketplaceConnections.lazada.index')->middleware('permission:marketplace_connections,list_marketplace_connections');
    Route::put('marketplace-connections/lazada/app', [LazadaConnectionController::class, 'saveApp'])->name('marketplaceConnections.lazada.saveApp')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/lazada/connect', [LazadaConnectionController::class, 'connect'])->name('marketplaceConnections.lazada.connect')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/lazada/callback', [LazadaConnectionController::class, 'callback'])->name('marketplaceConnections.lazada.callback')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::post('marketplace-connections/lazada/tokens/{token}/refresh', [LazadaConnectionController::class, 'refresh'])->name('marketplaceConnections.lazada.refresh')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::delete('marketplace-connections/lazada/tokens/{token}', [LazadaConnectionController::class, 'destroy'])->name('marketplaceConnections.lazada.destroy')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    // TikTok Access Token — TikTok Shop Partner app (TikTokConnectionController)
    Route::get('marketplace-connections/tiktok', [TikTokConnectionController::class, 'index'])->name('marketplaceConnections.tiktok.index')->middleware('permission:marketplace_connections,list_marketplace_connections');
    Route::put('marketplace-connections/tiktok/app', [TikTokConnectionController::class, 'saveApp'])->name('marketplaceConnections.tiktok.saveApp')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/tiktok/connect', [TikTokConnectionController::class, 'connect'])->name('marketplaceConnections.tiktok.connect')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/tiktok/callback', [TikTokConnectionController::class, 'callback'])->name('marketplaceConnections.tiktok.callback')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::post('marketplace-connections/tiktok/tokens/{token}/refresh', [TikTokConnectionController::class, 'refresh'])->name('marketplaceConnections.tiktok.refresh')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::delete('marketplace-connections/tiktok/tokens/{token}', [TikTokConnectionController::class, 'destroy'])->name('marketplaceConnections.tiktok.destroy')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    // WooCommerce Connection — REST API key + WP media login (WooCommerceConnectionController);
    // WooCommerce's key-generation POST lands on api.woocommerce.authCallback (routes/api.php)
    Route::get('marketplace-connections/woocommerce', [WooCommerceConnectionController::class, 'index'])->name('marketplaceConnections.woocommerce.index')->middleware('permission:marketplace_connections,list_marketplace_connections');
    Route::post('marketplace-connections/woocommerce/sites', [WooCommerceConnectionController::class, 'store'])->name('marketplaceConnections.woocommerce.sites.store')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::put('marketplace-connections/woocommerce/sites/{site}', [WooCommerceConnectionController::class, 'update'])->name('marketplaceConnections.woocommerce.sites.update')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::delete('marketplace-connections/woocommerce/sites/{site}', [WooCommerceConnectionController::class, 'destroy'])->name('marketplaceConnections.woocommerce.sites.destroy')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::post('marketplace-connections/woocommerce/sites/{site}/primary', [WooCommerceConnectionController::class, 'makePrimary'])->name('marketplaceConnections.woocommerce.sites.primary')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/woocommerce/sites/{site}/connect', [WooCommerceConnectionController::class, 'connect'])->name('marketplaceConnections.woocommerce.connect')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::post('marketplace-connections/woocommerce/sites/{site}/test', [WooCommerceConnectionController::class, 'test'])->name('marketplaceConnections.woocommerce.test')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::put('marketplace-connections/woocommerce/shops/{shop}/site', [WooCommerceConnectionController::class, 'linkShop'])->name('marketplaceConnections.woocommerce.linkShop')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('marketplace-connections/woocommerce/returned', [WooCommerceConnectionController::class, 'returned'])->name('marketplaceConnections.woocommerce.returned')->middleware('permission:marketplace_connections,manage_marketplace_connections');
    Route::get('products/quick-export/{jobTracker}/download', [ProductController::class, 'downloadQuickExport'])->name('products.quickExport.download')->middleware('permission:products,list_products');
    Route::post('products/push-bulk', [ProductController::class, 'pushBulk'])->name('products.pushBulk')->middleware('permission:products,edit_products');
    Route::post('products/deactivate-bulk', [ProductController::class, 'deactivateBulk'])->name('products.deactivateBulk')->middleware('permission:products,edit_products');
    Route::get('product-translations', [ProductController::class, 'missingTranslations'])->name('products.missingTranslations')->middleware('permission:product_translations,list_product_translations');
    Route::post('product-translations/queue-bulk', [ProductController::class, 'queueMissingTranslationsBulk'])->name('products.queueMissingTranslationsBulk')->middleware('permission:product_translations,edit_product_translations');
    Route::post('products/{product}/queue-missing-translations', [ProductController::class, 'queueMissingTranslations'])->name('products.queueMissingTranslations')->middleware('permission:product_translations,edit_product_translations');
    Route::get('products/create', [ProductController::class, 'create'])->name('products.create')->middleware('permission:products,create_products,work_grids,create_products');
    Route::post('products', [ProductController::class, 'store'])->name('products.store')->middleware('permission:products,create_products,work_grids,create_products');
    Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit')->middleware('permission:products,edit_products,work_grids,edit_products');
    // ทางเข้าด้วยรหัสสินค้า (/catalog/products/sku/{sku}) — redirect ไปหน้าที่ใช้ id (URL หลักยังเป็น id
    // เพราะ SKU แก้ไขได้) where('.*') ให้ SKU ที่มี "/" ใช้ได้ด้วย ต้องอยู่ก่อน products/{product}
    // ผลกระทบของการเปลี่ยนหมวดหมู่ต่อแอตทริบิวต์ ก่อนบันทึก (อ่านอย่างเดียว) — ดู masterCategoryImpact()
    Route::get('products/{product}/master-category-impact', [ProductController::class, 'masterCategoryImpact'])->name('products.masterCategoryImpact')->middleware('permission:products,edit_products,work_grids,edit_products');
    Route::get('products/sku/{sku}', [ProductController::class, 'showBySku'])->where('sku', '.*')->name('products.showBySku')->middleware('permission:products,list_products,work_grids,view_products');
    Route::get('products/{product}', [ProductController::class, 'show'])->name('products.show')->middleware('permission:products,list_products,work_grids,view_products');
    Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update')->middleware('permission:products,edit_products,work_grids,edit_products');
    // Per-panel saves on the edit screen — each persists just its own slice so
    // the user doesn't have to submit the whole product form to save one card.
    // The old Categories/Brand panels here were removed in favor of the
    // Master pages + the pcatname/psubcatname/productgroupname "Master
    // Categories" panel below, which gained its own save route back (see its
    // docblock in products/edit.tsx).
    // Sales Channels panel (edit.tsx) — ทั้งการ toggle assignment (updateChannels)
    // และปุ่ม push/deactivate/delete-listing/สถานะทุกแพลตฟอร์มด้านล่างนี้ ล้วน
    // เป็นการกระทำที่มาจากแผงเดียวกันนี้ทั้งหมด — แยกออกมาเป็นสิทธิ์ของตัวเอง
    // (sales_channels) แทนที่จะพ่วงไปกับ products,edit_products แบบเดิม เพื่อให้
    // จำกัดสิทธิ์แก้ไข/ดู Sales Channels แยกจากสิทธิ์แก้ไขสินค้าทั่วไปได้ (ดู
    // ProductController::buildProductFormProps()'s canViewSalesChannels/
    // canEditSalesChannels) — endpoint แบบอ่านอย่างเดียว (เช็คสถานะ) ใช้
    // view_sales_channels พอ ส่วนที่ push/deactivate/toggle จริงต้อง
    // edit_sales_channels
    Route::put('products/{product}/channels', [ProductController::class, 'updateChannels'])->name('products.updateChannels')->middleware('permission:sales_channels,edit_sales_channels');
    // Toggle ร้านเดียว — ปลอดภัยให้เรียกจากหน้าที่รู้ scope แค่ platform เดียว
    // (marketplace hub ของแต่ละ platform) ต่างจาก updateChannels() ด้านบนตรงที่
    // ไม่ sync() ทั้งชุด (ดู ProductController::toggleShopPublished()'s docblock)
    Route::post('products/{product}/shops/{shop}/toggle-published', [ProductController::class, 'toggleShopPublished'])->name('products.toggleShopPublished')->middleware('permission:sales_channels,edit_sales_channels');
    // ปุ่ม "Publish" ของ toolbar หน้า Edit — ตั้ง enabled=true + sync/push
    // Sales Channels ในคำขอเดียว ใช้สิทธิ์เดียวกับ endpoint อื่นๆ ของแผงนี้
    // ด้านล่าง (sales_channels,edit_sales_channels) — ส่วน products,edit_products
    // การันตีอยู่แล้วโดยอัตโนมัติเพราะต้องมีสิทธิ์นั้นถึงจะมาถึงหน้า Edit ได้
    // ตั้งแต่แรก (เหมือน push-lazada/deactivate-lazada/... ด้านล่างที่ไม่ได้
    // เช็คซ้ำเหมือนกัน)
    Route::post('products/{product}/publish', [ProductController::class, 'publish'])->name('products.publish')->middleware('permission:sales_channels,edit_sales_channels');
    // Master Categories panel (edit.tsx) — แยกออกมาเป็นสิทธิ์ของตัวเอง
    // (master_categories) แบบเดียวกับ Sales Channels ด้านบน แทนที่จะพ่วงไปกับ
    // products,edit_products แบบเดิม เพื่อให้จำกัดสิทธิ์แก้ไขหมวดหมู่-หมวดหมู่ย่อย-
    // กลุ่มสินค้าแยกจากสิทธิ์แก้ไขสินค้าทั่วไปได้ (ดู
    // ProductController::buildProductFormProps()'s canEditMasterCategories —
    // ไม่มี canViewMasterCategories คู่กัน เพราะแผงนี้ไม่มี endpoint แบบอ่านอย่างเดียว
    // ให้แยกสิทธิ์ view ออกจาก edit เหมือน Sales Channels)
    Route::put('products/{product}/master-categories', [ProductController::class, 'updateMasterCategories'])->name('products.updateMasterCategories')->middleware('permission:master_categories,edit_master_categories');
    // ให้หน้า mapping ของทั้ง 4 marketplace (Section 1, Category Mapping) กำหนด
    // PIM category ได้จากหน้านั้นเลยตอนสินค้ายังไม่มีหมวดหมู่ — ไม่งั้นปุ่ม "บันทึก
    // Category Mapping" จะเงียบๆ ไม่มีผลอะไร (activeProduct.master_category ยัง
    // null อยู่) โดยไม่บอกเหตุผลใดๆ ให้แอดมินรู้เลย — ดู
    // ProductController::assignCategory()'s docblock ว่าทำไมแยกจาก
    // updateMasterCategories() ด้านบน (คนละกลไกกัน: id-based ตรงๆ ผ่าน
    // CategoryPicker ไม่ใช่ code-based ผ่าน 3 legacy attributes)
    Route::post('products/{product}/assign-category', [ProductController::class, 'assignCategory'])->name('products.assignCategory')->middleware('permission:master_categories,edit_master_categories');
    Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy')->middleware('permission:products,delete_products,work_grids,delete_products');
    Route::post('products/{product}/duplicate', [ProductController::class, 'duplicate'])->name('products.duplicate')->middleware('permission:products,create_products,work_grids,create_products');
    Route::get('products/{product}/attribute-values', [ProductController::class, 'attributeValues'])->name('products.attributeValues')->middleware('permission:products,edit_products,work_grids,edit_products');
    Route::post('products/{product}/upload-description-image', [ProductController::class, 'uploadDescriptionImage'])->name('products.uploadDescriptionImage')->middleware('permission:products,edit_products,work_grids,edit_products');
    Route::post('products/{product}/attributes/{attribute}/upload', [ProductController::class, 'uploadAttributeFile'])->name('products.uploadAttributeFile')->middleware('permission:products,edit_products,work_grids,edit_products');
    Route::get('products/{product}/history', [ProductController::class, 'history'])->name('products.history')->middleware('permission:products,view_history');
    Route::get('products/{product}/timeline', [ProductController::class, 'timeline'])->name('products.timeline')->middleware('permission:products,view_history');
    Route::post('products/{product}/push-lazada/{shop}', [ProductController::class, 'pushToLazada'])->name('products.pushLazada')->middleware('permission:marketplace_lazada,push_products_lazada');
    Route::post('products/{product}/deactivate-lazada/{shop}', [ProductController::class, 'deactivateLazada'])->name('products.deactivateLazada')->middleware('permission:marketplace_lazada,push_products_lazada');
    Route::get('products/{product}/lazada-status/{shop}', [ProductController::class, 'checkLazadaStatus'])->name('products.checkLazadaStatus')->middleware('permission:marketplace_lazada,push_products_lazada');
    Route::post('products/{product}/push-shopee/{shop}', [ProductController::class, 'pushToShopee'])->name('products.pushShopee')->middleware('permission:marketplace_shopee,push_products_shopee');
    Route::post('products/{product}/deactivate-shopee/{shop}', [ProductController::class, 'deactivateShopee'])->name('products.deactivateShopee')->middleware('permission:marketplace_shopee,push_products_shopee');
    Route::post('products/{product}/delete-shopee/{shop}', [ProductController::class, 'deleteFromShopee'])->name('products.deleteFromShopee')->middleware('permission:marketplace_shopee,push_products_shopee');
    Route::get('products/{product}/shopee-status/{shop}', [ProductController::class, 'checkShopeeStatus'])->name('products.checkShopeeStatus')->middleware('permission:marketplace_shopee,push_products_shopee');
    Route::post('products/{product}/push-tiktok/{shop}', [ProductController::class, 'pushToTikTok'])->name('products.pushTiktok')->middleware('permission:marketplace_tiktok,push_products_tiktok');
    Route::post('products/{product}/deactivate-tiktok/{shop}', [ProductController::class, 'deactivateTikTok'])->name('products.deactivateTiktok')->middleware('permission:marketplace_tiktok,push_products_tiktok');
    Route::get('products/{product}/tiktok-status/{shop}', [ProductController::class, 'checkTikTokStatus'])->name('products.checkTiktokStatus')->middleware('permission:marketplace_tiktok,push_products_tiktok');
    Route::post('products/{product}/push-woocommerce/{shop}', [ProductController::class, 'pushToWoocommerce'])->name('products.pushWoocommerce')->middleware('permission:marketplace_woocommerce,push_products_woocommerce');
    Route::post('products/{product}/deactivate-woocommerce/{shop}', [ProductController::class, 'deactivateWoocommerce'])->name('products.deactivateWoocommerce')->middleware('permission:marketplace_woocommerce,push_products_woocommerce');
    Route::get('products/{product}/woocommerce-status/{shop}', [ProductController::class, 'checkWoocommerceStatus'])->name('products.checkWoocommerceStatus')->middleware('permission:marketplace_woocommerce,push_products_woocommerce');
    Route::post('products/{product}/fill-woocommerce-translations', [ProductController::class, 'fillWoocommerceTranslationsForProduct'])->name('products.fillWoocommerceTranslations')->middleware('permission:marketplace_woocommerce,push_products_woocommerce');
    Route::get('products/{product}/sync-jobs/{syncJob}', [ProductController::class, 'marketplaceSyncJobStatus'])->name('products.marketplaceSyncJobStatus')->middleware('permission:sales_channels,view_sales_channels');
    Route::post('products/{product}/check-live-status', [ProductController::class, 'checkLiveStatus'])->name('products.checkLiveStatus')->middleware('permission:sales_channels,view_sales_channels');

    Route::get('attributes', [AttributeController::class, 'index'])->name('attributes.index')->middleware('permission:attributes,list_attributes');
    Route::get('attributes/export', [AttributeController::class, 'export'])->name('attributes.export')->middleware('permission:attributes,list_attributes');
    Route::get('attributes/create', [AttributeController::class, 'create'])->name('attributes.create')->middleware('permission:attributes,create_attributes');

    // Admin-configured external API "options sources" a select/multiselect
    // attribute can bind to instead of a master_source — see
    // App\Services\Catalog\ApiAttributeOptionSync. Registered as their own
    // literal-prefixed group ("attributes/api-sources/...") ahead of the
    // attributes/{attribute}/... wildcard routes below, same convention as
    // attributes/create and attributes/export above.
    // "ผูกกับมาสเตอร์" tab (attributes list): which dropdown attributes mirror a catalog Master
    Route::get('attributes/master-bindings', [AttributeController::class, 'masterBindings'])->name('attributes.masterBindings')->middleware('permission:attributes,list_attributes');
    Route::get('attributes/api-sources', [AttributeApiSourceController::class, 'index'])->name('attributeApiSources.index')->middleware('permission:attribute_api_sources,list_attribute_api_sources');
    Route::get('attributes/api-sources/create', [AttributeApiSourceController::class, 'create'])->name('attributeApiSources.create')->middleware('permission:attribute_api_sources,create_attribute_api_sources');
    Route::post('attributes/api-sources', [AttributeApiSourceController::class, 'store'])->name('attributeApiSources.store')->middleware('permission:attribute_api_sources,create_attribute_api_sources');
    Route::get('attributes/api-sources/{attributeApiSource}/edit', [AttributeApiSourceController::class, 'edit'])->name('attributeApiSources.edit')->middleware('permission:attribute_api_sources,edit_attribute_api_sources');
    Route::put('attributes/api-sources/{attributeApiSource}', [AttributeApiSourceController::class, 'update'])->name('attributeApiSources.update')->middleware('permission:attribute_api_sources,edit_attribute_api_sources');
    Route::delete('attributes/api-sources/{attributeApiSource}', [AttributeApiSourceController::class, 'destroy'])->name('attributeApiSources.destroy')->middleware('permission:attribute_api_sources,delete_attribute_api_sources');
    // GET (not POST) — read-only preview with no side effects, called via a
    // plain fetch() from the admin UI (see attributeApiSources/edit.tsx and
    // index.tsx's "Test" action) without needing to plumb a CSRF token.
    Route::get('attributes/api-sources/{attributeApiSource}/test', [AttributeApiSourceController::class, 'test'])->name('attributeApiSources.test')->middleware('permission:attribute_api_sources,edit_attribute_api_sources');

    // แยกเป็นคนละ action/URL/หน้ากันจริงๆ ต่อแพลตฟอร์มแล้ว (เคยรวมเป็นหน้าเดียว
    // มี Tabs สลับ ก่อนแยกจริงตามที่ user ขอ) — ดู docblock ของ
    // MarketplaceAttributeMappingController อยู่ใต้ path prefix "marketplace/"
    // ไม่ใช่ "attributes/" (ต่างจากตอนแรกที่ทำ) เพราะ nav-secondary.tsx ไฮไลต์
    // เมนู active ด้วยการเทียบ prefix ของ pathname — ถ้าอยู่ใต้ "attributes/"
    // จะโดนเมนู "แอตทริบิวต์" (url: /catalog/attributes) highlight ผิดไปด้วย
    // เพราะ /catalog/attributes/... ก็ขึ้นต้นด้วย /catalog/attributes เหมือนกัน
    Route::get('marketplace/attribute-mapping/export', [MarketplaceAttributeMappingController::class, 'export'])->name('marketplace.attributeMapping.export')->middleware('permission:attributes,edit_attributes');
    Route::get('marketplace/woocommerce/attribute-mapping', [MarketplaceAttributeMappingController::class, 'woocommerce'])->name('marketplace.woocommerce.attributeMapping')->middleware('permission:marketplace_woocommerce,edit_attribute_mapping_woocommerce');
    Route::get('marketplace/woocommerce/products', [WooCommerceAttributeMappingController::class, 'woocommerceProducts'])->name('marketplace.woocommerce.products')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/shopee/attribute-mapping', [MarketplaceAttributeMappingController::class, 'shopee'])->name('marketplace.shopee.attributeMapping')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::get('marketplace/lazada/products', [LazadaAttributeMappingController::class, 'lazadaProducts'])->name('marketplace.lazada.products')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/lazada/products/{product}/detail', [LazadaAttributeMappingController::class, 'productDetail'])->name('marketplace.lazada.products.detail')->middleware('permission:marketplace,list_marketplace');
    // ปุ่ม "แนะนำหมวดหมู่จาก Lazada" ของ Section 1 (Category Mapping) —
    // สิทธิ์เดียวกับที่ใช้บันทึกการแมป (categories,edit_categories) เพราะเป็น
    // ส่วนหนึ่งของ workflow เดียวกัน ไม่ใช่แค่ดูข้อมูล
    Route::get('marketplace/lazada/products/{product}/category-suggestions', [LazadaAttributeMappingController::class, 'categorySuggestions'])->name('marketplace.lazada.products.categorySuggestions')->middleware('permission:marketplace_lazada,edit_category_mapping_lazada');
    // "Master Product List" — การ์ดที่ 4 ของ platform-hub.tsx (Lazada เท่านั้น
    // ตอนนี้) — ดู LazadaMasterProductsController's docblock
    Route::get('marketplace/lazada/master-products', [LazadaMasterProductsController::class, 'index'])->name('marketplace.lazada.masterProducts')->middleware('permission:marketplace_lazada,list_marketplace_lazada');
    Route::post('marketplace/lazada/master-products/sync', [LazadaMasterProductsController::class, 'sync'])->name('marketplace.lazada.masterProducts.sync')->middleware('permission:marketplace_lazada,sync_master_products_lazada');
    // "จับคู่สินค้า (Product Matching)" — listing จริงบนทุก marketplace ↔ PIM
    // product ต่อร้าน (phase 1 อ่านอย่างเดียว + auto-match ตาม SKU) — ดู
    // ProductMatchingController / MarketplaceListingSyncService
    // มาสเตอร์ > มาร์เก็ตเพลส: หน้ารวม (การ์ดเดียว) + "Marketplace Product Master" ตารางสินค้าทุก
    // platform (อ่านอย่างเดียว) — ดู MarketplaceProductMasterController
    Route::get('marketplace', fn () => Inertia::render('catalog/marketplace/marketplace-hub'))->name('marketplace.hub')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/product-master', [MarketplaceProductMasterController::class, 'index'])->name('marketplace.productMaster')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/product-master/export', [MarketplaceProductMasterController::class, 'export'])->name('marketplace.productMaster.export')->middleware('permission:marketplace,list_marketplace');
    // "สินค้า (Product Mapping)" ทุก platform ในตารางเดียว — ดู MarketplaceProductMappingController
    Route::get('marketplace/product-mapping', [MarketplaceProductMappingController::class, 'index'])->name('marketplace.productMapping')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/product-matching', [ProductMatchingController::class, 'index'])->name('marketplace.productMatching')->middleware('permission:marketplace,list_marketplace');
    // "ซิงค์สินค้ามาร์เก็ตเพลส" + "ประวัติการซิงค์สินค้ามาร์เก็ตเพลส" — ดู MarketplaceListingSyncController
    Route::get('marketplace/listing-sync', [MarketplaceListingSyncController::class, 'index'])->name('marketplace.listingSync')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/listing-sync/history', [MarketplaceListingSyncController::class, 'history'])->name('marketplace.listingSync.history')->middleware('permission:marketplace,list_marketplace');
    // ประวัติการแชร์สินค้า (push / ปิดการขาย / ลบ) ไปมาร์เก็ตเพลส — ProductMarketplaceSyncJob ทุกแถว (อ่านอย่างเดียว)
    // ผูกแอตทริบิวต์สินค้า: every PIM attribute with what it feeds on each marketplace — saving checks the
    // platform's edit_attribute_mapping_{platform} (MarketplaceAttributeBindingController::mayEdit) and goes
    // through that platform's own mapping controller
    Route::get('marketplace/attribute-binding', [MarketplaceAttributeBindingController::class, 'index'])->name('marketplace.attributeBinding')->middleware('permission:marketplace,list_marketplace');
    Route::put('marketplace/attribute-binding/{attribute}', [MarketplaceAttributeBindingController::class, 'update'])->name('marketplace.attributeBinding.update')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/attribute-binding/{attribute}/options/{platform}', [MarketplaceAttributeBindingController::class, 'options'])->name('marketplace.attributeBinding.options')->middleware('permission:marketplace,list_marketplace');
    Route::put('marketplace/attribute-binding/{attribute}/options/{platform}', [MarketplaceAttributeBindingController::class, 'updateOptions'])->name('marketplace.attributeBinding.updateOptions')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/attribute-binding/pim-attributes', [MarketplaceAttributeBindingController::class, 'pimAttributes'])->name('marketplace.attributeBinding.pimAttributes')->middleware('permission:marketplace,list_marketplace');
    // ผูกหมวดหมู่สินค้า: every PIM product group with its category on each marketplace — saving checks the
    // platform's edit_category_mapping_{platform} (MarketplaceCategoryBindingController::mayEdit); the
    // dialog browses the platform's tree with CategoryController's lookups
    Route::get('marketplace/category-binding', [MarketplaceCategoryBindingController::class, 'index'])->name('marketplace.categoryBinding')->middleware('permission:marketplace,list_marketplace');
    Route::put('marketplace/category-binding/{category}', [MarketplaceCategoryBindingController::class, 'update'])->name('marketplace.categoryBinding.update')->middleware('permission:marketplace,list_marketplace');
    // a read from the platform; it checks edit_attribute_mapping_{platform} itself (CategoryAttributeSync::mayRun)
    Route::get('marketplace/category-binding/{category}/suggestions/{platform}', [MarketplaceCategoryBindingController::class, 'suggestions'])->name('marketplace.categoryBinding.suggestions')->middleware('permission:marketplace,list_marketplace');
    Route::post('marketplace/category-binding/platform-categories/{platform}/sync-attributes', [MarketplaceCategoryBindingController::class, 'syncAttributes'])->name('marketplace.categoryBinding.syncAttributes')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/category-binding/platform-categories/{platform}/children', [CategoryController::class, 'marketplaceCategoryChildren'])->name('marketplace.categoryBinding.children')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/category-binding/platform-categories/{platform}/search', [CategoryController::class, 'marketplaceCategorySearch'])->name('marketplace.categoryBinding.search')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/category-binding/platform-categories/{platform}/path', [CategoryController::class, 'marketplaceCategoryPath'])->name('marketplace.categoryBinding.path')->middleware('permission:marketplace,list_marketplace');
    // "ค้นหารายการสินค้ามาร์เกตเพลส": one product number → its listings on every shop
    Route::get('marketplace/listing-search', [MarketplaceListingSearchController::class, 'index'])->name('marketplace.listingSearch')->middleware('permission:marketplace,list_marketplace');
    // its "จัดการ" dialog: the listing's marketplace category / brand ↔ the PIM ones bound to them — saving
    // also needs the platform's edit_category_mapping_* / edit_brand_mapping_* (checked in the controller)
    Route::get('marketplace/listing-search/listings/{listing}/mapping', [MarketplaceListingMappingController::class, 'show'])->name('marketplace.listingSearch.mapping')->middleware('permission:marketplace,list_marketplace');
    Route::put('marketplace/listing-search/listings/{listing}/mapping/product', [MarketplaceListingMappingController::class, 'updateProduct'])->name('marketplace.listingSearch.mapping.product')->middleware('permission:products,edit_products');
    Route::put('marketplace/listing-search/listings/{listing}/mapping/category', [MarketplaceListingMappingController::class, 'updateCategory'])->name('marketplace.listingSearch.mapping.category')->middleware('permission:marketplace,list_marketplace');
    Route::put('marketplace/listing-search/listings/{listing}/mapping/brand', [MarketplaceListingMappingController::class, 'updateBrand'])->name('marketplace.listingSearch.mapping.brand')->middleware('permission:marketplace,list_marketplace');
    // the dialog's PIM category / brand pickers (the same search as categories/search and brands/search-pim)
    Route::get('marketplace/listing-search/pim-categories', [CategoryController::class, 'searchCategories'])->name('marketplace.listingSearch.pimCategories')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/listing-search/listings/{listing}/attributes', [MarketplaceListingAttributeController::class, 'show'])->name('marketplace.listingSearch.attributes')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/listing-search/pim-attributes', [ShopeeAttributeMappingController::class, 'listAllPimAttributes'])->name('marketplace.listingSearch.pimAttributes')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/listing-search/pim-brands', [BrandController::class, 'searchPimBrands'])->name('marketplace.listingSearch.pimBrands')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/push-history', [MarketplacePushHistoryController::class, 'index'])->name('marketplace.pushHistory')->middleware('permission:marketplace,list_marketplace');
    // "Export สินค้า" — a shop's live products as the platform's own export file (WooCommerce first)
    Route::get('marketplace/export', [MarketplaceExportController::class, 'index'])->name('marketplace.export')->middleware('permission:marketplace,list_marketplace');
    Route::post('marketplace/export/woocommerce', [MarketplaceExportController::class, 'storeWooCommerce'])->name('marketplace.export.woocommerce')->middleware(['permission:marketplace,list_marketplace', 'throttle:10,1']);
    Route::post('marketplace/export/shopee', [MarketplaceExportController::class, 'storeShopee'])->name('marketplace.export.shopee')->middleware(['permission:marketplace,list_marketplace', 'throttle:10,1']);
    Route::post('marketplace/export/lazada/products', [MarketplaceExportController::class, 'storeLazadaList'])->name('marketplace.export.lazada.products')->middleware(['permission:marketplace,list_marketplace', 'throttle:10,1']);
    Route::post('marketplace/export/lazada', [MarketplaceExportController::class, 'storeLazada'])->name('marketplace.export.lazada')->middleware(['permission:marketplace,list_marketplace', 'throttle:10,1']);
    Route::post('marketplace/export/tiktok/products', [MarketplaceExportController::class, 'storeTikTokList'])->name('marketplace.export.tiktok.products')->middleware(['permission:marketplace,list_marketplace', 'throttle:10,1']);
    Route::post('marketplace/export/tiktok', [MarketplaceExportController::class, 'storeTikTok'])->name('marketplace.export.tiktok')->middleware(['permission:marketplace,list_marketplace', 'throttle:10,1']);
    Route::get('marketplace/export/{jobTracker}/download', [MarketplaceExportController::class, 'download'])->name('marketplace.export.download')->middleware('permission:marketplace,list_marketplace');
    Route::post('marketplace/listing-sync', [MarketplaceListingSyncController::class, 'sync'])->name('marketplace.listingSync.sync')->middleware('permission:products,edit_products');
    // phase 2 — ผูก/ชุดรวม/ยืนยันคำแนะนำ/ยกเลิกการผูก/ซ่อน (แก้แค่ DB ไม่ยิง API
    // marketplace) — ดู ProductMatchingActionsController
    Route::post('marketplace/product-matching/bulk-accept', [ProductMatchingActionsController::class, 'bulkAccept'])->name('marketplace.productMatching.bulkAccept')->middleware('permission:products,edit_products');
    Route::post('marketplace/product-matching/listings/{listing}/link', [ProductMatchingActionsController::class, 'link'])->name('marketplace.productMatching.link')->middleware('permission:products,edit_products');
    Route::post('marketplace/product-matching/listings/{listing}/bundle', [ProductMatchingActionsController::class, 'bundle'])->name('marketplace.productMatching.bundle')->middleware('permission:products,edit_products');
    Route::post('marketplace/product-matching/listings/{listing}/accept', [ProductMatchingActionsController::class, 'accept'])->name('marketplace.productMatching.accept')->middleware('permission:products,edit_products');
    Route::post('marketplace/product-matching/listings/{listing}/unlink', [ProductMatchingActionsController::class, 'unlink'])->name('marketplace.productMatching.unlink')->middleware('permission:products,edit_products');
    Route::post('marketplace/product-matching/listings/{listing}/ignore', [ProductMatchingActionsController::class, 'ignore'])->name('marketplace.productMatching.ignore')->middleware('permission:products,edit_products');
    // "รายละเอียด" dialog (JSON) — full listing detail, fetched read-only on
    // demand into marketplace_listing_details — ดู ProductMatchingDetailController
    Route::get('marketplace/product-matching/listings/{listing}/detail', [ProductMatchingDetailController::class, 'show'])->name('marketplace.productMatching.detail')->middleware('permission:marketplace,list_marketplace');
    Route::post('marketplace/product-matching/listings/{listing}/detail/refresh', [ProductMatchingDetailController::class, 'refresh'])->name('marketplace.productMatching.detail.refresh')->middleware('permission:products,edit_products');
    Route::get('marketplace/product-matching/listings/{listing}/raw', [ProductMatchingDetailController::class, 'raw'])->name('marketplace.productMatching.raw')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/product-matching/listings/{listing}/raw/attributes', [ProductMatchingDetailController::class, 'rawAttributes'])->name('marketplace.productMatching.raw.attributes')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/product-matching/listings/{listing}/raw/payload', [ProductMatchingDetailController::class, 'rawPushPayload'])->name('marketplace.productMatching.raw.payload')->middleware('permission:marketplace,list_marketplace');
    Route::post('marketplace/product-matching/listings/{listing}/raw/refresh', [ProductMatchingDetailController::class, 'rawRefresh'])->name('marketplace.productMatching.raw.refresh')->middleware('permission:products,edit_products');
    Route::post('marketplace/product-matching/listings/{listing}/postman', [ProductMatchingDetailController::class, 'postman'])->name('marketplace.productMatching.postman')->middleware(['permission:marketplace,list_marketplace', 'throttle:5,1']);
    // "นำเข้าและแก้ไขข้อมูลจาก {platform}" (Product Mapping object page) — ดู ListingImportController
    Route::get('marketplace/products/{product}/platform-edit/{platform}', [ListingImportController::class, 'form'])->name('marketplace.platformEdit.form')->middleware('permission:products,edit_products');
    Route::post('marketplace/products/{product}/platform-edit/{platform}', [ListingImportController::class, 'save'])->name('marketplace.platformEdit.save')->middleware('permission:products,edit_products');
    Route::post('marketplace/products/{product}/listing-import/{listing}/images', [ListingImportController::class, 'applyImages'])->name('marketplace.listingImport.images')->middleware('permission:products,edit_products');
    Route::put('marketplace/products/{product}/gallery', [ListingImportController::class, 'saveGallery'])->name('marketplace.platformEdit.gallery')->middleware('permission:products,edit_products');
    Route::get('marketplace/products/{product}/listing-category/{platform}', [ListingImportController::class, 'listingCategory'])->name('marketplace.platformEdit.listingCategory')->middleware('permission:products,list_products');
    // step "Push ไป {platform}" ของหน้า Map สินค้า — ที่เดียวที่ push/ปิดการขาย/ลบ ได้ (ดู PlatformPushController)
    Route::get('marketplace/products/{product}/push/{platform}', [PlatformPushController::class, 'status'])->name('marketplace.platformPush.status')->middleware('permission:products,list_products');
    Route::post('marketplace/product-matching/listings/{listing}/unignore', [ProductMatchingActionsController::class, 'unignore'])->name('marketplace.productMatching.unignore')->middleware('permission:products,edit_products');
    Route::get('marketplace/shopee/products', [ShopeeAttributeMappingController::class, 'shopeeProducts'])->name('marketplace.shopee.products')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/shopee/products/{product}/detail', [ShopeeAttributeMappingController::class, 'productDetail'])->name('marketplace.shopee.products.detail')->middleware('permission:marketplace,list_marketplace');
    // ปุ่ม "แนะนำหมวดหมู่จาก Shopee" ของ Section 1 (Category Mapping) — mirror
    // ของ marketplace.lazada.products.categorySuggestions เป๊ะ เหตุผลสิทธิ์
    // เดียวกัน (เป็นส่วนหนึ่งของ workflow แมปหมวดหมู่ ไม่ใช่แค่ดูข้อมูล)
    Route::get('marketplace/shopee/products/{product}/category-suggestions', [ShopeeAttributeMappingController::class, 'categorySuggestions'])->name('marketplace.shopee.products.categorySuggestions')->middleware('permission:marketplace_shopee,edit_category_mapping_shopee');
    Route::get('marketplace/lazada/attribute-mapping', [MarketplaceAttributeMappingController::class, 'lazada'])->name('marketplace.lazada.attributeMapping')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::get('marketplace/tiktok/attribute-mapping', [MarketplaceAttributeMappingController::class, 'tiktok'])->name('marketplace.tiktok.attributeMapping')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::get('marketplace/tiktok/products', [TikTokAttributeMappingController::class, 'tiktokProducts'])->name('marketplace.tiktok.products')->middleware('permission:marketplace,list_marketplace');
    Route::get('marketplace/tiktok/products/{product}/detail', [TikTokAttributeMappingController::class, 'productDetail'])->name('marketplace.tiktok.products.detail')->middleware('permission:marketplace,list_marketplace');
    // ปุ่ม "แนะนำหมวดหมู่จาก TikTok" ของ Section 1 (Category Mapping) — mirror
    // ของ marketplace.lazada/shopee.products.categorySuggestions เป๊ะ
    Route::get('marketplace/tiktok/products/{product}/category-suggestions', [TikTokAttributeMappingController::class, 'categorySuggestions'])->name('marketplace.tiktok.products.categorySuggestions')->middleware('permission:marketplace_tiktok,edit_category_mapping_tiktok');
    Route::post('attributes/woocommerce-mapping', [WooCommerceAttributeMappingController::class, 'update'])->name('attributes.saveWoocommerceMapping')->middleware('permission:marketplace_woocommerce,edit_attribute_mapping_woocommerce');
    Route::post('attributes/woocommerce-mapping/sync', [WooCommerceAttributeMappingController::class, 'syncWoocommerceAttributes'])->name('attributes.syncWoocommerceAttributes')->middleware('permission:marketplace_woocommerce,edit_attribute_mapping_woocommerce');
    Route::get('attributes/woocommerce-mapping/attributes-list', [WooCommerceAttributeMappingController::class, 'woocommerceAttributesList'])->name('attributes.woocommerceAttributesList')->middleware('permission:marketplace_woocommerce,edit_attribute_mapping_woocommerce');
    Route::get('attributes/woocommerce-mapping/payload-fields', [WooCommerceAttributeMappingController::class, 'payloadFieldMappings'])->name('attributes.woocommercePayloadFieldMappings')->middleware('permission:marketplace_woocommerce,edit_attribute_mapping_woocommerce');
    Route::get('attributes/woocommerce-mapping/timeline', [WooCommerceAttributeMappingController::class, 'timeline'])->name('attributes.woocommerceMappingTimeline')->middleware('permission:marketplace_woocommerce,view_attribute_mapping_history_woocommerce');
    Route::post('attributes/woocommerce-mapping/attribute-family', [WooCommerceAttributeMappingController::class, 'syncAttributeFamily'])->name('attributes.woocommerceSyncAttributeFamily')->middleware('permission:marketplace_woocommerce,edit_attribute_mapping_woocommerce');
    Route::post('attributes/shopee-mapping', [ShopeeAttributeMappingController::class, 'update'])->name('attributes.saveShopeeMapping')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::post('attributes/shopee-mapping/sync', [ShopeeAttributeMappingController::class, 'syncShopeeAttributes'])->name('attributes.syncShopeeAttributes')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::post('attributes/shopee-mapping/options', [ShopeeAttributeMappingController::class, 'updateOptionMappings'])->name('attributes.saveShopeeOptionMapping')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::get('attributes/shopee-mapping/payload-fields', [ShopeeAttributeMappingController::class, 'payloadFieldMappings'])->name('attributes.shopeePayloadFieldMappings')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::post('attributes/shopee-mapping/attribute-family', [ShopeeAttributeMappingController::class, 'syncAttributeFamily'])->name('attributes.shopeeSyncAttributeFamily')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::get('attributes/shopee-mapping/timeline', [ShopeeAttributeMappingController::class, 'timeline'])->name('attributes.shopeeMappingTimeline')->middleware('permission:marketplace_shopee,view_attribute_mapping_history_shopee');
    Route::get('attributes/search-pim', [ShopeeAttributeMappingController::class, 'searchPimAttributes'])->name('attributes.searchPim')->middleware('permission:attributes,edit_attributes');
    // ปุ่ม "ดู attributes ทั้งหมด" ใน PimAttributePicker — ดู
    // ShopeeAttributeMappingController::listAllPimAttributes()'s docblock
    Route::get('attributes/list-all-pim', [ShopeeAttributeMappingController::class, 'listAllPimAttributes'])->name('attributes.listAllPim')->middleware('permission:attributes,edit_attributes');
    Route::post('attributes/lazada-mapping', [LazadaAttributeMappingController::class, 'update'])->name('attributes.saveLazadaMapping')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::post('attributes/lazada-mapping/sync', [LazadaAttributeMappingController::class, 'syncLazadaAttributes'])->name('attributes.syncLazadaAttributes')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::post('attributes/lazada-mapping/options', [LazadaAttributeMappingController::class, 'updateOptionMappings'])->name('attributes.saveLazadaOptionMapping')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::get('attributes/lazada-mapping/payload-fields', [LazadaAttributeMappingController::class, 'payloadFieldMappings'])->name('attributes.lazadaPayloadFieldMappings')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::post('attributes/lazada-mapping/attribute-family', [LazadaAttributeMappingController::class, 'syncAttributeFamily'])->name('attributes.lazadaSyncAttributeFamily')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::get('attributes/lazada-mapping/timeline', [LazadaAttributeMappingController::class, 'timeline'])->name('attributes.lazadaMappingTimeline')->middleware('permission:marketplace_lazada,view_attribute_mapping_history_lazada');
    Route::post('attributes/tiktok-mapping', [TikTokAttributeMappingController::class, 'update'])->name('attributes.saveTiktokMapping')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::post('attributes/tiktok-mapping/sync', [TikTokAttributeMappingController::class, 'syncTikTokAttributes'])->name('attributes.syncTikTokAttributes')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::post('attributes/tiktok-mapping/options', [TikTokAttributeMappingController::class, 'updateOptionMappings'])->name('attributes.saveTikTokOptionMapping')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::get('attributes/tiktok-mapping/payload-fields', [TikTokAttributeMappingController::class, 'payloadFieldMappings'])->name('attributes.tiktokPayloadFieldMappings')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::post('attributes/tiktok-mapping/attribute-family', [TikTokAttributeMappingController::class, 'syncAttributeFamily'])->name('attributes.tiktokSyncAttributeFamily')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::get('attributes/tiktok-mapping/timeline', [TikTokAttributeMappingController::class, 'timeline'])->name('attributes.tiktokMappingTimeline')->middleware('permission:marketplace_tiktok,view_attribute_mapping_history_tiktok');
    Route::post('attributes', [AttributeController::class, 'store'])->name('attributes.store')->middleware('permission:attributes,create_attributes');
    Route::get('attributes/{attribute}/edit', [AttributeController::class, 'edit'])->name('attributes.edit')->middleware('permission:attributes,edit_attributes');
    Route::put('attributes/{attribute}', [AttributeController::class, 'update'])->name('attributes.update')->middleware('permission:attributes,edit_attributes');
    Route::delete('attributes/{attribute}', [AttributeController::class, 'destroy'])->name('attributes.destroy')->middleware('permission:attributes,delete_attributes');
    Route::put('attributes/{attribute}/master-binding', [AttributeController::class, 'updateMasterBinding'])->name('attributes.masterBinding.update')->middleware('permission:attributes,edit_attributes');
    Route::post('attributes/{attribute}/master-binding/sync', [AttributeController::class, 'syncMasterBinding'])->name('attributes.masterBinding.sync')->middleware('permission:attributes,edit_attributes');
    Route::get('attributes/{attribute}/history', [AttributeController::class, 'history'])->name('attributes.history')->middleware('permission:attributes,view_history');
    Route::get('attributes/{attribute}/options-list', [AttributeOptionController::class, 'listForMapping'])->name('attributes.options.listForMapping')->middleware('permission:attributes,edit_attributes');
    Route::post('attributes/{attribute}/options', [AttributeOptionController::class, 'store'])->name('attributes.options.store')->middleware('permission:attributes,edit_attributes');
    // เส้นทางเดียวกันเป๊ะกับด้านบน (AttributeOptionController::store() ตัวเดิม
    // ไม่ได้แก้อะไรเลย) แค่แยกสิทธิ์ออกมาต่างหาก — ใช้โดย QuickAddOptionDialog
    // บนหน้าแก้ไขสินค้าเท่านั้น (เพิ่ม option ทีละตัวแบบเร็วๆ ไม่ออกจากฟอร์ม
    // สินค้า) เดิม dialog นี้ยิงไป route เดียวกับหน้า options CRUD เต็มรูปแบบ
    // เลยต้องมีสิทธิ์ attributes.edit_attributes ทั้งที่ผู้ใช้ไม่จำเป็นต้องมีสิทธิ์
    // แก้ไขตัว attribute เองเลยก็ได้ — แยกเป็น attributes.quick_add_options
    // ต่างหาก (ดู migration split_quick_add_options_permission_from_attributes)
    Route::post('attributes/{attribute}/options/quick-add', [AttributeOptionController::class, 'store'])->name('attributes.options.quickAdd')->middleware('permission:attributes,quick_add_options');
    // ต้อง register route นี้ไว้ก่อน route {option} ด้านล่าง ไม่งั้นคำว่า "batch" จะถูกตีความเป็น {option} id ไปแทน
    Route::put('attributes/{attribute}/options/batch', [AttributeOptionController::class, 'batchUpdate'])->name('attributes.options.batchUpdate')->middleware('permission:attributes,edit_attributes');
    Route::put('attributes/{attribute}/options/{option}', [AttributeOptionController::class, 'update'])->name('attributes.options.update')->middleware('permission:attributes,edit_attributes');
    Route::delete('attributes/{attribute}/options/{option}', [AttributeOptionController::class, 'destroy'])->name('attributes.options.destroy')->middleware('permission:attributes,edit_attributes');
    // "ยกเลิก custom" ตัวเลือกหนึ่งตัว แล้วดึงค่ากลับจาก master — เฉพาะ
    // attribute ที่ผูก master_source ไว้เท่านั้น (ดู AttributeOptionController::resetToMaster())
    Route::post('attributes/{attribute}/options/{option}/reset-to-master', [AttributeOptionController::class, 'resetToMaster'])->name('attributes.options.resetToMaster')->middleware('permission:attributes,edit_attributes');

    Route::get('brands', [BrandController::class, 'index'])->name('brands.index')->middleware('permission:brands,list_brands');
    Route::get('brands/create', [BrandController::class, 'create'])->name('brands.create')->middleware('permission:brands,edit_brands');
    Route::post('brands', [BrandController::class, 'store'])->name('brands.store')->middleware('permission:brands,edit_brands');
    Route::get('brands/{brand}/edit', [BrandController::class, 'edit'])->name('brands.edit')->middleware('permission:brands,edit_brands');
    Route::put('brands/{brand}', [BrandController::class, 'update'])->name('brands.update')->middleware('permission:brands,edit_brands');
    Route::delete('brands/{brand}', [BrandController::class, 'destroy'])->name('brands.destroy')->middleware('permission:brands,edit_brands');

    // ไม่มีหน้ารวม GET brands/marketplace-sync แล้ว — props ทั้งสองตัวของมัน
    // (lastSyncedAt/activeSyncJobs) และทุก action ที่มันลิงก์ไปย้ายไปอยู่ที่
    // categories/marketplace-sync.tsx แล้ว (ดู docblock ของ
    // CategoryController::marketplaceSync())
    Route::post('brands/sync-shopee', [BrandController::class, 'syncShopeeBrands'])->name('brands.syncShopee')->middleware('permission:marketplace_shopee,edit_brand_mapping_shopee');
    // ไม่มีหน้า GET brands/shopee-mapping แล้ว — การจับคู่แบรนด์ Shopee ย้ายไป
    // อยู่ที่ categories/shopee-mapping.tsx แทน (เพราะ get_brand_list ผูกกับ
    // category อยู่แล้ว การจับคู่ตรงจุดที่กำลังดู category อยู่พอดีเลยสมเหตุสมผล
    // กว่าแยกเป็นหน้ารายชื่อแบรนด์แบบ global ต่างหาก) route POST ด้านล่างนี้
    // ยังเหมือนเดิม ยังคงทำหน้าที่บันทึกข้อมูลจริงอยู่ ส่วน endpoint search-pim/
    // shopee-brands-for-category ที่มันทำงานคู่กันด้วยตอนนี้ย้ายไปอยู่ใน
    // กลุ่ม categories/ ด้านล่างแล้ว
    Route::post('brands/shopee-mapping', [BrandController::class, 'bulkMapShopeeBrand'])->name('brands.bulkMapShopee')->middleware('permission:marketplace_shopee,edit_brand_mapping_shopee');
    Route::get('brands/search-pim', [BrandController::class, 'searchPimBrands'])->name('brands.searchPim')->middleware('permission:brands,edit_brands');
    Route::get('marketplace-brands/{platform}/search', [BrandController::class, 'marketplaceBrandSearch'])->name('marketplaceBrands.search')->middleware('permission:brands,list_brands');
    Route::get('marketplace-brands/{platform}/lookup', [BrandController::class, 'marketplaceBrandLookup'])->name('marketplaceBrands.lookup')->middleware('permission:brands,list_brands');
    Route::post('brands/sync-woocommerce', [BrandController::class, 'syncWoocommerceBrands'])->name('brands.syncWoocommerce')->middleware('permission:marketplace_woocommerce,edit_brand_mapping_woocommerce');
    // ไม่มีหน้า GET brands/woocommerce-mapping หรือ endpoint
    // brands/search-woocommerce แล้ว — ย้ายแบบเดียวกับของ Lazada ด้านบน
    // การจัดการแบรนด์ WooCommerce ตอนนี้ย้ายไปอยู่ที่ categories/woocommerce-mapping.tsx
    Route::post('brands/woocommerce-mapping', [BrandController::class, 'bulkMapWoocommerceBrand'])->name('brands.bulkMapWoocommerce')->middleware('permission:marketplace_woocommerce,edit_brand_mapping_woocommerce');
    Route::post('brands/sync-lazada', [BrandController::class, 'syncLazadaBrands'])->name('brands.syncLazada')->middleware('permission:marketplace_lazada,edit_brand_mapping_lazada');
    // ไม่มีหน้า GET brands/lazada-mapping หรือ endpoint brands/search-lazada
    // แล้ว — การจัดการแบรนด์ Lazada ตอนนี้ย้ายไปอยู่ที่ categories/lazada-mapping.tsx
    // โดยจับคู่กันคนละทิศทาง (ดู docblock ของหน้านั้นและของ
    // BrandController::lazadaBrandsList()) route POST ด้านล่างนี้ยังเหมือนเดิม
    // ยังคงทำหน้าที่บันทึกข้อมูลจริงอยู่
    Route::post('brands/lazada-mapping', [BrandController::class, 'bulkMapLazadaBrand'])->name('brands.bulkMapLazada')->middleware('permission:marketplace_lazada,edit_brand_mapping_lazada');
    Route::post('brands/sync-tiktok', [BrandController::class, 'syncTiktokBrands'])->name('brands.syncTiktok')->middleware('permission:marketplace_tiktok,edit_brand_mapping_tiktok');
    // ไม่มีหน้า GET brands/tiktok-mapping หรือ endpoint brands/search-tiktok
    // แล้ว — ย้ายแบบเดียวกับของ Lazada/WooCommerce ด้านบน การจัดการแบรนด์
    // TikTok ตอนนี้ย้ายไปอยู่ที่ categories/tiktok-mapping.tsx
    Route::post('brands/tiktok-mapping', [BrandController::class, 'bulkMapTiktokBrand'])->name('brands.bulkMapTiktok')->middleware('permission:marketplace_tiktok,edit_brand_mapping_tiktok');
    // route สำหรับเช็คสถานะ/ยกเลิก brand-sync job ที่อยู่ใน queue แบบทั่วไป
    // (ใช้ได้ทั้ง Shopee, Lazada, TikTok, ...) — ไม่ได้ผูกกับแพลตฟอร์มไหนโดยเฉพาะ
    // path ของ route เลยตั้งชื่อตามแนวคิด ("sync-jobs") ไม่ใช่ชื่อแพลตฟอร์มใดแพลตฟอร์มหนึ่ง
    Route::get('brands/sync-jobs/{jobTracker}/status', [BrandController::class, 'brandSyncStatus'])->name('brands.syncStatus')->middleware('permission:brands,edit_brands');
    Route::post('brands/sync-jobs/{jobTracker}/cancel', [BrandController::class, 'cancelBrandSync'])->name('brands.syncCancel')->middleware('permission:brands,edit_brands');

    // "หน่วยนับพื้นฐาน" (Base Units) — หน้าจัดการ master สไตล์เดียวกับ Brands
    // ที่แก้แถว AttributeOption ของ attribute `pbaseunit` โดยตรง (ดู docblock
    // ของ BaseUnitController) จึงมีสิทธิ์ resource ของตัวเอง `base_units` แยก
    // จาก `attributes` — backfill ให้ role เดิมผ่าน migration
    // backfill_base_units_permission เหมือนที่ Brands ทำ
    Route::get('base-units', [BaseUnitController::class, 'index'])->name('baseUnits.index')->middleware('permission:base_units,list_base_units');
    Route::get('base-units/create', [BaseUnitController::class, 'create'])->name('baseUnits.create')->middleware('permission:base_units,edit_base_units');
    Route::post('base-units', [BaseUnitController::class, 'store'])->name('baseUnits.store')->middleware('permission:base_units,edit_base_units');
    Route::get('base-units/{baseUnit}/edit', [BaseUnitController::class, 'edit'])->name('baseUnits.edit')->middleware('permission:base_units,edit_base_units');
    Route::put('base-units/{baseUnit}', [BaseUnitController::class, 'update'])->name('baseUnits.update')->middleware('permission:base_units,edit_base_units');
    Route::delete('base-units/{baseUnit}', [BaseUnitController::class, 'destroy'])->name('baseUnits.destroy')->middleware('permission:base_units,edit_base_units');

    Route::get('attributeGroups', [AttributeGroupController::class, 'index'])->name('attributeGroups.index')->middleware('permission:attribute_groups,list_attribute_groups');
    Route::get('attributeGroups/create', [AttributeGroupController::class, 'create'])->name('attributeGroups.create')->middleware('permission:attribute_groups,create_attribute_groups');
    Route::post('attributeGroups', [AttributeGroupController::class, 'store'])->name('attributeGroups.store')->middleware('permission:attribute_groups,create_attribute_groups');
    Route::get('attributeGroups/{attributeGroup}/edit', [AttributeGroupController::class, 'edit'])->name('attributeGroups.edit')->middleware('permission:attribute_groups,edit_attribute_groups');
    Route::put('attributeGroups/{attributeGroup}', [AttributeGroupController::class, 'update'])->name('attributeGroups.update')->middleware('permission:attribute_groups,edit_attribute_groups');
    Route::get('attributeGroups/{attributeGroup}/usage', [AttributeGroupController::class, 'usage'])->name('attributeGroups.usage')->middleware('permission:attribute_groups,delete_attribute_groups');
    Route::delete('attributeGroups/{attributeGroup}', [AttributeGroupController::class, 'destroy'])->name('attributeGroups.destroy')->middleware('permission:attribute_groups,delete_attribute_groups');
    Route::get('attributeGroups/{attributeGroup}/history', [AttributeGroupController::class, 'history'])->name('attributeGroups.history')->middleware('permission:attribute_groups,view_history');

    Route::get('attributeFamilies', [AttributeFamilyController::class, 'index'])->name('attributeFamilies.index')->middleware('permission:attribute_families,list_attribute_families');
    Route::get('attributeFamilies/create', [AttributeFamilyController::class, 'create'])->name('attributeFamilies.create')->middleware('permission:attribute_families,create_attribute_families');
    Route::post('attributeFamilies', [AttributeFamilyController::class, 'store'])->name('attributeFamilies.store')->middleware('permission:attribute_families,create_attribute_families');
    Route::get('attributeFamilies/default-assignments', [AttributeFamilyController::class, 'defaultAssignments'])->name('attributeFamilies.defaultAssignments')->middleware('permission:attribute_families,list_attribute_families');
    Route::get('attributeFamilies/product-groups-for-bulk-generate', [AttributeFamilyController::class, 'productGroupsForBulkGenerate'])->name('attributeFamilies.productGroupsForBulkGenerate')->middleware('permission:attribute_families,create_attribute_families');
    Route::get('attributeFamilies/product-groups-for-bulk-generate/ids', [AttributeFamilyController::class, 'productGroupsForBulkGenerateIds'])->name('attributeFamilies.productGroupsForBulkGenerateIds')->middleware('permission:attribute_families,create_attribute_families');
    Route::post('attributeFamilies/bulk-generate', [AttributeFamilyController::class, 'bulkGenerate'])->name('attributeFamilies.bulkGenerate')->middleware('permission:attribute_families,create_attribute_families');
    Route::get('attributeFamilies/{attributeFamily}/edit', [AttributeFamilyController::class, 'edit'])->name('attributeFamilies.edit')->middleware('permission:attribute_families,edit_attribute_families');
    Route::put('attributeFamilies/{attributeFamily}', [AttributeFamilyController::class, 'update'])->name('attributeFamilies.update')->middleware('permission:attribute_families,edit_attribute_families');
    // ทำสำเนา — ถือเป็นการ "สร้าง" ตระกูลใหม่ (โค้ดใหม่, id ใหม่) เลยใช้สิทธิ์
    // create_attribute_families ตัวเดียวกับปุ่ม "Create" แทนที่จะแยกสิทธิ์ของตัว
    // เอง — เหมือนแพทเทิร์นเดียวกับ ProductController::duplicate() ที่ใช้
    // permission:products,create_products
    Route::post('attributeFamilies/{attributeFamily}/duplicate', [AttributeFamilyController::class, 'duplicate'])->name('attributeFamilies.duplicate')->middleware('permission:attribute_families,create_attribute_families');
    // ปุ่ม "ตั้งเป็นค่าเริ่มต้นให้ทุกกลุ่มสินค้า" แยกออกมาเป็นสิทธิ์ของตัวเอง
    // (attribute_families,assign_default_family) จาก edit_attribute_families
    // ทั่วไป — เพราะเป็น action ที่ทับ default family ของ "ทุก" กลุ่มสินค้าใน
    // ระบบพร้อมกันทีเดียว ต่างจากการแก้ไข attribute family ทีละตัวตามปกติ อยาก
    // ให้แยกสิทธิ์ทำ mass-overwrite นี้ออกจากสิทธิ์แก้ไขทั่วไปได้ (ดู migration
    // backfill_attribute_family_assign_default_permission ที่ copy สิทธิ์นี้ไป
    // ให้ทุก role ที่มี edit_attribute_families อยู่แล้วตอน deploy)
    // the products import's "แบบง่าย" (simple) mode family — one for the whole system, like the default-family buttons
    Route::post('attributeFamilies/{attributeFamily}/import-basic', [AttributeFamilyController::class, 'markImportBasic'])->name('attributeFamilies.markImportBasic')->middleware('permission:attribute_families,assign_default_family');
    Route::delete('attributeFamilies/{attributeFamily}/import-basic', [AttributeFamilyController::class, 'unmarkImportBasic'])->name('attributeFamilies.unmarkImportBasic')->middleware('permission:attribute_families,assign_default_family');
    Route::post('attributeFamilies/{attributeFamily}/set-default-for-all-groups', [AttributeFamilyController::class, 'setDefaultForAllGroups'])->name('attributeFamilies.setDefaultForAllGroups')->middleware('permission:attribute_families,assign_default_family');
    Route::post('attributeFamilies/{attributeFamily}/set-default-for-groups', [AttributeFamilyController::class, 'setDefaultForSelectedGroups'])->name('attributeFamilies.setDefaultForSelectedGroups')->middleware('permission:attribute_families,assign_default_family');
    Route::get('attributeFamilies/{attributeFamily}/product-groups-for-default-picker', [AttributeFamilyController::class, 'productGroupsForDefaultPicker'])->name('attributeFamilies.productGroupsForDefaultPicker')->middleware('permission:attribute_families,assign_default_family');
    // ปุ่ม "ยกเลิกตั้งตระกูลให้ทุกกลุ่มสินค้า" / "ยกเลิกให้บางกลุ่มสินค้า" — ทิศทาง
    // ตรงข้ามของสองเส้นด้านบน ใช้สิทธิ์ assign_default_family ตัวเดียวกัน เพราะ
    // เป็นความสามารถ mass-overwrite เดียวกัน (ดูคอมเมนต์ AttributeFamilyController::
    // unsetDefaultForAllGroups())
    Route::post('attributeFamilies/{attributeFamily}/unset-default-for-all-groups', [AttributeFamilyController::class, 'unsetDefaultForAllGroups'])->name('attributeFamilies.unsetDefaultForAllGroups')->middleware('permission:attribute_families,assign_default_family');
    Route::post('attributeFamilies/{attributeFamily}/unset-default-for-groups', [AttributeFamilyController::class, 'unsetDefaultForSelectedGroups'])->name('attributeFamilies.unsetDefaultForSelectedGroups')->middleware('permission:attribute_families,assign_default_family');
    Route::get('attributeFamilies/{attributeFamily}/product-groups-for-unassign-picker', [AttributeFamilyController::class, 'productGroupsForUnassignPicker'])->name('attributeFamilies.productGroupsForUnassignPicker')->middleware('permission:attribute_families,assign_default_family');
    Route::get('attributeFamilies/{attributeFamily}/product-groups-for-unassign-picker/ids', [AttributeFamilyController::class, 'productGroupsForUnassignPickerIds'])->name('attributeFamilies.productGroupsForUnassignPickerIds')->middleware('permission:attribute_families,assign_default_family');
    Route::get('attributeFamilies/{attributeFamily}/usage', [AttributeFamilyController::class, 'usage'])->name('attributeFamilies.usage')->middleware('permission:attribute_families,delete_attribute_families');
    Route::get('attributeFamilies/{attributeFamily}/template-preview', [AttributeFamilyController::class, 'templatePreview'])->name('attributeFamilies.templatePreview')->middleware('permission:attribute_families,edit_attribute_families');
    Route::delete('attributeFamilies/{attributeFamily}', [AttributeFamilyController::class, 'destroy'])->name('attributeFamilies.destroy')->middleware('permission:attribute_families,delete_attribute_families');
    Route::get('attributeFamilies/{attributeFamily}/history', [AttributeFamilyController::class, 'history'])->name('attributeFamilies.history')->middleware('permission:attribute_families,view_history');

    Route::get('categories/tree', [CategoryController::class, 'tree'])->name('categories.tree')->middleware('permission:categories,list_categories');
    Route::get('categories/search', [CategoryController::class, 'searchCategories'])->name('categories.search')->middleware('permission:categories,edit_categories');
    Route::get('marketplace-categories/{platform}/children', [CategoryController::class, 'marketplaceCategoryChildren'])->name('marketplaceCategories.children')->middleware('permission:categories,list_categories');
    Route::get('marketplace-categories/{platform}/path', [CategoryController::class, 'marketplaceCategoryPath'])->name('marketplaceCategories.path')->middleware('permission:categories,list_categories');
    Route::get('marketplace-categories/{platform}/search', [CategoryController::class, 'marketplaceCategorySearch'])->name('marketplaceCategories.search')->middleware('permission:categories,list_categories');
    Route::get('categories', [CategoryController::class, 'index'])->name('categories.index')->middleware('permission:categories,list_categories');
    Route::get('categories/create', [CategoryController::class, 'create'])->name('categories.create')->middleware('permission:categories,create_categories');
    Route::post('categories', [CategoryController::class, 'store'])->name('categories.store')->middleware('permission:categories,create_categories');
    Route::get('categories/{category}/edit', [CategoryController::class, 'edit'])->name('categories.edit')->middleware('permission:categories,edit_categories');
    Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update')->middleware('permission:categories,edit_categories');
    Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy')->middleware('permission:categories,delete_categories');
    Route::get('categories/{category}/history', [CategoryController::class, 'history'])->name('categories.history')->middleware('permission:categories,view_history');

    // Product Groups (กลุ่มสินค้า) — CRUD over the leaf level of the category
    // tree. `{category}` route-model-binds to Category; the controller 404s
    // any row that isn't a depth-3 node.
    // ตั้งค่าผูกตระกูลแอตทริบิวต์ตามกลุ่มสินค้า — สิทธิ์เดียวกับแท็บ "จัดการ" ของหน้าตระกูลแอตทริบิวต์
    Route::get('product-group-families', [ProductGroupFamilyController::class, 'index'])->name('productGroupFamilies.index')->middleware('permission:attribute_families,list_attribute_families');
    Route::get('product-group-families/export', [ProductGroupFamilyController::class, 'export'])->name('productGroupFamilies.export')->middleware('permission:attribute_families,list_attribute_families');
    Route::get('product-group-families/create', [ProductGroupFamilyController::class, 'create'])->name('productGroupFamilies.create')->middleware('permission:attribute_families,create_attribute_families');
    // ตารางงานแผนก: Lark-like grid views over the products, with a work status per product
    Route::get('work-grids', [WorkGridController::class, 'index'])->name('workGrids.index')->middleware('permission:work_grids,list_work_grids');
    Route::post('work-grids', [WorkGridController::class, 'store'])->name('workGrids.store')->middleware('permission:work_grids,create_work_grids');
    // Advanced permissions (per grid: the level it checks is the grid's own Can manage)
    Route::get('work-grids/product-groups', [WorkGridController::class, 'productGroups'])->name('workGrids.productGroups')->middleware('permission:work_grids,list_work_grids');
    Route::get('work-grids/family-groups', [WorkGridController::class, 'familyGroups'])->name('workGrids.familyGroups')->middleware('permission:work_grids,list_work_grids');
    Route::get('work-grids/permissions', [WorkGridController::class, 'permissions'])->name('workGrids.permissions')->middleware('permission:work_grids,list_work_grids');
    Route::get('work-grids/permissions/history', [WorkGridController::class, 'permissionsHistory'])->name('workGrids.permissionsHistory')->middleware('permission:work_grids,list_work_grids');
    // the tabs' order (before work-grids/{workGridView}: "order" isn't a grid)
    Route::put('work-grids/order', [WorkGridController::class, 'reorder'])->name('workGrids.reorder')->middleware('permission:work_grids,list_work_grids');
    Route::put('work-grids/permissions', [WorkGridController::class, 'savePermissions'])->name('workGrids.savePermissions')->middleware('permission:work_grids,list_work_grids');
    Route::put('work-grids/{workGridView}', [WorkGridController::class, 'update'])->name('workGrids.update')->middleware('permission:work_grids,list_work_grids');
    Route::put('work-grids/{workGridView}/columns', [WorkGridController::class, 'updateColumns'])->name('workGrids.columns')->middleware('permission:work_grids,list_work_grids');
    Route::get('work-grids/{workGridView}/filter-options/{attribute}', [WorkGridController::class, 'filterOptions'])->name('workGrids.filterOptions')->middleware('permission:work_grids,list_work_grids');
    Route::put('work-grids/{workGridView}/shown-columns', [WorkGridController::class, 'updateShownColumns'])->name('workGrids.shownColumns')->middleware('permission:work_grids,list_work_grids');
    Route::put('work-grids/{workGridView}/status', [WorkGridController::class, 'setStatus'])->name('workGrids.status')->middleware('permission:work_grids,list_work_grids');
    // E-Commerce grid "ส่งอัปเดต" — a real write to the marketplace; per-platform push permission checked per listing (EcommercePush)
    Route::post('work-grids/{workGridView}/push', [WorkGridController::class, 'push'])->name('workGrids.push')->middleware('permission:work_grids,list_work_grids');
    Route::get('work-grids/{workGridView}/push-jobs', [WorkGridController::class, 'pushJobs'])->name('workGrids.pushJobs')->middleware('permission:work_grids,list_work_grids');
    // สร้างสินค้าใหม่บนหน้าร้าน (OnlineProductCreateController) — a draft only; shop access + the platform's push permission checked there
    Route::get('online-products/new/options', [OnlineProductCreateController::class, 'options'])->name('onlineProducts.new.options')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::get('online-products/new/lookup', [OnlineProductCreateController::class, 'lookup'])->name('onlineProducts.new.lookup')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::get('online-products/new/suggest', [OnlineProductCreateController::class, 'suggest'])->name('onlineProducts.new.suggest')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::post('online-products/new', [OnlineProductCreateController::class, 'store'])->name('onlineProducts.new.store')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::get('online-products/new/{draft}/edit', [OnlineProductCreateController::class, 'edit'])->name('onlineProducts.new.edit')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::put('online-products/new/{draft}', [OnlineProductCreateController::class, 'update'])->name('onlineProducts.new.update')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::delete('online-products/new/{draft}', [OnlineProductCreateController::class, 'destroy'])->name('onlineProducts.new.destroy')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::post('online-products/new/{draft}/images', [OnlineProductCreateController::class, 'uploadImage'])->name('onlineProducts.new.uploadImage')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::post('online-products/new/{draft}/attributes', [OnlineProductCreateController::class, 'refreshAttributes'])->name('onlineProducts.new.refreshAttributes')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    // มาสเตอร์สินค้าออนไลน์ — the E-Commerce grid's product pages (OnlineProductController); edit / draft need the platform's push permission (checked there)
    Route::get('online-products/{listing}', [OnlineProductController::class, 'show'])->name('onlineProducts.show')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::get('online-products/{listing}/edit', [OnlineProductController::class, 'edit'])->name('onlineProducts.edit')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::put('online-products/{listing}', [OnlineProductController::class, 'update'])->name('onlineProducts.update')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::delete('online-products/{listing}/draft', [OnlineProductController::class, 'discardDraft'])->name('onlineProducts.discardDraft')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::put('online-products/{listing}/manage', [OnlineProductController::class, 'manage'])->name('onlineProducts.manage')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::post('online-products/{listing}/images', [OnlineProductController::class, 'uploadImage'])->name('onlineProducts.uploadImage')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::post('online-products/{listing}/refresh', [OnlineProductController::class, 'refresh'])->name('onlineProducts.refresh')->middleware('permission:work_grids,list_work_grids,marketplace,list_marketplace');
    Route::delete('work-grids/{workGridView}', [WorkGridController::class, 'destroy'])->name('workGrids.destroy')->middleware('permission:work_grids,delete_work_grids');
    Route::get('family-bindings/trace', [ProductCategoryTraceController::class, 'index'])->name('productCategoryTrace.index')->middleware('permission:products,list_products');
    Route::delete('family-bindings/trace/{product}/categories/{category}', [ProductCategoryTraceController::class, 'destroyLink'])->name('productCategoryTrace.destroyLink')->middleware('permission:products,edit_products');
    Route::get('family-bindings', [FamilyBindingController::class, 'index'])->name('familyBindings.index')->middleware('permission:attribute_families,list_attribute_families');
    Route::get('family-bindings/create', [FamilyBindingController::class, 'create'])->name('familyBindings.create')->middleware('permission:attribute_families,assign_default_family');
    Route::post('family-bindings', [FamilyBindingController::class, 'store'])->name('familyBindings.store')->middleware('permission:attribute_families,assign_default_family');
    Route::get('family-bindings/{category}/edit', [FamilyBindingController::class, 'edit'])->name('familyBindings.edit')->middleware('permission:attribute_families,assign_default_family');
    Route::put('family-bindings/{category}', [FamilyBindingController::class, 'update'])->name('familyBindings.update')->middleware('permission:attribute_families,assign_default_family');
    Route::delete('family-bindings/{category}', [FamilyBindingController::class, 'destroy'])->name('familyBindings.destroy')->middleware('permission:attribute_families,assign_default_family');

    Route::get('product-groups', [ProductGroupController::class, 'index'])->name('productGroups.index')->middleware('permission:product_groups,list_product_groups');
    Route::get('product-groups/create', [ProductGroupController::class, 'create'])->name('productGroups.create')->middleware('permission:product_groups,create_product_groups');
    Route::post('product-groups', [ProductGroupController::class, 'store'])->name('productGroups.store')->middleware('permission:product_groups,create_product_groups');
    Route::get('product-groups/{category}/edit', [ProductGroupController::class, 'edit'])->name('productGroups.edit')->middleware('permission:product_groups,edit_product_groups');
    Route::put('product-groups/{category}', [ProductGroupController::class, 'update'])->name('productGroups.update')->middleware('permission:product_groups,edit_product_groups');
    Route::delete('product-groups/{category}', [ProductGroupController::class, 'destroy'])->name('productGroups.destroy')->middleware('permission:product_groups,delete_product_groups');
    Route::get('product-groups/{category}/history', [ProductGroupController::class, 'history'])->name('productGroups.history')->middleware('permission:product_groups,view_history');

    // Subcategories (หมวดหมู่ย่อย) — depth-2 of the `categories` tree, its own
    // admin surface (see SubcategoryController). `{subcategory}` route-model-
    // binds to Category; the controller 404s any row that isn't exactly one
    // level below a real root. Own `subcategories.*` permissions, backfilled
    // from `categories.*` by backfill_subcategories_permissions.
    Route::get('subcategories', [SubcategoryController::class, 'index'])->name('subcategories.index')->middleware('permission:subcategories,list_subcategories');
    Route::get('subcategories/create', [SubcategoryController::class, 'create'])->name('subcategories.create')->middleware('permission:subcategories,create_subcategories');
    Route::post('subcategories', [SubcategoryController::class, 'store'])->name('subcategories.store')->middleware('permission:subcategories,create_subcategories');
    Route::get('subcategories/{subcategory}/edit', [SubcategoryController::class, 'edit'])->name('subcategories.edit')->middleware('permission:subcategories,edit_subcategories');
    Route::put('subcategories/{subcategory}', [SubcategoryController::class, 'update'])->name('subcategories.update')->middleware('permission:subcategories,edit_subcategories');
    Route::delete('subcategories/{subcategory}', [SubcategoryController::class, 'destroy'])->name('subcategories.destroy')->middleware('permission:subcategories,delete_subcategories');
    Route::get('subcategories/{subcategory}/history', [SubcategoryController::class, 'history'])->name('subcategories.history')->middleware('permission:subcategories,view_history');

    // "คะแนน" (Points) master — own `points` table (point_type + point_ratio),
    // own `points.*` permissions backfilled from `categories.*` by
    // backfill_points_permissions. `edit_points` covers every write.
    Route::get('points', [PointController::class, 'index'])->name('points.index')->middleware('permission:points,list_points');
    Route::get('points/create', [PointController::class, 'create'])->name('points.create')->middleware('permission:points,edit_points');
    Route::post('points', [PointController::class, 'store'])->name('points.store')->middleware('permission:points,edit_points');
    Route::get('points/{point}/edit', [PointController::class, 'edit'])->name('points.edit')->middleware('permission:points,edit_points');
    Route::put('points/{point}', [PointController::class, 'update'])->name('points.update')->middleware('permission:points,edit_points');
    Route::delete('points/{point}', [PointController::class, 'destroy'])->name('points.destroy')->middleware('permission:points,edit_points');

    // "กลุ่มคอมมิชชั่น" (Commission Groups) master — own `commission_groups`
    // table (code + group_id_1 + divisor_start/divisor_secondary + is_active
    // + remark), own `commission_groups.*` permissions backfilled from
    // `categories.*`. `edit_commission_groups` covers every write.
    Route::get('commission-groups', [CommissionGroupController::class, 'index'])->name('commissionGroups.index')->middleware('permission:commission_groups,list_commission_groups');
    Route::get('commission-groups/create', [CommissionGroupController::class, 'create'])->name('commissionGroups.create')->middleware('permission:commission_groups,edit_commission_groups');
    Route::post('commission-groups', [CommissionGroupController::class, 'store'])->name('commissionGroups.store')->middleware('permission:commission_groups,edit_commission_groups');
    Route::get('commission-groups/{commissionGroup}/edit', [CommissionGroupController::class, 'edit'])->name('commissionGroups.edit')->middleware('permission:commission_groups,edit_commission_groups');
    Route::put('commission-groups/{commissionGroup}', [CommissionGroupController::class, 'update'])->name('commissionGroups.update')->middleware('permission:commission_groups,edit_commission_groups');
    Route::delete('commission-groups/{commissionGroup}', [CommissionGroupController::class, 'destroy'])->name('commissionGroups.destroy')->middleware('permission:commission_groups,edit_commission_groups');

    // "ประเภทธุรกิจ" (Business Types) master — own `business_types` table
    // (name + description + status), own `business_types.*` permissions
    // backfilled from `categories.*`. `edit_business_types` covers every
    // write.
    Route::get('business-types', [BusinessTypeController::class, 'index'])->name('businessTypes.index')->middleware('permission:business_types,list_business_types');
    Route::get('business-types/create', [BusinessTypeController::class, 'create'])->name('businessTypes.create')->middleware('permission:business_types,edit_business_types');
    Route::post('business-types', [BusinessTypeController::class, 'store'])->name('businessTypes.store')->middleware('permission:business_types,edit_business_types');
    Route::get('business-types/{businessType}/edit', [BusinessTypeController::class, 'edit'])->name('businessTypes.edit')->middleware('permission:business_types,edit_business_types');
    Route::put('business-types/{businessType}', [BusinessTypeController::class, 'update'])->name('businessTypes.update')->middleware('permission:business_types,edit_business_types');
    Route::delete('business-types/{businessType}', [BusinessTypeController::class, 'destroy'])->name('businessTypes.destroy')->middleware('permission:business_types,edit_business_types');

    // "ประเภทสินค้า" (Product Types) master — own `product_types` table
    // (name + description + status), mirrors into the `producttype`
    // attribute's options via `master_source`. Own `product_types.*`
    // permissions backfilled from `categories.*`. `edit_product_types`
    // covers every write.
    Route::get('product-types', [ProductTypeController::class, 'index'])->name('productTypes.index')->middleware('permission:product_types,list_product_types');
    Route::get('product-types/create', [ProductTypeController::class, 'create'])->name('productTypes.create')->middleware('permission:product_types,edit_product_types');
    Route::post('product-types', [ProductTypeController::class, 'store'])->name('productTypes.store')->middleware('permission:product_types,edit_product_types');
    Route::get('product-types/{productType}/edit', [ProductTypeController::class, 'edit'])->name('productTypes.edit')->middleware('permission:product_types,edit_product_types');
    Route::put('product-types/{productType}', [ProductTypeController::class, 'update'])->name('productTypes.update')->middleware('permission:product_types,edit_product_types');
    Route::delete('product-types/{productType}', [ProductTypeController::class, 'destroy'])->name('productTypes.destroy')->middleware('permission:product_types,edit_product_types');

    Route::get('product-grades', [ProductGradeController::class, 'index'])->name('productGrades.index')->middleware('permission:product_grades,list_product_grades');
    Route::get('product-grades/create', [ProductGradeController::class, 'create'])->name('productGrades.create')->middleware('permission:product_grades,edit_product_grades');
    Route::post('product-grades', [ProductGradeController::class, 'store'])->name('productGrades.store')->middleware('permission:product_grades,edit_product_grades');
    Route::get('product-grades/{productGrade}/edit', [ProductGradeController::class, 'edit'])->name('productGrades.edit')->middleware('permission:product_grades,edit_product_grades');
    Route::put('product-grades/{productGrade}', [ProductGradeController::class, 'update'])->name('productGrades.update')->middleware('permission:product_grades,edit_product_grades');
    Route::delete('product-grades/{productGrade}', [ProductGradeController::class, 'destroy'])->name('productGrades.destroy')->middleware('permission:product_grades,edit_product_grades');

    // "วัตถุดิบ" (Raw Materials / RM) master — ไม่ใช่สินค้าแบบใหม่ แค่หน้าจอ
    // ติ๊ก/เลือกว่าสินค้าที่มีอยู่แล้วตัวไหนใช้เป็นวัตถุดิบได้บ้าง
    // (products.is_raw_material) ไม่มี edit เพราะไม่มีอะไรให้แก้ นอกจาก
    // เพิ่ม (store) / เอาออก (destroy) ดู RawMaterialController
    Route::get('raw-materials', [RawMaterialController::class, 'index'])->name('rawMaterials.index')->middleware('permission:raw_materials,list_raw_materials');
    Route::post('raw-materials', [RawMaterialController::class, 'store'])->name('rawMaterials.store')->middleware('permission:raw_materials,edit_raw_materials');
    Route::delete('raw-materials/{product}', [RawMaterialController::class, 'destroy'])->name('rawMaterials.destroy')->middleware('permission:raw_materials,edit_raw_materials');

    // "BOM" (Bill of Materials) master — แทนที่ placeholder stub เดิม (เอาบรรทัด
    // 'bom' ออกจากกลุ่ม $stub ด้านล่างแล้ว) สร้างโดยเลือก SKU สินค้าที่มีอยู่แล้ว
    // แล้วค่อยเพิ่มรายการวัตถุดิบ (จำกัดแค่สินค้าที่อยู่ในลิสต์ราวัตถุดิบด้านบน)
    // จากหน้าแก้ไข ดู BomController
    Route::get('bom', [BomController::class, 'index'])->name('bom.index')->middleware('permission:bom,list_bom');
    Route::get('bom/create', [BomController::class, 'create'])->name('bom.create')->middleware('permission:bom,edit_bom');
    Route::post('bom', [BomController::class, 'store'])->name('bom.store')->middleware('permission:bom,edit_bom');
    Route::get('bom/{bom}/edit', [BomController::class, 'edit'])->name('bom.edit')->middleware('permission:bom,edit_bom');
    Route::put('bom/{bom}', [BomController::class, 'update'])->name('bom.update')->middleware('permission:bom,edit_bom');
    Route::delete('bom/{bom}', [BomController::class, 'destroy'])->name('bom.destroy')->middleware('permission:bom,edit_bom');

    // "เวนเดอร์" (Vendors) master — own `vendors` table, own `vendors.*`
    // permissions backfilled from `categories.*`. `edit_vendors` covers
    // every write.
    Route::get('vendors', [VendorController::class, 'index'])->name('vendors.index')->middleware('permission:vendors,list_vendors');
    Route::get('vendors/create', [VendorController::class, 'create'])->name('vendors.create')->middleware('permission:vendors,edit_vendors');
    Route::post('vendors', [VendorController::class, 'store'])->name('vendors.store')->middleware('permission:vendors,edit_vendors');
    Route::get('vendors/{vendor}/edit', [VendorController::class, 'edit'])->name('vendors.edit')->middleware('permission:vendors,edit_vendors');
    Route::get('vendors/{vendor}/history', [VendorController::class, 'history'])->name('vendors.history')->middleware('permission:vendors,view_history');
    Route::put('vendors/{vendor}', [VendorController::class, 'update'])->name('vendors.update')->middleware('permission:vendors,edit_vendors');
    Route::delete('vendors/{vendor}', [VendorController::class, 'destroy'])->name('vendors.destroy')->middleware('permission:vendors,edit_vendors');

    // "งานตั้งค่าข้อมูลด้านเวนเดอร์" — the code lists of the vendor form (VendorLookupController)
    Route::get('vendor-payment-types', [VendorPaymentTypeController::class, 'index'])->name('vendorPaymentTypes.index')->middleware('permission:vendor_payment_types,list_vendor_payment_types');
    Route::get('vendor-payment-types/create', [VendorPaymentTypeController::class, 'create'])->name('vendorPaymentTypes.create')->middleware('permission:vendor_payment_types,edit_vendor_payment_types');
    Route::post('vendor-payment-types', [VendorPaymentTypeController::class, 'store'])->name('vendorPaymentTypes.store')->middleware('permission:vendor_payment_types,edit_vendor_payment_types');
    Route::get('vendor-payment-types/{id}/edit', [VendorPaymentTypeController::class, 'edit'])->whereNumber('id')->name('vendorPaymentTypes.edit')->middleware('permission:vendor_payment_types,edit_vendor_payment_types');
    Route::put('vendor-payment-types/{id}', [VendorPaymentTypeController::class, 'update'])->whereNumber('id')->name('vendorPaymentTypes.update')->middleware('permission:vendor_payment_types,edit_vendor_payment_types');
    Route::delete('vendor-payment-types/{id}', [VendorPaymentTypeController::class, 'destroy'])->whereNumber('id')->name('vendorPaymentTypes.destroy')->middleware('permission:vendor_payment_types,edit_vendor_payment_types');
    Route::get('vendor-business-types', [VendorBusinessTypeController::class, 'index'])->name('vendorBusinessTypes.index')->middleware('permission:vendor_business_types,list_vendor_business_types');
    Route::get('vendor-business-types/create', [VendorBusinessTypeController::class, 'create'])->name('vendorBusinessTypes.create')->middleware('permission:vendor_business_types,edit_vendor_business_types');
    Route::post('vendor-business-types', [VendorBusinessTypeController::class, 'store'])->name('vendorBusinessTypes.store')->middleware('permission:vendor_business_types,edit_vendor_business_types');
    Route::get('vendor-business-types/{id}/edit', [VendorBusinessTypeController::class, 'edit'])->whereNumber('id')->name('vendorBusinessTypes.edit')->middleware('permission:vendor_business_types,edit_vendor_business_types');
    Route::put('vendor-business-types/{id}', [VendorBusinessTypeController::class, 'update'])->whereNumber('id')->name('vendorBusinessTypes.update')->middleware('permission:vendor_business_types,edit_vendor_business_types');
    Route::delete('vendor-business-types/{id}', [VendorBusinessTypeController::class, 'destroy'])->whereNumber('id')->name('vendorBusinessTypes.destroy')->middleware('permission:vendor_business_types,edit_vendor_business_types');

    // "สกุลเงิน" (Currencies) master — the existing `currencies` table
    // (already used by Channels' currency picker and Vendor's main-currency
    // field), own `currencies.*` permissions backfilled from `categories.*`.
    // `edit_currencies` covers every write.
    Route::get('currencies', [CurrencyController::class, 'index'])->name('currencies.index')->middleware('permission:currencies,list_currencies');
    Route::get('currencies/create', [CurrencyController::class, 'create'])->name('currencies.create')->middleware('permission:currencies,edit_currencies');
    Route::post('currencies', [CurrencyController::class, 'store'])->name('currencies.store')->middleware('permission:currencies,edit_currencies');
    Route::get('currencies/{currency}/edit', [CurrencyController::class, 'edit'])->name('currencies.edit')->middleware('permission:currencies,edit_currencies');
    Route::put('currencies/{currency}', [CurrencyController::class, 'update'])->name('currencies.update')->middleware('permission:currencies,edit_currencies');
    Route::delete('currencies/{currency}', [CurrencyController::class, 'destroy'])->name('currencies.destroy')->middleware('permission:currencies,edit_currencies');
    Route::get('categories/marketplace-sync', [CategoryController::class, 'marketplaceSync'])->name('categories.marketplaceSync')->middleware('permission:categories,edit_categories');
    Route::post('categories/sync-lazada', [CategoryController::class, 'syncLazadaCategories'])->name('categories.syncLazada')->middleware('permission:marketplace_lazada,edit_category_mapping_lazada');
    Route::post('categories/sync-shopee', [CategoryController::class, 'syncShopeeCategories'])->name('categories.syncShopee')->middleware('permission:marketplace_shopee,edit_category_mapping_shopee');
    Route::post('categories/sync-tiktok', [CategoryController::class, 'syncTikTokCategories'])->name('categories.syncTiktok')->middleware('permission:marketplace_tiktok,edit_category_mapping_tiktok');
    Route::get('categories/search-lazada', [CategoryController::class, 'searchLazadaCategories'])->name('categories.searchLazada')->middleware('permission:marketplace_lazada,edit_category_mapping_lazada');
    Route::get('categories/{category}/products', [CategoryController::class, 'categoryProducts'])->name('categories.products')->middleware('permission:categories,edit_categories');
    Route::get('categories/lazada-mapping', [CategoryController::class, 'lazadaMapping'])->name('categories.lazadaMapping')->middleware('permission:marketplace_lazada,edit_category_mapping_lazada');
    Route::post('categories/lazada-mapping', [CategoryController::class, 'bulkMapLazada'])->name('categories.bulkMapLazada')->middleware('permission:marketplace_lazada,edit_category_mapping_lazada');
    // ปุ่ม "ล้าง Category Mapping" ในหน้า lazada-products.tsx's Object Page —
    // รับ product_id แทน category_id ตรงๆ (ดู CategoryController::
    // clearProductMarketplaceCategory()'s docblock ว่าทำไมถึงต้องแยกจาก
    // bulkMapLazada() ด้านบน)
    Route::post('categories/lazada-mapping/clear-for-product', [CategoryController::class, 'clearProductLazadaMapping'])->name('categories.lazadaMapping.clearForProduct')->middleware('permission:marketplace_lazada,edit_category_mapping_lazada');
    // action ฝั่งแบรนด์ที่ฝังอยู่ในหน้าเดียวกัน (ดู docblock ของ
    // BrandController::lazadaBrandsList()) — เช็คสิทธิ์ด้วย brands,edit_brands
    // แทนที่จะเป็น categories,edit_categories เพราะมันอ่าน/เขียนข้อมูลแบรนด์
    // แม้ว่าจะถูกเรียกจากตาราง categories/lazada-mapping.tsx ก็ตาม ไม่ได้ผูกกับ
    // category (ต่างจากของ Shopee) — แคตตาล็อกแบรนด์ของ Lazada ไม่มีมิติเรื่อง
    // category เลย เลยไม่มี {lazadaCategoryId} ใน path นี้
    Route::get('categories/lazada-mapping/lazada-brands', [BrandController::class, 'lazadaBrandsList'])->name('categories.lazadaMapping.lazadaBrands')->middleware('permission:marketplace_lazada,edit_brand_mapping_lazada');
    // แนวคิดเดียวกัน แต่เป็นฝั่ง attribute แทนฝั่งแบรนด์ — ดู docblock ของ
    // LazadaAttributeMappingController สำหรับสอง route นี้ schema attribute
    // ของ Lazada ผูกกับ category จริงๆ (/category/attributes/get) คู่ route นี้
    // เลยมีรูปแบบเหมือนกับ {shopeeCategoryId} ของ Shopee เป๊ะๆ
    Route::post('categories/lazada-mapping/sync-attributes', [LazadaAttributeMappingController::class, 'syncLazadaAttributesForCategory'])->name('categories.lazadaMapping.syncAttributes')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::get('categories/{lazadaCategoryId}/lazada-attributes', [LazadaAttributeMappingController::class, 'lazadaAttributesForCategory'])->name('categories.lazadaAttributesForCategory')->middleware('permission:marketplace_lazada,edit_attribute_mapping_lazada');
    Route::get('categories/search-shopee', [CategoryController::class, 'searchShopeeCategories'])->name('categories.searchShopee')->middleware('permission:marketplace_shopee,edit_category_mapping_shopee');
    Route::get('categories/shopee-mapping', [CategoryController::class, 'shopeeMapping'])->name('categories.shopeeMapping')->middleware('permission:marketplace_shopee,edit_category_mapping_shopee');
    Route::post('categories/shopee-mapping', [CategoryController::class, 'bulkMapShopee'])->name('categories.bulkMapShopee')->middleware('permission:marketplace_shopee,edit_category_mapping_shopee');
    // เหมือนกับ categories.lazadaMapping.clearForProduct ด้านบน แต่ใช้กับ Shopee
    Route::post('categories/shopee-mapping/clear-for-product', [CategoryController::class, 'clearProductShopeeMapping'])->name('categories.shopeeMapping.clearForProduct')->middleware('permission:marketplace_shopee,edit_category_mapping_shopee');
    // action ฝั่งแบรนด์ที่ฝังอยู่ในหน้าเดียวกัน (ดู docblock ของ BrandController
    // สำหรับสอง route นี้) — เช็คสิทธิ์ด้วย brands,edit_brands แทนที่จะเป็น
    // categories,edit_categories เพราะมันอ่าน/เขียนข้อมูลแบรนด์ แม้ว่าจะถูกเรียก
    // จากตาราง categories/shopee-mapping.tsx ก็ตาม
    Route::post('categories/shopee-mapping/sync-brands', [BrandController::class, 'syncShopeeBrandsForCategory'])->name('categories.shopeeMapping.syncBrands')->middleware('permission:marketplace_shopee,edit_brand_mapping_shopee');
    Route::get('categories/{shopeeCategoryId}/shopee-brands', [BrandController::class, 'shopeeBrandsForCategory'])->name('categories.shopeeBrandsForCategory')->middleware('permission:marketplace_shopee,edit_brand_mapping_shopee');
    // แนวคิดเดียวกัน แต่เป็นฝั่ง attribute แทนฝั่งแบรนด์ — ดู docblock ของ
    // ShopeeAttributeMappingController สำหรับสอง route นี้
    Route::post('categories/shopee-mapping/sync-attributes', [ShopeeAttributeMappingController::class, 'syncShopeeAttributesForCategory'])->name('categories.shopeeMapping.syncAttributes')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::get('categories/{shopeeCategoryId}/shopee-attributes', [ShopeeAttributeMappingController::class, 'shopeeAttributesForCategory'])->name('categories.shopeeAttributesForCategory')->middleware('permission:marketplace_shopee,edit_attribute_mapping_shopee');
    Route::get('categories/search-tiktok', [CategoryController::class, 'searchTikTokCategories'])->name('categories.searchTiktok')->middleware('permission:marketplace_tiktok,edit_category_mapping_tiktok');
    Route::get('categories/tiktok-mapping', [CategoryController::class, 'tiktokMapping'])->name('categories.tiktokMapping')->middleware('permission:marketplace_tiktok,edit_category_mapping_tiktok');
    Route::post('categories/tiktok-mapping', [CategoryController::class, 'bulkMapTiktok'])->name('categories.bulkMapTiktok')->middleware('permission:marketplace_tiktok,edit_category_mapping_tiktok');
    // เหมือนกับ categories.lazadaMapping.clearForProduct ด้านบน แต่ใช้กับ TikTok
    Route::post('categories/tiktok-mapping/clear-for-product', [CategoryController::class, 'clearProductTiktokMapping'])->name('categories.tiktokMapping.clearForProduct')->middleware('permission:marketplace_tiktok,edit_category_mapping_tiktok');
    // action ฝั่งแบรนด์ที่ฝังอยู่ในหน้าเดียวกัน (ดู docblock ของ
    // BrandController::tiktokBrandsList()) — ไม่ได้ผูกกับ category
    // (เหมือนของ Lazada/WooCommerce ต่างจากของ Shopee) เลยไม่มี
    // {tiktokCategoryId} ใน path นี้
    Route::get('categories/tiktok-mapping/tiktok-brands', [BrandController::class, 'tiktokBrandsList'])->name('categories.tiktokMapping.tiktokBrands')->middleware('permission:marketplace_tiktok,edit_brand_mapping_tiktok');
    // ส่วนที่เทียบเท่าฝั่ง attribute — endpoint Get Attributes ของ TikTok
    // ผูกกับ category จริงๆ (เรียกทีละ category_id) คู่ route นี้เลยมีรูปแบบ
    // เหมือนกับ {xCategoryId} ของ Shopee/Lazada
    Route::post('categories/tiktok-mapping/sync-attributes', [TikTokAttributeMappingController::class, 'syncTikTokAttributesForCategory'])->name('categories.tiktokMapping.syncAttributes')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::get('categories/{tiktokCategoryId}/tiktok-attributes', [TikTokAttributeMappingController::class, 'tiktokAttributesForCategory'])->name('categories.tiktokAttributesForCategory')->middleware('permission:marketplace_tiktok,edit_attribute_mapping_tiktok');
    Route::post('categories/sync-woocommerce', [CategoryController::class, 'syncWoocommerceCategories'])->name('categories.syncWoocommerce')->middleware('permission:marketplace_woocommerce,edit_category_mapping_woocommerce');
    Route::get('categories/search-woocommerce', [CategoryController::class, 'searchWoocommerceCategories'])->name('categories.searchWoocommerce')->middleware('permission:marketplace_woocommerce,edit_category_mapping_woocommerce');
    Route::get('categories/woocommerce-mapping', [CategoryController::class, 'woocommerceMapping'])->name('categories.woocommerceMapping')->middleware('permission:marketplace_woocommerce,edit_category_mapping_woocommerce');
    Route::post('categories/woocommerce-mapping', [CategoryController::class, 'bulkMapWoocommerce'])->name('categories.bulkMapWoocommerce')->middleware('permission:marketplace_woocommerce,edit_category_mapping_woocommerce');
    // action ฝั่งแบรนด์ที่ฝังอยู่ในหน้าเดียวกัน (ดู docblock ของ
    // BrandController::woocommerceBrandsList()) — ไม่ได้ผูกกับ category
    // เหตุผลเดียวกับของ Lazada/TikTok ด้านบน
    Route::get('categories/woocommerce-mapping/woocommerce-brands', [BrandController::class, 'woocommerceBrandsList'])->name('categories.woocommerceMapping.woocommerceBrands')->middleware('permission:marketplace_woocommerce,edit_brand_mapping_woocommerce');
    Route::get('categories/export-woocommerce', [CategoryController::class, 'exportWoocommerceCategories'])->name('categories.exportWoocommerce')->middleware('permission:marketplace_woocommerce,edit_category_mapping_woocommerce');
    Route::post('categories/import-woocommerce', [CategoryController::class, 'importFromWoocommerce'])->name('categories.importWoocommerce')->middleware('permission:marketplace_woocommerce,edit_category_mapping_woocommerce');

    Route::get('categoryFields', [CategoryFieldController::class, 'index'])->name('categoryFields.index')->middleware('permission:category_fields,list_category_fields');
    Route::get('categoryFields/create', [CategoryFieldController::class, 'create'])->name('categoryFields.create')->middleware('permission:category_fields,create_category_fields');
    Route::post('categoryFields', [CategoryFieldController::class, 'store'])->name('categoryFields.store')->middleware('permission:category_fields,create_category_fields');
    Route::get('categoryFields/{categoryField}/edit', [CategoryFieldController::class, 'edit'])->name('categoryFields.edit')->middleware('permission:category_fields,edit_category_fields');
    Route::put('categoryFields/{categoryField}', [CategoryFieldController::class, 'update'])->name('categoryFields.update')->middleware('permission:category_fields,edit_category_fields');
    Route::delete('categoryFields/{categoryField}', [CategoryFieldController::class, 'destroy'])->name('categoryFields.destroy')->middleware('permission:category_fields,delete_category_fields');
    Route::get('categoryFields/{categoryField}/history', [CategoryFieldController::class, 'history'])->name('categoryFields.history')->middleware('permission:category_fields,view_history');

    Route::get('channels', [ChannelController::class, 'index'])->name('channels.index')->middleware('permission:channels,list_channels');
    Route::get('channels/create', [ChannelController::class, 'create'])->name('channels.create')->middleware('permission:channels,create_channels');
    Route::post('channels', [ChannelController::class, 'store'])->name('channels.store')->middleware('permission:channels,create_channels');
    Route::get('channels/{channel}/edit', [ChannelController::class, 'edit'])->name('channels.edit')->middleware('permission:channels,edit_channels');
    Route::put('channels/{channel}', [ChannelController::class, 'update'])->name('channels.update')->middleware('permission:channels,edit_channels');
    Route::delete('channels/{channel}', [ChannelController::class, 'destroy'])->name('channels.destroy')->middleware('permission:channels,delete_channels');
    Route::get('channels/{channel}/history', [ChannelController::class, 'history'])->name('channels.history')->middleware('permission:channels,view_history');

    Route::get('sales-platforms', [SalesPlatformController::class, 'index'])->name('salesPlatforms.index')->middleware('permission:sales_platforms,list_sales_platforms');
    Route::get('sales-platforms/api-usage', [SalesPlatformController::class, 'apiUsage'])->name('salesPlatforms.apiUsage')->middleware('permission:sales_platforms,list_sales_platforms');
    Route::post('sales-platforms', [SalesPlatformController::class, 'storePlatform'])->name('salesPlatforms.store')->middleware('permission:sales_platforms,create_sales_platforms');
    Route::put('sales-platforms/{salesPlatform}', [SalesPlatformController::class, 'updatePlatform'])->name('salesPlatforms.update')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::delete('sales-platforms/{salesPlatform}', [SalesPlatformController::class, 'destroyPlatform'])->name('salesPlatforms.destroy')->middleware('permission:sales_platforms,delete_sales_platforms');
    Route::post('sales-platforms/sync-lazada', [SalesPlatformController::class, 'syncLazadaShops'])->name('salesPlatforms.syncLazada')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::post('sales-platforms/sync-shopee', [SalesPlatformController::class, 'syncShopeeShops'])->name('salesPlatforms.syncShopee')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::post('sales-platforms/sync-tiktok', [SalesPlatformController::class, 'syncTikTokShops'])->name('salesPlatforms.syncTikTok')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::post('sales-platforms/sync-live-status', [SalesPlatformController::class, 'syncLiveStatus'])->name('salesPlatforms.syncLiveStatus')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::post('sales-platforms/shops/{shop}/sync-live-status', [SalesPlatformController::class, 'syncShopLiveStatus'])->name('salesPlatforms.syncShopLiveStatus')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::post('sales-platforms/{salesPlatform}/shops', [SalesPlatformController::class, 'storeShop'])->name('salesPlatforms.shops.store')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::put('sales-platforms/shops/{shop}', [SalesPlatformController::class, 'updateShop'])->name('salesPlatforms.shops.update')->middleware('permission:sales_platforms,edit_sales_platforms');
    Route::delete('sales-platforms/shops/{shop}', [SalesPlatformController::class, 'destroyShop'])->name('salesPlatforms.shops.destroy')->middleware('permission:sales_platforms,edit_sales_platforms');

    // ── มาสเตอร์ > มาร์เก็ตเพลส > {แพลตฟอร์ม} ────────────────────────────
    // เดิมทั้ง 4 แพลตฟอร์มแชร์สิทธิ์เดียวกัน (products,list_products) ทั้งที่
    // ไม่เกี่ยวกับ Products โดยตรง — แยกเป็นสิทธิ์ของตัวเองต่อแพลตฟอร์มแทน
    // (marketplace_shopee/lazada/tiktok/woocommerce) เพื่อให้กำหนด role ที่เห็น
    // แค่บาง platform ได้ (เช่น ทีมดูแล Shopee อย่างเดียว ไม่ต้องเห็นเมนู Lazada)
    // — คุมทั้งหน้า hub (มาสเตอร์ > มาร์เก็ตเพลส > {แพลตฟอร์ม}) และหน้าตั้งค่า
    // การเชื่อมต่อ (marketplace/connect/{platform}) ที่ hub นั้นลิงก์ไป ส่วนการ์ด
    // "จับคู่หมวดหมู่"/"จับคู่ข้อมูลส่ง" ในหน้า hub ยังคุมด้วยสิทธิ์ของตัวเองแยก
    // ต่างหากเหมือนเดิม (categories,edit_categories / attributes,edit_attributes)
    // ไม่ผูกกับสิทธิ์ใหม่นี้ — ดู migration backfill_marketplace_platform_permissions
    // ที่ให้สิทธิ์นี้ย้อนหลังกับทุก role ที่เคยมี products,list_products มาก่อน
    // (รักษาสิทธิ์เข้าถึงเดิมไว้ ไม่ให้ใครหลุดออกจากเมนูที่เคยเห็นอยู่แล้ว) แล้ว
    // รัน `php artisan permissions:sync` เพื่อขึ้นทะเบียนสิทธิ์ใหม่นี้ในหน้า Roles
    // (auto-generate จาก route scan — ดู PermissionCatalog) ให้ Administrator ด้วย
    // ตั้งค่าการเชื่อมต่อ — หน้าเดียวทุกแพลตฟอร์ม; สิทธิ์ต่อแพลตฟอร์ม (marketplace_{platform},
    // list_marketplace_{platform}) เช็คใน controller เอง (เห็นเฉพาะ platform ที่มีสิทธิ์ และเฉพาะร้านที่ role เข้าถึงได้)
    Route::get('marketplace/connect', [SalesPlatformController::class, 'connectionSettings'])->name('marketplace.connect');

    foreach (['shopee', 'lazada', 'tiktok', 'woocommerce'] as $platform) {
        Route::middleware("permission:marketplace_{$platform},list_marketplace_{$platform}")->group(function () use ($platform) {
            // เดิมเป็นหน้าตั้งค่าแยกต่อแพลตฟอร์ม — ตอนนี้รวมเป็นหน้าเดียว (marketplace/connect
            // ด้านล่าง กรอง platform ข้างใน) URL เดิม redirect ไปพร้อม ?platform= กัน bookmark เก่า 404
            Route::redirect("marketplace/connect/{$platform}", "/catalog/marketplace/connect?platform={$platform}")
                ->name("marketplace.connect.{$platform}");

            // เดิมเป็นหน้า hub ต่อแพลตฟอร์ม (platform-hub.tsx — ลบแล้ว) ตอนนี้ มาสเตอร์ > มาร์เก็ตเพลส
            // เป็นเมนูเดียว (/catalog/marketplace) — URL เดิมพาไป Marketplace Product Master ที่กรอง
            // แพลตฟอร์มนี้ไว้แทน เพื่อไม่ให้ bookmark/ลิงก์เก่าเจอ 404
            Route::redirect("marketplace/{$platform}", "/catalog/marketplace/product-master?platform={$platform}")
                ->name("marketplace.hub.{$platform}");
        });
    }

    // "category" (รวม brand-mapping กลับเข้าไปแล้วเหมือนเดิม) reached straight
    // from the sidebar at its real URL (/catalog/categories/{platform}-mapping),
    // and "push" (แมปฟิวส่งข้อมูล) now reaches its own real attribute-mapping page
    // at /catalog/marketplace/{platform}/attribute-mapping — neither lives under
    // this foreach; each keeps its own existing permission (see their route
    // definitions above).
});
