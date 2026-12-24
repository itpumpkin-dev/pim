<?php

namespace App\Http\Controllers\Catalog;

use App\Events\ProductDataChanged;
use App\Http\Controllers\Concerns\HasVersionHistory;
use App\Http\Controllers\Controller;
use App\Jobs\AutoTranslateProductValueJob;
use App\Jobs\BuildImportSampleDataJob;
use App\Jobs\QuickExportProductsJob;
use App\Jobs\SyncProductToMarketplaceJob;
use App\Models\AssociationType;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeGroup;
use App\Models\AttributeOption;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Channel;
use App\Models\FamilyAttribute;
use App\Models\JobTracker;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaCategoryAttribute;
use App\Models\Locale;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\ProductAssociation;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\ProductValue;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeAttribute;
use App\Models\ShopeeAttributeMapping;
use App\Models\ShopeeCategoryAttribute;
use App\Models\TikTokAttribute;
use App\Models\TikTokAttributeMapping;
use App\Models\TikTokCategoryAttribute;
use App\Models\User;
use App\Models\WooCommerceAttribute;
use App\Models\WooCommerceAttributeMapping;
use App\Services\AppNotifier;
use App\Services\Catalog\AttributeAccessPolicy;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\Catalog\EffectiveFamilyAttributeResolver;
use App\Services\Catalog\ListingFieldComparison;
use App\Services\Catalog\LocaleFallback;
use App\Services\Catalog\MasterAttributeOptionSync;
use App\Services\Catalog\ProductCategoryLinker;
use App\Services\Catalog\ProductNameColumn;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Catalog\WorkGridColumnQuery;
use App\Services\CodeGenerator;
use App\Services\GridManager;
use App\Services\ImportExport\Importers\ProductRowImporter;
use App\Services\Lazada\LazadaProductSyncService;
use App\Services\Marketplace\Listings\ProductMatchStatus;
use App\Services\Marketplace\MarketplaceSyncDispatcher;
use App\Services\Marketplace\MarketplaceSyncGate;
use App\Services\Shopee\ShopeeProductSyncService;
use App\Services\TikTok\TikTokProductSyncService;
use App\Services\WooCommerce\WooCommerceProductSyncService;
use App\Services\WooCommerce\WooCommerceSiteContext;
use App\Services\WordPress\TranslatePressTranslationSyncService;
use App\Services\WordPress\WordPressDatabase;
use App\Services\WordPress\WordPressTunnel;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    use HasVersionHistory;

    /** page sizes offered by the missing-translations report (the 2nd is the default) */
    private const MISSING_TRANSLATIONS_PER_PAGE = [25, 50, 100, 250];

    // ตั้งให้ตรงกับเพดาน main_images ของ TikTok เอง (9 รูป แต่ 1 ช่องถือเป็นรูป
    // "main" โดยปริยายในหน้า UI ของ marketplace ส่วนใหญ่) — บังคับตรงนี้ตั้งแต่
    // ขั้นตอนอัปโหลดของ PIM เอง เพื่อให้เห็นข้อจำกัดตั้งแต่ตอนแก้ไข แทนที่จะไป
    // เจอทีหลังตอน push ไป marketplace แล้วพัง
    private const MAX_GALLERY_IMAGES = 8;

    // ข้อกำหนดรูปของ marketplace (รวมถึง Create Product API ของ TikTok) กำหนด
    // ขั้นต่ำไว้ที่ 300x300px — บังคับตรงนี้ด้วยเหตุผลเดียวกับ MAX_GALLERY_IMAGES
    // ด้านบน
    private const MIN_IMAGE_DIMENSION = 300;

    // attribute type `video` เก็บได้หลายไฟล์แบบเดียวกับ gallery แล้ว (array JSON
    // ใน product_values.value เดียวกัน — ดู deleteRemovedAttributeFiles()) แต่
    // ไฟล์นึงใหญ่ได้ถึง 100MB (ดู mimes:mp4/max:102400 ด้านล่าง) เพดานเลยตั้งไว้
    // ต่ำกว่า MAX_GALLERY_IMAGES มาก กัน storage บวมและอัปโหลดนานเกินไป —
    // marketplace sync (ResolvesProductAttributeValues::attributeValue()) ใช้
    // แค่ไฟล์แรกอยู่แล้วเพราะทุกแพลตฟอร์มรับวิดีโอต่อสินค้าได้ตัวเดียว
    private const MAX_VIDEO_COUNT = 3;

    // Attribute ที่ผูกกับ Master หมวดหมู่/หมวดหมู่ย่อย/กลุ่มสินค้าโดยตรง (options
    // mirror ต้นไม้ categories มาเป๊ะๆ ผ่าน categories.code — ดู
    // ProductCategoryLinker) ไม่ได้ผูกกับ attribute_family ไหนเลย (ดู
    // buildProductFormProps()) เลยต้องแยกเป็น panel ของตัวเองที่มุมขวาแทนที่จะ
    // ปนไปกับ groupsData ทั่วไป — ไม่มี 'pcatid' เพราะมันซ้ำกับ 'pcatname' ที่
    // ระดับเดียวกัน (ดู ProductCategoryLinker::LEGACY_CODE_LEVELS) และ 'pcatname'
    // คือตัวที่ระบบอื่น (WooCommerceConverter ฯลฯ) ใช้จริง
    private const MASTER_CATEGORY_ATTRIBUTE_CODES = ['pcatname', 'psubcatname', 'productgroupname'];

    // แพลตฟอร์มที่ปุ่มแก้ไขในหน้า Products Mapping ของตัวเอง (resources/js/
    // pages/catalog/marketplace/{platform}-products.tsx — รวม WooCommerce
    // ด้วย แม้จะไม่มีหน้า Object Page แบบเต็มเหมือน 3 ตัวแรกก็ตาม เพราะปุ่ม
    // แก้ไขที่ตารางรายการยังส่ง ?platform=woocommerce มาเหมือนกัน) ส่ง
    // ?platform= มาให้ edit() — ใช้ตรวจสอบค่านี้ทั้งใน buildProductFormProps()
    // (platformContext/platform_field_mapping สำหรับ chip "Mapped to..." บน
    // ฟอร์ม) และตอน redirect กลับมาหลัง save (ต้องส่งค่านี้กลับไปด้วย ไม่งั้น
    // chip จะหายไปเงียบๆ ทุกครั้งที่กด Save — ดู update())
    private const VALID_PLATFORM_CONTEXTS = ['shopee', 'lazada', 'tiktok', 'woocommerce'];

    // Attribute code ของแอตทริบิวต์ "Product Type" (Customer Brand / Hand
    // Tools / ... — ดู ProductTypeController) ที่ผูก master_source =
    // 'product_types' ไว้แล้ว (ดู migration bind_product_type_to_attribute)
    // คนละตัวกับ $validated['type'] (Simple/Configurable) ของสินค้าเอง — ชื่อ
    // ชนกันโดยบังเอิญเพราะเป็น attribute เดิมของระบบ ไม่ได้ผูก attribute_family
    // ไหนแบบตายตัว (family "General Chemical Products" ผูกไว้เป็นตัวอย่างเดิม
    // สำหรับสินค้าเคมีเท่านั้น) เลยแยกเป็น panel/field ของตัวเอง เหมือนกับ
    // MASTER_CATEGORY_ATTRIBUTE_CODES ด้านบน แทนที่จะปนไปกับ groupsData ทั่วไป —
    // ดู buildProductFormProps()
    private const PRODUCT_TYPE_ATTRIBUTE_CODE = 'producttype';

    // อักขระที่ SKU (ทั้งของสินค้าหลักและ variant) อนุญาตให้มีได้ — ตัวอักษร
    // A-Z (ไม่สนตัวพิมพ์เล็ก/ใหญ่), ตัวเลข, ขีดกลาง(-), ขีดล่าง(_) เท่านั้น
    // (ตามที่ user ยืนยัน) ดู trimSkuInputs()/store()/update() ด้านล่าง
    private const SKU_REGEX = '/^[A-Za-z0-9_-]+$/';

    // Category code ของสาย "หมวดหมู่" วัตถุดิบ (v -> v001 -> v001001 — ดู
    // rawMaterialCategoryIds()) ใช้แทนกลไก flag Product.is_raw_material เดิม
    // (ดู migration add_is_raw_material_to_products_table) ที่ต้องไปติ๊กเลือก
    // สินค้าทีละตัวเองผ่านหน้า Master /catalog/raw-materials (RawMaterialController)
    // — เปลี่ยนมาถือว่า "สินค้าที่ถูกจัดอยู่ในหมวดหมู่/หมวดหมู่ย่อย/กลุ่มสินค้า
    // สายนี้ (แผง Master Categories ของหน้าแก้ไขสินค้า) = วัตถุดิบ" แทน ตามที่
    // user ขอ ตอนนี้ยังจำกัดผลแค่ตัวเลือกส่วนประกอบใน BOM picker เท่านั้น (ดูที่
    // search() ด้านล่าง กับ BomController::update()) — หน้า /catalog/raw-materials
    // เดิมกับคอลัมน์ is_raw_material ยังคงอยู่ไม่ได้ถูกแตะ แค่ไม่มีอะไรมาอ่านค่า
    // มันต่อจากนี้แล้วเฉยๆ
    public const RAW_MATERIAL_CATEGORY_CODE = 'v';

    public function __construct(
        private readonly AttributeAccessPolicy $attributeAccess,
        private readonly EffectiveFamilyAttributeResolver $familyAttributeResolver,
    ) {}

    /**
     * The product being edited / saved — for "Can add" (a work grids custom role): such a field
     * opens only while this product has no value in it. Null elsewhere (create, lists).
     */
    private ?int $formProductId = null;

    /** @var array<int, true>|null the attributes the form product has a value in, before this save */
    private ?array $filledAttributeIds = null;

    private function forProduct(Product $product): void
    {
        $this->formProductId = $product->id;
        $this->filledAttributeIds = ProductValue::where('product_id', $product->id)
            ->whereNotNull('value')
            ->whereRaw("btrim(value) not in ('', '[]', '{}', 'null')")
            ->distinct()
            ->pluck('attribute_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /**
     * Category id ทั้งหมดในสายหมวดหมู่ "วัตถุดิบ" (RAW_MATERIAL_CATEGORY_CODE
     * เอง บวกลูกหลานทุกระดับ — code ของลูกขึ้นต้นด้วย code ของพ่อเสมอ ดู
     * ProductCategoryLinker) ใช้ทั้งที่ search() ด้านล่าง (ค้นหาตัวเลือกให้
     * BOM picker) และ BomController::update() (validate ตอน save)
     */
    private function rawMaterialCategoryIds(): array
    {
        return Category::where('code', self::RAW_MATERIAL_CATEGORY_CODE)
            ->orWhere('code', 'ilike', self::RAW_MATERIAL_CATEGORY_CODE.'%')
            ->pluck('id')
            ->all();
    }

    public function index(Request $request): Response
    {
        $grid = new GridManager('product_grid');

        $nameAttributeId = Attribute::idForCode('pname');
        // only the fields the user may view (Attribute Access on the role page, and a work grids
        // custom role's Field permissions): their values, columns and filters — the rest never leaves
        $allAttributes = Attribute::cachedList()->filter(fn (Attribute $attribute) => $this->attributeAccess->canViewAttribute($request->user(), $attribute))->values();
        $viewableIds = $allAttributes->pluck('id')->flip();
        if ($nameAttributeId && ! isset($viewableIds[$nameAttributeId])) {
            $nameAttributeId = null;
        }

        // `name` และ filter attribute แบบไดนามิกจาก "Add Filter" เป็นแบบ EAV
        // (ProductValue) ไม่ใช่คอลัมน์จริงบน `products` เพราะงั้น applyFilters()
        // ของ GridManager ที่ทำงานกับคอลัมน์ธรรมดาจะจัดการให้ไม่ได้ — เลยต้อง
        // เพิ่มเป็นเงื่อนไข query แยกก่อน paginate แทน
        $filtersInput = $request->input('filters', []);
        $attributeFilters = array_values(array_filter((array) $request->input('attribute_filters', []), fn ($filter) => is_array($filter) && isset($viewableIds[(int) ($filter['attribute_id'] ?? 0)])));
        $categoryId = $request->input('category_id');

        // the column header filters (f[key]): the grid's own columns (GridManager), the name, family,
        // parent, and each attribute column the user may view (as the work grids filter them)
        $grid->withHeaderColumns($this->productHeaderColumns($nameAttributeId));
        $attributeColumns = $allAttributes->keyBy('id');
        $attributeHeaderFilters = WorkGridColumnQuery::requested(
            $request->input('f'),
            $allAttributes->map(fn (Attribute $attribute) => 'attr_'.$attribute->id)->all(),
        );

        $gridData = $grid->getData($request, function ($query) use ($filtersInput, $attributeFilters, $categoryId, $attributeHeaderFilters, $attributeColumns) {
            $this->applyListFilters($query, (array) $filtersInput, $attributeFilters, $categoryId);
            app(WorkGridColumnQuery::class)->filter($query->getQuery(), $attributeHeaderFilters, $attributeColumns, 'products.id', []);
        });

        $imageAttributeIdByFamily = FamilyAttribute::query()
            ->join('attributes', 'attributes.id', '=', 'family_attributes.attribute_id')
            ->where('attributes.type', 'image')
            ->pluck('attributes.id', 'family_attributes.family_id');

        // ความสมบูรณ์ (Completeness) = สัดส่วนของ attribute ทั้งหมดที่ family ของ
        // สินค้าถูกกำหนดไว้ (ไม่ใช่แค่ตัวที่ required) ที่มีค่าใส่ไว้แล้ว จัดกลุ่มตาม
        // family ไว้ล่วงหน้า เพื่อให้สินค้าทุกตัวในหน้าเดียวกันใช้ lookup ชุดเดียวกัน
        // ได้เลย ไม่ต้อง query ซ้ำทีละแถว
        $familyIds = $gridData->getCollection()->pluck('family_id')->filter()->unique();
        $familyAttributeIdsByFamily = FamilyAttribute::query()
            ->whereIn('family_id', $familyIds)
            ->get(['family_id', 'attribute_id'])
            ->groupBy('family_id')
            // .unique() — attribute ตัวเดียวกันอาจมีหลายแถวต่อ family เดียวกันได้
            // แล้ว (คนละ group) นับถ้าไม่ตัดซ้ำ % ความสมบูรณ์ด้านล่างจะเพี้ยน
            // (attribute ที่ซ้ำจะไปมีน้ำหนักในทั้งตัวเศษและตัวส่วนมากกว่าที่ควร)
            ->map(fn ($rows) => $rows->pluck('attribute_id')->unique());

        $productIds = $gridData->getCollection()->pluck('id');
        $parentIds = $gridData->getCollection()->pluck('parent_id')->filter()->unique();

        $parentSkus = $parentIds->isNotEmpty()
            ? Product::whereIn('id', $parentIds)->pluck('sku', 'id')
            : collect();

        // attribute แบบอิงตาม locale (pname, spec_* ฯลฯ) จะเก็บ ProductValue
        // ไว้แถวละ 1 locale ส่วนแบบอิงตาม channel ก็เก็บแถวละ 1 channel เหมือนกัน
        // grid นี้ไม่มีตัวเลือก locale/channel ให้เลือก เลยต้องการแค่ค่าที่เป็น
        // global scope (channel_id IS NULL) ใน locale ปัจจุบันของแอดมินเท่านั้น
        // — กรองแค่นี้ไว้ล่วงหน้า แล้วเรียงให้แถวของ locale ที่ active มาก่อนแถว
        // fallback ที่ไม่มี locale เพื่อให้ `->first()` ด้านล่างได้แถวที่ต้องการจริงๆ
        // แทนที่จะได้แถวมั่วๆ ตามลำดับที่ DB คืนมา (ซึ่งเป็นสาเหตุที่ตัวสลับ locale
        // เคยถูกเมินเฉยแบบเงียบๆ ก่อนจะแก้ตรงนี้)
        $activeLocaleId = Locale::idForCode(app()->getLocale());

        $values = ProductValue::whereIn('product_id', $productIds)
            ->whereNull('channel_id')
            // ทุกภาษา แล้วเรียงลำดับความสำคัญตาม LocaleFallback: ภาษาที่ใช้อยู่ → th → ไม่ระบุภาษา →
            // ภาษาอื่น (id ต่ำสุด) เดิมดึงแค่ภาษาที่ใช้อยู่ + ไม่ระบุภาษา ค่าที่กรอกในหน้าแก้ไขเป็นภาษาไทย
            // อย่างเดียว (เช่น แบรนด์/หน่วย) เลยโชว์ว่างทันทีที่ผู้ใช้สลับหน้าจอเป็นภาษาอื่น ข้ามค่าว่างด้วย
            ->whereNotNull('value')
            ->where('value', '!=', '')
            ->orderByRaw(...LocaleFallback::orderBy($activeLocaleId))
            ->get(['product_id', 'attribute_id', 'value']);

        // ทำ index ด้วย "product_id-attribute_id" เพื่อให้แต่ละแถวด้านล่างเป็น
        // lookup แบบ O(1) แทนที่จะต้องสแกน $values แบบ linear ใหม่ทุกครั้งต่อ
        // สินค้าต่อ attribute (สแกนแบบนั้นคือ O(products × attributes) ซึ่งกิน
        // เวลาส่วนใหญ่ของ action นี้เมื่อ catalog มีขนาดใหญ่พอสมควร) แถวถูกเรียง
        // ให้ active-locale มาก่อนอยู่แล้ว (ดู orderByRaw ด้านบน) และโค้ดนี้จะเก็บ
        // แค่ค่าแรกที่เจอต่อ key เท่านั้น ทำให้แถวของ locale ที่ active ยังชนะแถว
        // fallback ที่ไม่มี locale เหมือนกับที่ ->first() เคยทำ
        $valueByKey = [];
        foreach ($values as $value) {
            $key = $value->product_id.'-'.$value->attribute_id;
            if (! array_key_exists($key, $valueByKey)) {
                $valueByKey[$key] = $value->value;
            }
        }

        // ข้อมูลคอลัมน์ "Sales Channels" — เอาแค่สถานะที่ยืนยันแล้วว่า live จริง
        // เท่านั้น (product_platform_shops.status = 'live' ซึ่งถูกเติมโดย
        // LazadaProductSyncService::syncLiveStatus() แถวที่มีอยู่แต่ยัง
        // ไม่ใช่ status='live' แปลว่าแค่ "ทำเครื่องหมายไว้ให้ publish" ยังไม่ได้
        // push จริง) จัดกลุ่มตามชื่อแพลตฟอร์ม ไม่ได้ hardcode ไว้แค่ Lazada
        // เพื่อให้ sync ของแพลตฟอร์มใหม่ในอนาคตไม่ต้องแก้ตรงนี้
        $salesChannelRows = DB::table('product_platform_shops')
            ->join('sales_platform_shops', 'sales_platform_shops.id', '=', 'product_platform_shops.sales_platform_shop_id')
            ->join('sales_platforms', 'sales_platforms.id', '=', 'sales_platform_shops.sales_platform_id')
            ->whereIn('product_platform_shops.product_id', $productIds)
            ->where('product_platform_shops.status', 'live')
            ->get(['product_platform_shops.product_id', 'sales_platforms.name as platform_name']);

        $salesChannelsByProduct = $salesChannelRows->groupBy('product_id')->map(fn ($rows) => [
            'total' => $rows->count(),
            'platforms' => $rows->groupBy('platform_name')->map->count(),
        ]);

        // ทุก shop ที่สินค้าถูกทำเครื่องหมาย "published" ไว้ ไม่ว่าจะ live จริง
        // หรือไม่ก็ตาม — เป็นชุดข้อมูลเดียวกับที่ checkbox ในแผง Sales Channels
        // ของหน้า Edit และตัวเช็ค "published" ใน queueMarketplaceSync() ใช้
        // (product_platformShops()) ทำให้ dialog Share แบบเลือกหลายรายการใน
        // หน้ารายการสินค้า ติ๊กช่องของ channel ที่สินค้าที่เลือกไว้ publish ไปแล้ว
        // ให้อัตโนมัติ แทนที่จะเปิดมาว่างเปล่าทุกครั้ง จงใจไม่กรองด้วย status='live'
        // เหมือน $salesChannelRows ด้านบน เพราะ "published" กับ "ยืนยันว่า live
        // จริง" เป็นคนละสถานะกันในที่นี้
        $publishedShopRows = DB::table('product_platform_shops')
            ->whereIn('product_id', $productIds)
            ->get(['product_id', 'sales_platform_shop_id']);

        $publishedShopIdsByProduct = $publishedShopRows->groupBy('product_id')
            ->map(fn ($rows) => $rows->pluck('sales_platform_shop_id')->all());

        $translationCompletenessByProduct = $this->translationCompletenessByProduct($gridData->getCollection());

        // "แก้ไขล่าสุดโดย" — ตาราง products ไม่มีคอลัมน์ updated_by (ค่าที่ส่งไปตอน update() ไม่ได้
        // ถูกบันทึกเลย) ใช้ผู้ใช้ของ audit log รายการล่าสุดของสินค้าแทน ซึ่งเป็นตัวเดียวกับที่ทำให้
        // updated_at ขยับ
        $lastEditorByProduct = DB::table('audit_logs')
            ->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')
            ->where('audit_logs.auditable_type', Product::class)
            ->whereIn('audit_logs.auditable_id', $productIds)
            ->orderBy('audit_logs.auditable_id')
            ->orderByDesc('audit_logs.id')
            ->selectRaw("DISTINCT ON (audit_logs.auditable_id) audit_logs.auditable_id, NULLIF(TRIM(CONCAT_WS(' ', users.first_name, users.last_name)), '') AS full_name, users.username")
            ->get()
            ->mapWithKeys(fn ($r) => [$r->auditable_id => $r->full_name ?: $r->username]);

        // คอลัมน์ attribute แบบ select โชว์ชื่อตัวเลือก (ตามภาษาที่ใช้อยู่ → admin_label) แทนรหัส — เช่น "ชื่อหมวดสินค้า"
        // ที่เดิมโชว์ "d001" ดึงเฉพาะรหัสที่มีอยู่ในหน้านี้
        $selectAttributeIds = $allAttributes->where('type', 'select')->pluck('id')->all();
        $selectCodes = [];
        foreach ($valueByKey as $key => $raw) {
            [, $attributeId] = explode('-', $key, 2);
            if (in_array((int) $attributeId, $selectAttributeIds, true) && is_string($raw) && $raw !== '') {
                $selectCodes[] = $raw;
            }
        }
        $optionLabelByKey = empty($selectCodes) ? collect() : AttributeOption::whereIn('attribute_id', $selectAttributeIds)
            ->whereIn('code', array_values(array_unique($selectCodes)))
            ->get(['id', 'attribute_id', 'code', 'admin_label'])
            ->mapWithKeys(fn ($o) => [$o->attribute_id.'|'.$o->code => $o->translations->firstWhere('locale_id', $activeLocaleId)?->label ?: ($o->admin_label ?: $o->code)]);

        $items = $gridData->getCollection()->map(function ($product) use ($valueByKey, $nameAttributeId, $imageAttributeIdByFamily, $allAttributes, $viewableIds, $parentSkus, $familyAttributeIdsByFamily, $salesChannelsByProduct, $publishedShopIdsByProduct, $translationCompletenessByProduct, $lastEditorByProduct, $optionLabelByKey) {
            $product->family_code = $product->family ? ($product->family->name ?: $product->family->code) : '-';

            $familyAttributeIds = $familyAttributeIdsByFamily->get($product->family_id) ?? collect();
            if ($familyAttributeIds->isEmpty()) {
                // family นี้ไม่มี attribute ถูกกำหนดไว้เลย — ไม่มีอะไรให้วัดความ
                // สมบูรณ์เทียบด้วย เลยให้เป็น "N/A" แทนที่จะขึ้น 100% ซึ่งจะทำให้
                // เข้าใจผิด
                $product->completeness = null;
            } else {
                $filledCount = $familyAttributeIds->filter(function ($attributeId) use ($product, $valueByKey) {
                    $raw = $valueByKey[$product->id.'-'.$attributeId] ?? null;

                    return $raw !== null && trim((string) $raw) !== '';
                })->count();
                $product->completeness = (int) round($filledCount / $familyAttributeIds->count() * 100);
            }

            $product->name = $nameAttributeId
                ? ($valueByKey[$product->id.'-'.$nameAttributeId] ?? null)
                : null;

            $imageAttributeId = $imageAttributeIdByFamily->get($product->family_id);
            $imagePath = $imageAttributeId && isset($viewableIds[$imageAttributeId])
                ? ($valueByKey[$product->id.'-'.$imageAttributeId] ?? null)
                : null;
            $product->image_url = AttributeValueFormatter::resolveStorageUrl($imagePath);

            $product->parent_sku = $product->parent_id ? ($parentSkus->get($product->parent_id) ?? null) : null;

            $channels = $salesChannelsByProduct->get($product->id);
            $product->sales_channels = [
                'total' => $channels['total'] ?? 0,
                'platforms' => $channels ? $channels['platforms']->toArray() : [],
            ];

            $product->published_shop_ids = $publishedShopIdsByProduct->get($product->id, []);

            $product->translation_completeness = $translationCompletenessByProduct[$product->id] ?? null;

            $product->updated_by_name = $lastEditorByProduct->get($product->id);

            // เฉพาะ attribute ที่มีค่า — เดิมส่งครบทั้ง ~730 ตัวต่อแถว (ส่วนใหญ่เป็น null) ทำให้ payload
            // ~11KB ต่อสินค้า frontend อ่าน `attribute_values?.[id]` อยู่แล้ว ค่าที่ไม่มีก็ได้ undefined → "-" เหมือน null
            $product->attribute_values = $allAttributes->mapWithKeys(function (Attribute $attribute) use ($product, $valueByKey, $optionLabelByKey) {
                $rawValue = $valueByKey[$product->id.'-'.$attribute->id] ?? null;
                if ($attribute->type === 'select' && is_string($rawValue) && $optionLabelByKey->has($attribute->id.'|'.$rawValue)) {
                    return [$attribute->id => $optionLabelByKey->get($attribute->id.'|'.$rawValue)];
                }

                return [$attribute->id => $this->formatAttributeValue($attribute, $rawValue)];
            })->reject(fn ($value) => $value === null);

            return $product;
        });
        $gridData->setCollection($items);

        // gridConfig/families/attributes/salesChannels ไม่เปลี่ยนตามการค้นหา/กรอง/เปลี่ยนหน้า — เป็น closure
        // เพื่อให้ partial reload ของหน้านี้ (only: gridData, filters) ข้ามไปเลย ไม่ต้องคำนวณ/serialize ซ้ำ
        // (families อย่างเดียว ~230KB และใช้เวลา serialize ~100ms ต่อ request)
        return Inertia::render('catalog/products/index', [
            'gridConfig' => fn () => $grid->getConfig(),
            'gridData' => $gridData,
            // ใช้ key แบบระบุตรงๆ (ไม่ใช้ $request->only() ที่จะข้าม key ที่ไม่มีค่าไป)
            // เพื่อให้ตรงนี้ serialize เป็น JSON object เสมอ ไม่มีทางกลายเป็น `[]`
            // — เพราะ `.sort` ของ array ว่างจะไปตรงกับ Array.prototype.sort ซึ่งทำให้
            // `filters.sort ?? ''` ฝั่ง frontend พังได้ (function ที่เป็น truthy หลุด
            // ผ่าน `??` ไปได้ แล้ว useState() ก็จะเรียกมันแบบ unbound ในฐานะ lazy
            // initializer แล้ว throw error)
            'filters' => [
                'search' => $request->input('search', ''),
                'sort' => $request->input('sort', ''),
                'dir' => $request->input('dir', ''),
                'filters' => $request->input('filters', []),
                'attribute_filters' => $request->input('attribute_filters', []),
                'category_id' => $request->input('category_id', ''),
                'category_name' => $request->input('category_name', ''),
                'f' => ($grid->headerFilters($request) + $attributeHeaderFilters) ?: new \stdClass,
            ],
            // id/code/name only: the cached models also carry their translation rows (~350 KB for ~900 families)
            'families' => fn () => AttributeFamily::cachedList()
                ->map(fn (AttributeFamily $family) => ['id' => $family->id, 'code' => $family->code, 'name' => $family->name])
                ->values(),
            'attributes' => fn () => $allAttributes->map(fn (Attribute $attribute) => [
                'id' => $attribute->id,
                'code' => $attribute->code,
                'label' => $attribute->name,
                'type' => $attribute->type,
                'is_filterable' => (bool) $attribute->is_filterable,
            ]),
            'salesChannels' => fn () => SalesPlatformShop::cachedGroupedByPlatform(),
        ]);
    }

    /**
     * The list's header filters GridManager's YAML can't express: the name (product_values), the
     * family (an id) and the parent (its SKU).
     *
     * @return array<string, TableColumn|false>
     */
    /**
     * Every product the list shows for the export's search / filters / category and the column
     * header filters (f[key]), narrowed the way index() narrows the list.
     *
     * @return list<int>
     */
    private function exportListedIds(Request $request, array $validated): array
    {
        $grid = new GridManager('product_grid');
        $nameAttributeId = Attribute::idForCode('pname');
        $viewable = Attribute::cachedList()->filter(fn (Attribute $attribute) => $this->attributeAccess->canViewAttribute($request->user(), $attribute))->keyBy('id');
        if ($nameAttributeId && ! $viewable->has($nameAttributeId)) {
            $nameAttributeId = null;
        }
        $grid->withHeaderColumns($this->productHeaderColumns($nameAttributeId));
        $attributeHeaderFilters = WorkGridColumnQuery::requested(
            $request->input('f'),
            $viewable->map(fn (Attribute $attribute) => 'attr_'.$attribute->id)->values()->all(),
        );

        return $grid->filteredQuery($request, function ($query) use ($validated, $attributeHeaderFilters, $viewable) {
            $this->applyListFilters(
                $query,
                (array) ($validated['filters'] ?? []),
                $validated['attribute_filters'] ?? [],
                $validated['category_id'] ?? null,
            );
            app(WorkGridColumnQuery::class)->filter($query->getQuery(), $attributeHeaderFilters, $viewable, 'products.id', []);
        })
            ->pluck('products.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function productHeaderColumns(?int $nameAttributeId): array
    {
        return [
            'name' => $nameAttributeId ? ProductNameColumn::make('products.id')->sortBy(false) : false,
            'family' => TableColumn::option('products.family_id')->sortBy(false),
            'parent' => TableColumn::text(DB::raw('(select pp.sku from products as pp where pp.id = products.parent_id)'))->sortBy(false),
        ];
    }

    /** a select / multiselect attribute column's header filter options (the list's attribute columns) */
    public function filterOptions(Request $request, Attribute $attribute): JsonResponse
    {
        abort_unless($this->attributeAccess->canViewAttribute($request->user(), $attribute), 403);
        abort_unless(WorkGridColumnQuery::filterType($attribute) === 'option', 404);

        return response()->json(app(WorkGridColumnQuery::class)->options(collect([$attribute]))[$attribute->id] ?? []);
    }

    public function summary(): JsonResponse
    {
        $products = Product::with('family:id,code,name')->get([
            'id', 'sku', 'family_id', 'type', 'enabled', 'created_at', 'updated_at',
        ]);

        // only the fields the user may view (Attribute Access, a work grids custom role's Field permissions)
        $canView = fn (Attribute $attribute) => $this->attributeAccess->canViewAttribute(auth()->user(), $attribute);
        $allAttributes = Attribute::with('options')->get()->filter($canView)->values();

        $attributesByFamily = FamilyAttribute::with('attribute.options')
            ->get()
            ->groupBy('family_id')
            ->map(fn ($rows) => $rows->pluck('attribute')->filter()->filter($canView));

        $values = ProductValue::whereIn('product_id', $products->pluck('id'))
            ->get(['product_id', 'attribute_id', 'value']);

        $data = $products->map(function (Product $product) use ($allAttributes, $attributesByFamily, $values) {
            $attributes = $attributesByFamily->get($product->family_id) ?: $allAttributes;

            return [
                'id' => $product->id,
                'sku' => $product->sku,
                'type' => $product->type,
                'enabled' => (bool) $product->enabled,
                'family' => $product->family ? [
                    'id' => $product->family->id,
                    'code' => $product->family->code,
                    'name' => $product->family->name,
                ] : null,
                // ใช้ toIso8601String() ไม่ใช่ toDateTimeString() — เพราะ string
                // แบบ naive ที่ toDateTimeString() คืนมาไม่มี timezone marker
                // ทำให้ `new Date(value)` ฝั่ง frontend อ่านผิดเป็นเวลา local แทนที่
                // จะเป็น UTC (ซึ่งเป็น APP_TIMEZONE ของแอปนี้) เลยแสดงเวลาคลาดเคลื่อน
                // ไปตามที่นาฬิกาของผู้ดูห่างจาก UTC เท่าไหร่ (เร็วไป 7 ชั่วโมงสำหรับ
                // browser ที่ตั้งเวลาไทย เช็คจากของจริงแล้ว) แก้แบบเดียวกันนี้ไปแล้ว
                // ที่หน้า edit ด้วย (ดู edit() ด้านล่าง)
                'created_at' => $product->created_at?->toIso8601String(),
                'updated_at' => $product->updated_at?->toIso8601String(),
                'attributes' => $attributes->map(function (Attribute $attribute) use ($product, $values) {
                    $rawValue = optional(
                        $values->first(fn ($v) => $v->product_id === $product->id && $v->attribute_id === $attribute->id)
                    )->value;

                    return [
                        'id' => $attribute->id,
                        'code' => $attribute->code,
                        'name' => $attribute->name,
                        'type' => $attribute->type,
                        'value' => $this->formatAttributeValue($attribute, $rawValue),
                    ];
                })->values(),
            ];
        });

        return response()->json([
            'total_products' => $products->count(),
            'products' => $data,
        ]);
    }

    /**
     * ค้นหาสินค้าแบบเบาๆ สำหรับตัวเลือก "Add related/up-sell/cross-sell product"
     * ในหน้า edit — หาโดย match กับ SKU หรือค่าของ attribute `pname` (ค้นทุก
     * locale เลย ตั้งใจให้ครอบคลุมกว้างกว่าชื่อที่แสดงผลด้านล่าง เผื่อกรณีมีเลขคล้าย
     * SKU ฝังอยู่ในชื่อของ locale ไหนก็ตามให้ยัง match ได้) และตัดตัวที่เลือกไว้
     * แล้วออก
     *
     * ใช้ endpoint เดียวกันนี้ซ้ำสำหรับตัวเลือกวัตถุดิบ (RM) ของ BOM ด้วย (ดู
     * BomController/catalog/bom/edit.tsx) ผ่าน `raw_material_only=1` — จำกัด
     * ผลลัพธ์ให้เหลือแค่สินค้าที่อยู่ในสายหมวดหมู่ "วัตถุดิบ" (ดู
     * rawMaterialCategoryIds()) เท่านั้น ไม่ต้องแยก endpoint ใหม่
     */
    public function search(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $excludeIds = array_filter(array_map('intval', (array) $request->query('exclude', [])));
        $rawMaterialOnly = $request->boolean('raw_material_only');
        $rawMaterialCategoryIds = $rawMaterialOnly ? $this->rawMaterialCategoryIds() : [];

        if ($query === '') {
            return response()->json([]);
        }

        $nameAttributeId = Attribute::idForCode('pname');

        $matchingProductIds = $nameAttributeId
            ? ProductValue::where('attribute_id', $nameAttributeId)->where('value', 'ilike', "%{$query}%")->pluck('product_id')
            : collect();

        $products = Product::where(function ($q) use ($query, $matchingProductIds) {
            $q->where('sku', 'ilike', "%{$query}%");
            if ($matchingProductIds->isNotEmpty()) {
                $q->orWhereIn('id', $matchingProductIds);
            }
        })
            ->when($rawMaterialOnly, fn ($q) => $q->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $rawMaterialCategoryIds)))
            ->when(! empty($excludeIds), fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->limit(20)
            ->get(['id', 'sku']);

        $names = $this->resolveProductNamesInCurrentLocale($products->pluck('id'));

        return response()->json($products->map(fn (Product $product) => [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => ($names[$product->id] ?? null) ?: $product->sku,
        ])->values());
    }

    /**
     * หาค่า attribute `pname` ของแต่ละ product id ตาม locale ปัจจุบันที่แอดมินใช้อยู่
     * (app()->getLocale()) ถ้า locale นั้นไม่มีแถวของตัวเอง ก็ fallback ไปใช้
     * scope แบบ global (locale_id=null) แทน — ใช้ลำดับความสำคัญของ locale
     * แบบเดียวกับที่ index() ใช้กับกริดของมันอยู่แล้ว
     * ถ้าไม่ทำแบบนี้ การใช้ `ProductValue::pluck('value', 'product_id')` ตรงๆ
     * จะไม่มี ORDER BY คุมลำดับแถว locale หลายๆ อันของ product เดียวกัน เลยทำให้
     * pluck() สุ่มเอาแถวไหนก็ได้ที่ DB คืนมาล่าสุด — ไม่แน่นอน แล้วก็ไม่ใช่ภาษา
     * ของแอดมินคนที่กำลังดูอยู่จริงๆ ด้วย (เจอเคสจริงมาแล้ว: แอดมิน locale ไทย
     * เปิด product picker แล้วเจอชื่อเป็นภาษาจีน)
     *
     * @param  Collection<int, int>  $productIds
     * @return array<int, string|null> product_id => ชื่อ
     */
    private function resolveProductNamesInCurrentLocale(Collection $productIds): array
    {
        return ProductNameLookup::names($productIds);
    }

    /**
     * รายงานแบบ read-only ของ product ที่ยังไม่มีชื่อ (`pname`) ที่แปลจริงๆ
     * ในหนึ่ง locale ขึ้นไปที่เปิดใช้งานอยู่ ถือว่า locale ไหน "missing" เมื่อ
     * ค่าว่างเปล่า หรือยังเท่ากับ SKU อยู่ — เพราะ Product::applySmartDefaults()
     * จะตั้งค่า `pname` เริ่มต้นของทุก locale เป็น SKU ตอนสร้าง/duplicate
     * (เป็นแค่ placeholder) ดังนั้น locale ที่ยังไม่ถูกแตะเลยจะอ่านได้ว่า
     * "= SKU" ไม่ใช่ค่าว่างเปล่าจริงๆ
     */
    public function missingTranslations(Request $request): Response
    {
        $locales = Locale::active();
        $localeIds = $locales->pluck('id')->all();
        $localeList = $locales->map(fn ($locale) => ['id' => $locale->id, 'code' => $locale->code, 'display_name' => $locale->display_name])->all();
        $nameAttributeId = Attribute::idForCode('pname');
        $thaiLocaleId = Locale::idForCode('th');

        // เอาทุก attribute ที่ติดแฟล็ก "value per locale" (pname, warranty_*,
        // spec_*, ...) ไม่ใช่แค่ pname เพราะ product อาจจะแปลชื่อแล้ว
        // แต่ยังขาดเนื้อหาอื่น เช่น หมายเหตุการรับประกันหรือสเปก
        // ในบาง locale อยู่ก็ได้
        $localeBasedAttributes = Attribute::where('is_locale_based', true)->orderBy('code')->get(['id', 'code', 'name']);
        $attributesById = $localeBasedAttributes->keyBy('id');
        $localeBasedAttributeIds = $localeBasedAttributes->pluck('id')->all();

        // The report scans every product's locale-based values (~1 s); kept for a couple of minutes so
        // paging and searching through it don't redo that. Per UI locale: family names are translated.
        // Translations themselves are queued jobs, so a report a minute or two old is still current.
        [$rows, $totalProducts] = Cache::remember(
            'product_translations.missing:'.app()->getLocale(),
            now()->addMinutes(2),
            function () use ($localeIds, $localeList, $nameAttributeId, $thaiLocaleId, $attributesById, $localeBasedAttributeIds) {
                // ใช้แถวดิบ (toBase) แทน hydrate เป็น Product model ทีละหมื่นตัว +
                // eager-load family — ตรงนี้ต้องการแค่ 4 คอลัมน์ ส่วนชื่อ family
                // resolve จาก map เล็กๆ ด้านล่างแทน (จำนวน family น้อยกว่า product มาก)
                $products = Product::query()
                    ->orderBy('sku')
                    ->toBase()
                    ->get(['id', 'sku', 'family_id', 'enabled']);
                $familyNamesById = AttributeFamily::query()->get(['id', 'code', 'name'])
                    ->mapWithKeys(fn ($family) => [$family->id => $family->name ?: $family->code])
                    ->all();

                // จำกัดเฉพาะ locale-based attribute ที่ถูก assign ให้กับ family ของ
                // product นั้นจริงๆ — ใช้แหล่งข้อมูลเดียวกับที่ edit() ใช้จัดกลุ่ม
                // แท็บ attribute เลยไม่มีทางที่รายงานนี้จะไปเตือนฟิลด์ที่หน้า Edit
                // ของ product เองไม่มีที่ให้แสดง/แก้ได้ ส่วน family ที่ไม่มีแถว
                // FamilyAttribute เลยสักแถว จะ fallback ไปใช้ทุก locale-based
                // attribute แทน เหมือนกับ fallback "ไม่มีการ assign -> โชว์ system
                // attribute ทั้งหมด" ของ edit()
                $familyAttributeIdsByFamily = FamilyAttribute::whereIn('attribute_id', $localeBasedAttributeIds)
                    ->get(['family_id', 'attribute_id'])
                    ->groupBy('family_id')
                    ->map(fn ($rows) => $rows->pluck('attribute_id')->all());
                $familiesWithAnyAssignment = FamilyAttribute::pluck('family_id')->unique()->all();

                // จัดกลุ่มตาม product แล้วก็ attribute — ตั้งใจให้ sparse เพราะ
                // attribute แบบ locale-based ทั้ง 17 ตัวของ catalog นี้ ส่วนใหญ่ถูกใช้
                // จริงแค่ไม่กี่ product (หรือแค่ตัวเดียว) การสร้างจากแถวที่มีอยู่จริง
                // (แทนที่จะไล่เช็คทั้ง 17 attribute x 3 locale ของทุก product แบบ
                // เหมารวม) จึงตรงกับสภาพข้อมูลจริงและทำให้ loop ด้านล่างเร็วขึ้นด้วย
                // ใช้แถวดิบจาก query-builder (stdClass) ไม่ใช่ hydrate เป็น model
                // ProductValue เพราะตรงนี้ไม่ต้องการอะไรมากไปกว่า 4 คอลัมน์ดิบๆ —
                // ตอน boot ของ Eloquent model แต่ละแถว (casts, accessors, event
                // machinery) คือตัวกินเวลาหลักของหน้านี้ตอนมีเป็นหมื่นแถว
                //
                // รวมแถวที่ locale_id เป็น NULL ด้วย (จัดไว้ใต้ key 'global' ด้านล่าง)
                // — ดู docblock ของ foldGlobalValueIntoThai() ว่าทำไมแถวพวกนี้ถึงไม่ใช่
                // "ไม่มี locale" จริงๆ และถ้าข้ามแถวพวกนี้ไป จะทำให้ฟิลด์ที่ bulk-import
                // มา เช่น spec_specifications ไม่โผล่ในรายงานนี้เลย ทั้งที่ไม่เคยถูก
                // แยกเป็น EN/ZH เลยสักครั้ง
                $rowsByProductAttribute = [];
                if (! empty($localeBasedAttributeIds)) {
                    foreach (
                        DB::table('product_values')
                            ->whereIn('attribute_id', $localeBasedAttributeIds)
                            ->whereNull('channel_id')
                            ->where(fn ($query) => $query->whereIn('locale_id', $localeIds)->orWhereNull('locale_id'))
                            ->select('product_id', 'attribute_id', 'locale_id', 'value')
                            ->cursor() as $value
                    ) {
                        // attribute เดียวกันอาจมีหลายแถวตอนนี้ (คนละ attribute_group_id —
                        // ดู migration 2026_09_23_000001_add_attribute_group_id_to_product_values_table)
                        // รายงานนี้สนใจแค่ระดับ attribute ไม่ได้แยกราย group placement
                        // (ไม่งั้นต้องรื้อ UI ของรายงานใหม่ทั้งหมด) — ถือว่า "มีเนื้อหาใน
                        // ภาษานี้แล้ว" ถ้า placement ไหนก็ได้มีค่าจริง ไม่ใช่ทับกันแบบสุ่ม
                        // ตามลำดับที่ query คืนมา (ซึ่งจะซ่อนเนื้อหาจริงของอีก placement
                        // แบบไม่แน่นอนว่าเมื่อไหร่)
                        //
                        // เก็บแค่ "ลายนิ้วมือ" ของค่าไว้ ไม่ใช่ข้อความเต็ม — ค่าพวก
                        // spec_* / warranty_* เป็น HTML ยาวๆ เป็นหมื่นแถว ถ้าเก็บทั้งก้อน
                        // ใน array นี้จะกิน memory เกิน memory_limit (128MB) จน 500
                        // การเช็คด้านล่างต้องการแค่ (1) ว่างหรือไม่ (2) ค่าเท่ากับ
                        // locale อื่นเป๊ะๆ หรือไม่ และ (3) เฉพาะ pname: เท่ากับ SKU
                        // หรือไม่ — เลยเก็บ pname เป็นข้อความ trim แล้ว (สั้น) ส่วนตัว
                        // อื่นเก็บเป็น md5 ของข้อความ trim แล้ว ('' ถ้าว่าง)
                        $trimmed = trim((string) $value->value);
                        $fingerprint = ($trimmed === '' || (int) $value->attribute_id === $nameAttributeId) ? $trimmed : md5($trimmed);

                        $key = $value->locale_id ?? 'global';
                        $existing = $rowsByProductAttribute[$value->product_id][$value->attribute_id][$key] ?? null;
                        if ($existing === null || $existing === '') {
                            $rowsByProductAttribute[$value->product_id][$value->attribute_id][$key] = $fingerprint;
                        }
                    }
                }

                // attribute id ที่เกี่ยวข้องขึ้นอยู่กับ family_id เท่านั้น และ catalog
                // นี้มีจำนวน family ที่ต่างกันน้อยกว่าจำนวน product เยอะมาก เลย
                // resolve แค่ครั้งเดียวต่อ family แล้ว cache ไว้ตรงนี้ แทนที่จะกรอง
                // list attribute ใหม่ทุกครั้งสำหรับแต่ละ product ด้านล่าง
                $applicableAttributeIdsByFamily = [];

                $rows = [];
                foreach ($products as $product) {
                    $familyId = $product->family_id;
                    if (! array_key_exists($familyId, $applicableAttributeIdsByFamily)) {
                        $ids = $familyAttributeIdsByFamily->get($familyId);
                        if ($ids === null) {
                            $ids = in_array($familyId, $familiesWithAnyAssignment, true) ? [] : $localeBasedAttributeIds;
                        }
                        $applicableAttributeIdsByFamily[$familyId] = array_flip($ids);
                    }
                    $applicableAttributeIds = $applicableAttributeIdsByFamily[$familyId];

                    if (empty($applicableAttributeIds)) {
                        continue;
                    }

                    $missingAttributesByLocaleId = [];
                    $productRows = $rowsByProductAttribute[$product->id] ?? [];

                    // pname ถูกเช็คเสมอ ต่อให้ไม่มีแถวเลยก็ตาม — เพราะ placeholder
                    // "ยังเป็นแค่ SKU" (Product::applySmartDefaults()) หมายความว่า
                    // product ที่ไม่เคยถูกตั้งชื่อในภาษาไหนเลย คือเคสที่รายงานนี้
                    // ต้องการโชว์ให้เห็นมากที่สุด ต่างจาก locale-based attribute
                    // ตัวอื่นๆ ด้านล่างที่ไม่ได้เป็นแบบนี้
                    if (isset($applicableAttributeIds[$nameAttributeId])) {
                        $this->collectMissingLocalesForAttribute(
                            $attributesById[$nameAttributeId],
                            $this->foldGlobalValueIntoThai($productRows[$nameAttributeId] ?? [], $thaiLocaleId),
                            $localeList,
                            $product->sku,
                            isNameAttribute: true,
                            requireSource: false,
                            thaiLocaleId: $thaiLocaleId,
                            missingAttributesByLocaleId: $missingAttributesByLocaleId,
                        );
                    }

                    // ส่วน locale-based attribute ตัวอื่นๆ: จะพิจารณาก็ต่อเมื่อมี
                    // แถวอยู่จริงอย่างน้อยหนึ่งแถว (attribute ที่ไม่มีแถวเลยของ
                    // product นี้ แปลว่าไม่เคยถูกกรอกในภาษาไหนเลย — นั่นคือขาดเนื้อหา
                    // ไม่ใช่ปัญหาการแปล) และจะถูกเตือนก็ต่อเมื่อมีอย่างน้อยหนึ่ง
                    // locale ที่มีข้อความจริงให้แปลออกไปได้ (requireSource) — ไม่งั้น
                    // ก็เป็นเคส "ไม่มีอะไรให้แปล" เหมือนกัน แค่กระจายไปทุก locale
                    // แทนที่จะไม่มีเลยสักตัว
                    foreach ($productRows as $attributeId => $valuesByLocale) {
                        if ($attributeId === $nameAttributeId || ! isset($applicableAttributeIds[$attributeId])) {
                            continue;
                        }

                        $this->collectMissingLocalesForAttribute(
                            $attributesById[$attributeId],
                            $this->foldGlobalValueIntoThai($valuesByLocale, $thaiLocaleId),
                            $localeList,
                            $product->sku,
                            isNameAttribute: false,
                            requireSource: true,
                            thaiLocaleId: $thaiLocaleId,
                            missingAttributesByLocaleId: $missingAttributesByLocaleId,
                        );
                    }

                    if (empty($missingAttributesByLocaleId)) {
                        continue;
                    }

                    // ส่งแค่ id ของ locale/attribute ต่อแถว — ตัว descriptor เต็มๆ
                    // (code, name, display_name) ส่งครั้งเดียวผ่าน props `locales` /
                    // `attributes` ไม่งั้น payload JSON จะซ้ำ object เดิมเป็นหมื่นครั้ง
                    $missingLocales = [];
                    foreach ($localeList as $locale) {
                        if (! empty($missingAttributesByLocaleId[$locale['id']])) {
                            $missingLocales[] = ['locale_id' => $locale['id'], 'attribute_ids' => $missingAttributesByLocaleId[$locale['id']]];
                        }
                    }

                    $rows[] = [
                        'id' => $product->id,
                        'sku' => $product->sku,
                        'family' => $familyNamesById[$familyId] ?? null,
                        'enabled' => (bool) $product->enabled,
                        'missing_locales' => $missingLocales,
                    ];
                }

                return [$rows, $products->count()];
            },
        );

        // Searched and paged here, not in the browser: the full list runs to ~20k rows (≈5 MB of JSON),
        // and only one page of it is ever on screen.
        $search = trim((string) $request->input('search', ''));
        $filteredRows = $search === ''
            ? $rows
            : array_values(array_filter($rows, fn (array $row) => mb_stripos($row['sku'], $search) !== false
                || ($row['family'] !== null && mb_stripos((string) $row['family'], $search) !== false)));
        // the column header filters and sort, over the report's rows (TableQuery in collection mode)
        $table = TableQuery::make($request, [
            'sku' => TableColumn::text(),
            'family' => TableColumn::text(),
            'status' => TableColumn::boolean()->valueOf(fn (array $row) => $row['enabled']),
            'missing_locales' => TableColumn::option()
                ->valueOf(fn (array $row) => array_column($row['missing_locales'], 'locale_id'))
                ->sortBy(false),
        ]);
        $tableRows = $table->filterRows(collect($filteredRows));
        $filteredRows = ($table->sortRows($tableRows) ?? $tableRows)->all();
        $perPage = in_array((int) $request->input('per_page'), self::MISSING_TRANSLATIONS_PER_PAGE, true)
            ? (int) $request->input('per_page')
            : self::MISSING_TRANSLATIONS_PER_PAGE[1];
        $lastPage = max(1, (int) ceil(count($filteredRows) / $perPage));
        $page = min(max(1, (int) $request->input('page', 1)), $lastPage);

        $pageRows = array_slice($filteredRows, ($page - 1) * $perPage, $perPage);
        // nearly every attribute is locale-based (700+): describe only the ones this page's rows name
        $pageAttributeIds = [];
        foreach ($pageRows as $row) {
            foreach ($row['missing_locales'] as $entry) {
                foreach ($entry['attribute_ids'] as $attributeId) {
                    $pageAttributeIds[$attributeId] = true;
                }
            }
        }

        return Inertia::render('catalog/products/missing-translations', [
            'rows' => $pageRows,
            'missingCount' => count($rows),
            'filteredCount' => count($filteredRows),
            'filters' => ['search' => $search, 'page' => $page, 'per_page' => $perPage, ...$table->props()],
            'totalProducts' => $totalProducts,
            'locales' => $localeList,
            'attributes' => $localeBasedAttributes
                ->filter(fn ($attribute) => isset($pageAttributeIds[$attribute->id]))
                ->map(fn ($attribute) => ['id' => $attribute->id, 'code' => $attribute->code, 'name' => $attribute->name])
                ->values()
                ->all(),
        ]);
    }

    /**
     * การ bulk import (ProductRowImporter) — และ path การเขียนข้อมูลอื่นๆ
     * ที่ไม่ได้เจาะจง locale ใดเป็นพิเศษ — จะเอาค่าของ locale-based attribute
     * ไปลงที่ scope แบบ global เสมอ (channel_id=null, locale_id=null) และ
     * ค่า global นั้นก็เป็นภาษาไทยตามธรรมเนียมของระบบ ไม่ใช่ค่าที่ "ไม่มี
     * locale" จริงๆ: ดู docblock ของ ProductRowImporter::sourceLocaleId()
     * ที่ hardcode ภาษาไทยเป็น source language สำหรับ scope นี้เวลากระจาย
     * ค่าที่ bulk import มาไปยัง locale อื่นๆ
     *
     * ฟังก์ชันนี้จะเอาค่านั้นไปใส่ในช่องภาษาไทยเมื่อภาษาไทยยังไม่มีแถวของ
     * ตัวเองอยู่แล้ว เพื่อให้การเช็คทุกจุดถัดไป (การหา missing, การหา source
     * ให้ action Translate) มองเห็นมันเหมือนเป็นแถวภาษาไทยจริงๆ ถ้าไม่ทำแบบนี้
     * attribute ที่ถูก bulk-import มาอย่างเดียว — ไม่เคยถูกแยกเป็นแถวต่อ
     * locale เลย — จะอ่านได้ว่าไม่มีเนื้อหาในภาษาไหนเลย ทำให้มองไม่เห็นใน
     * รายงาน แล้วก็ทำให้ action Translate ไม่มี source ให้แปล ทั้งที่จริงๆ
     * มี source ดีๆ อยู่ตรงนั้นแหละ
     *
     * @param  array<int|string, string|null>  $valuesByLocale  locale_id (หรือ 'global') => ค่าดิบ
     * @return array<int, string|null> locale_id => ค่าดิบ, เอา key 'global' ออกแล้ว
     */
    private function foldGlobalValueIntoThai(array $valuesByLocale, ?int $thaiLocaleId): array
    {
        $globalValue = $valuesByLocale['global'] ?? null;
        unset($valuesByLocale['global']);

        if ($thaiLocaleId === null || trim((string) $globalValue) === '') {
            return $valuesByLocale;
        }

        $hasOwnThaiValue = array_key_exists($thaiLocaleId, $valuesByLocale) && trim((string) $valuesByLocale[$thaiLocaleId]) !== '';
        if (! $hasOwnThaiValue) {
            $valuesByLocale[$thaiLocaleId] = $globalValue;
        }

        return $valuesByLocale;
    }

    /**
     * ประเมินค่าของ attribute ตัวหนึ่งในแต่ละ locale สำหรับ product เดียว
     * แล้วเติมเข้าไปใน $missingAttributesByLocaleId[$localeId] สำหรับทุก
     * locale ที่ขาดอยู่ ถ้า $requireSource เป็น true attribute ที่ไม่มี
     * source ที่ใช้ได้เลยสักที่ (ไม่มีอะไรให้แปลออกไปได้) จะถูกตัดทิ้งไปเลย
     * ไม่ถูกเตือน — ดูจุดที่เรียกใช้ทั้งสองจุดใน missingTranslations() ว่า
     * ทำไม pname ถึงส่ง false ส่วน locale-based attribute ตัวอื่นส่ง true
     *
     * @param  array<int, string|null>  $valuesByLocale  locale_id => ค่าดิบ
     * @param  array<int, array{id: int, code: string, display_name: string|null}>  $localeList
     * @param  array<int, int[]>  $missingAttributesByLocaleId  locale_id => รายการ attribute id, ส่งโดยอ้างอิง (by reference)
     */
    private function collectMissingLocalesForAttribute(
        Attribute $attribute,
        array $valuesByLocale,
        array $localeList,
        string $sku,
        bool $isNameAttribute,
        bool $requireSource,
        ?int $thaiLocaleId,
        array &$missingAttributesByLocaleId,
    ): void {
        $coverage = $this->resolveAttributeCoverage($valuesByLocale, $localeList, $sku, $isNameAttribute, $thaiLocaleId);

        if (empty($coverage['missingLocaleIds']) || ($requireSource && $coverage['sourceLocaleId'] === null)) {
            return;
        }

        foreach ($coverage['missingLocaleIds'] as $localeId) {
            $missingAttributesByLocaleId[$localeId][] = $attribute->id;
        }
    }

    /**
     * ค่าของ locale-based attribute จะถือว่า "missing" เมื่อมันว่างเปล่า
     * หรือ — เฉพาะ pname เท่านั้น — ยังเท่ากับ SKU ที่
     * Product::applySmartDefaults() ตั้งให้ทุก locale ตอนสร้าง/duplicate
     * (เป็นแค่ placeholder ไม่ใช่การแปลจริง) แค่นี้อย่างเดียวยังจับไม่ได้ว่า
     * locale ไหนมีค่าที่แค่ copy ข้อความจริงจาก locale อื่นมาตรงๆ —
     * ดู resolveAttributeCoverage() ที่ห่อฟังก์ชันนี้ไว้พร้อมเช็คเพิ่มเติม
     * ตัวนั้นแหละที่ผู้เรียกควรใช้จริงๆ
     */
    private function isProductValueMissing(?string $value, string $sku, bool $isNameAttribute): bool
    {
        $value = trim((string) $value);
        if ($value === '') {
            return true;
        }

        return $isNameAttribute && strcasecmp($value, $sku) === 0;
    }

    /**
     * หาว่า locale ไหนมี source content จริงๆ ของ attribute นั้น แล้วก็
     * ระบุ locale อื่นๆ ที่เปิดใช้งานอยู่ทั้งหมดที่ยังต้องแปล — ไม่ว่าจะว่าง
     * เปล่า, (เฉพาะ pname) ยังเป็นแค่ placeholder ที่เท่ากับ SKU, หรือเป็นค่า
     * ที่ copy ข้อความ source มาเป๊ะๆ ทุกตัวอักษรโดยไม่เคยถูกแปลจริง
     *
     * ทั้งลำดับความสำคัญของ source locale และการเช็ค "copy มา ไม่ใช่แปล"
     * ใช้ธรรมเนียมเดียวกับที่ ProductRowImporter::sourceLocaleId() วางไว้
     * สำหรับ catalog นี้: ถึงแม้ config('app.locale') จะเป็น 'en' (ค่า
     * default ของ Laravel ที่ไม่มีใครไปแตะ) แต่เนื้อหาจริง — ชื่อ, สเปก,
     * ทุกอย่างที่ import เข้ามา — ส่วนใหญ่เขียนเป็นภาษาไทย และค่า "English"
     * ของ catalog นี้จำนวนมากก็คือข้อความไทยตัวเดียวกันที่ถูก copy ไปใส่
     * ช่อง EN ตรงๆ ไม่เคยถูกแปลจริงเลย (เช็คจากข้อมูลจริงแล้ว: ~96% ของ
     * product มี `pname` เหมือนกันเป๊ะทั้ง en และ th) ถ้าใช้
     * config('app.locale') เป็น source หรือถือว่าค่าที่ไม่ว่างเปล่า = "แปล
     * แล้ว" ทั้งสองแบบจะพลาดเคสนี้ไปเงียบๆ — นี่แหละคือสาเหตุที่ action
     * Translate ข้ามชื่อ product ไปเกือบทุกตัว ทั้งที่รายงาน/action บอกว่า
     * "ไม่มีอะไรขาด"
     *
     * @param  array<int, string|null>  $valuesByLocale  locale_id => ค่าดิบ
     * @param  array<int, array{id: int}>  $localeList
     * @return array{sourceLocaleId: int|null, sourceValue: string, missingLocaleIds: int[]}
     */
    private function resolveAttributeCoverage(array $valuesByLocale, array $localeList, string $sku, bool $isNameAttribute, ?int $thaiLocaleId, ?int $preferredSourceLocaleId = null): array
    {
        $isRealValue = fn (?string $value) => ! $this->isProductValueMissing($value, $sku, $isNameAttribute);

        $sourceLocaleId = null;
        $sourceValue = '';

        // "Save and translate" ส่งภาษาที่ผู้ใช้กำลังแก้อยู่มา — ใช้เป็นต้นทางก่อนภาษาไทย
        // ถ้าฟิลด์นั้นมีค่าจริงในภาษานั้น (ไม่งั้นตกไปใช้ลำดับเดิมด้านล่าง)
        if ($preferredSourceLocaleId !== null && $isRealValue($valuesByLocale[$preferredSourceLocaleId] ?? null)) {
            $sourceLocaleId = $preferredSourceLocaleId;
            $sourceValue = trim($valuesByLocale[$preferredSourceLocaleId]);
        } elseif ($thaiLocaleId !== null && $isRealValue($valuesByLocale[$thaiLocaleId] ?? null)) {
            $sourceLocaleId = $thaiLocaleId;
            $sourceValue = trim($valuesByLocale[$thaiLocaleId]);
        } else {
            foreach ($valuesByLocale as $localeId => $value) {
                if (is_int($localeId) && $isRealValue($value)) {
                    $sourceLocaleId = $localeId;
                    $sourceValue = trim((string) $value);
                    break;
                }
            }
        }

        $missingLocaleIds = [];
        foreach ($localeList as $locale) {
            if ($locale['id'] === $sourceLocaleId) {
                continue;
            }

            $value = $valuesByLocale[$locale['id']] ?? null;
            $isDuplicateOfSource = $sourceValue !== '' && trim((string) $value) === $sourceValue;

            if ($isDuplicateOfSource || $this->isProductValueMissing($value, $sku, $isNameAttribute)) {
                $missingLocaleIds[] = $locale['id'];
            }
        }

        return ['sourceLocaleId' => $sourceLocaleId, 'sourceValue' => $sourceValue, 'missingLocaleIds' => $missingLocaleIds];
    }

    /**
     * คำนวณเปอร์เซ็นต์ความครบถ้วนของการแปลของแต่ละ product สำหรับคอลัมน์
     * "Translation" ในกริด product — ใช้กฎเดียวกับ missingTranslations()
     * (locale-based attribute ทุกตัวที่ถูก assign ให้ family ของ product นั้น;
     * pname นับเสมอต่อให้ไม่มี source เลยก็ตาม, attribute ตัวอื่นนับก็ต่อเมื่อ
     * มีค่าจริงอย่างน้อยหนึ่งค่าให้แปลออกไปได้; scope global/bulk-import ของ
     * ภาษาไทยถือเป็นค่าไทยจริง) แยกเป็น pass ของหน้านี้เองต่างหาก แทนที่จะ
     * ใช้ loop เดิมของ missingTranslations() ซ้ำ เพราะตัวนั้นถูกออกแบบมาให้
     * สแกน catalog *ทั้งหมด* แบบ batch — ซึ่งถูกตรงนั้นเพราะรันแค่ครั้งเดียว
     * ต่อการเปิดดูรายงาน แต่จะสิ้นเปลืองถ้ามาใช้ตรงนี้ที่ index() รันซ้ำทุก
     * ครั้งที่โหลด/sort/filter กริด สำหรับแค่ ~25-100 แถวต่อครั้งเท่านั้น
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, int|null> product_id => เปอร์เซ็นต์ที่แปลแล้ว (0-100) หรือ null ถ้าไม่มีอะไรให้วัด (เปิดใช้แค่ locale เดียว หรือ family ไม่มี locale-based attribute ที่เกี่ยวข้องเลย)
     */
    private function translationCompletenessByProduct(Collection $products): array
    {
        $locales = Locale::active();
        $localeList = $locales->map(fn ($locale) => ['id' => $locale->id])->all();
        if (count($localeList) < 2) {
            return $products->mapWithKeys(fn (Product $p) => [$p->id => null])->all();
        }

        $nameAttributeId = Attribute::idForCode('pname');
        $thaiLocaleId = Locale::idForCode('th');
        $localeBasedAttributeIds = Attribute::where('is_locale_based', true)->pluck('id')->all();

        $familyIds = $products->pluck('family_id')->filter()->unique();
        $familyAttributeIdsByFamily = FamilyAttribute::whereIn('family_id', $familyIds)
            ->whereIn('attribute_id', $localeBasedAttributeIds)
            ->get(['family_id', 'attribute_id'])
            ->groupBy('family_id')
            // .unique() — ด้านล่างวนคำนวณ % ความครบถ้วนของคำแปลจาก list นี้ตรงๆ
            // (ไม่ใช่แค่เช็ค membership) attribute ที่ซ้ำ (คนละ group ของ family
            // เดียวกัน) จะไปถูกนับ 2 ครั้งทำให้ % เพี้ยนถ้าไม่ตัดซ้ำก่อน
            ->map(fn ($rows) => $rows->pluck('attribute_id')->unique()->all());
        $familiesWithAnyAssignment = FamilyAttribute::whereIn('family_id', $familyIds)->pluck('family_id')->unique()->all();

        $rowsByProductAttribute = [];
        if (! empty($localeBasedAttributeIds)) {
            $rows = DB::table('product_values')
                ->whereIn('product_id', $products->pluck('id'))
                ->whereIn('attribute_id', $localeBasedAttributeIds)
                ->whereNull('channel_id')
                ->where(fn ($query) => $query->whereIn('locale_id', $locales->pluck('id'))->orWhereNull('locale_id'))
                ->select('product_id', 'attribute_id', 'locale_id', 'value')
                ->get();
            foreach ($rows as $row) {
                // ดู comment เดียวกันใน missingTranslations() — attribute
                // เดียวกันอาจมีหลายแถวตอนนี้ (คนละ group placement) ถือว่า
                // "มีเนื้อหาแล้ว" ถ้า placement ไหนก็ได้มีค่าจริง ไม่ทับกัน
                // แบบสุ่มตามลำดับ query
                $key = $row->locale_id ?? 'global';
                $existing = $rowsByProductAttribute[$row->product_id][$row->attribute_id][$key] ?? null;
                if ($existing === null || trim((string) $existing) === '') {
                    $rowsByProductAttribute[$row->product_id][$row->attribute_id][$key] = $row->value;
                }
            }
        }

        $result = [];
        foreach ($products as $product) {
            $applicableIds = $familyAttributeIdsByFamily->get($product->family_id);
            if ($applicableIds === null) {
                $applicableIds = in_array($product->family_id, $familiesWithAnyAssignment, true) ? [] : $localeBasedAttributeIds;
            }

            if (empty($applicableIds)) {
                $result[$product->id] = null;

                continue;
            }

            $productRows = $rowsByProductAttribute[$product->id] ?? [];
            $totalChecks = 0;
            $missingChecks = 0;

            foreach ($applicableIds as $attributeId) {
                $isNameAttribute = $attributeId === $nameAttributeId;
                $valuesByLocale = $this->foldGlobalValueIntoThai($productRows[$attributeId] ?? [], $thaiLocaleId);
                $coverage = $this->resolveAttributeCoverage($valuesByLocale, $localeList, $product->sku, $isNameAttribute, $thaiLocaleId);

                if (! $isNameAttribute && $coverage['sourceLocaleId'] === null) {
                    // ไม่มี source ให้ attribute นี้เลยสักที่ — ไม่ใช่ปัญหา
                    // การแปล (ไม่มีอะไรให้แปลออกไปตั้งแต่แรก) เลยไม่นับรวม
                    // เข้าตัวหารด้วย เหมือนกับที่ missingTranslations() ข้าม
                    // ด้วย requireSource
                    continue;
                }

                $checksForAttribute = count($localeList) - ($coverage['sourceLocaleId'] !== null ? 1 : 0);
                $totalChecks += $checksForAttribute;
                $missingChecks += count($coverage['missingLocaleIds']);
            }

            $result[$product->id] = $totalChecks > 0 ? (int) round(($totalChecks - $missingChecks) / $totalChecks * 100) : null;
        }

        return $result;
    }

    /**
     * locale-based attribute id ที่เกี่ยวข้องกับ $familyId — ใช้ข้อจำกัด
     * เดียวกับที่ missingTranslations() ใช้ (แต่ตัวนั้น batch ไว้สำหรับสแกน
     * ทั้ง catalog): เอาเฉพาะ attribute ที่ถูก assign ให้ family นั้นจริงๆ
     * ผ่าน FamilyAttribute โดย fallback ไปใช้ทุก locale-based attribute เมื่อ
     * family ไม่มีการ assign attribute เลยสักตัว เหมือนกับ fallback
     * "ไม่มีการ assign -> โชว์ system attribute ทั้งหมด" ของ edit() ตรงนี้
     * query แยกเป็นรายตัว family (ไม่ batch) เพราะ action translate ด้านล่าง
     * แตะแค่ product เดียวหรือไม่กี่ตัวที่เลือกไว้ชัดเจน ไม่ใช่ทั้ง catalog
     */
    private function applicableLocaleBasedAttributeIds(?int $familyId, Collection $localeBasedAttributeIds): Collection
    {
        $assigned = FamilyAttribute::where('family_id', $familyId)
            ->whereIn('attribute_id', $localeBasedAttributeIds)
            ->pluck('attribute_id');

        if ($assigned->isNotEmpty()) {
            return $assigned;
        }

        $familyHasAnyAssignment = FamilyAttribute::where('family_id', $familyId)->exists();

        return $familyHasAnyAssignment ? collect() : $localeBasedAttributeIds;
    }

    /**
     * สั่งคิวการแปลด้วย AI ให้กับทุก locale-based attribute (ที่เกี่ยวข้องกับ
     * family ของแต่ละ product) ที่ยังขาดค่าจริงในหนึ่ง locale ขึ้นไป — สั่ง
     * AutoTranslateProductValueJob หนึ่งงานต่อหนึ่ง attribute ไม่ใช่ต่อ
     * locale เพราะ AttributeAutoTranslator::fillMissingProductValue() เติม
     * ทุก locale ที่ขาดของ attribute นั้นให้ในคราวเดียวอยู่แล้ว ใช้ร่วมกัน
     * ระหว่าง action "Translate" แบบทีละ product และแบบ bulk บนรายงาน
     * Missing Translations
     *
     * @param  Collection<int, Product>  $products
     * @return array{queued: int, missingWithNoSource: int} queued = จำนวนงานที่
     *                                                      ถูกสั่งจริงๆ; missingWithNoSource = จำนวน attribute ที่มี
     *                                                      locale ขาดอยู่ แต่ไม่มี locale ไหนถืออยู่ที่มีค่าจริงให้แปล
     *                                                      ออกไปได้เลย (locale-based attribute ทุกตัวว่างเปล่า/เป็นแค่
     *                                                      placeholder) — ผู้เรียกใช้ค่านี้แยกกรณี "แปลครบแล้ว" ออกจาก
     *                                                      "ติดอยู่ ต้องพิมพ์ค่าใส่เองก่อน" ตอนที่ queued เป็น 0
     */
    private function queueProductTranslationJobs(Collection $products, ?int $preferredSourceLocaleId = null): array
    {
        // แถวติดตามในแท็บ "งานแปล" หน้า Locales — เปิดตอน dispatch งานแรกจริงเท่านั้น
        // (สั่งแล้วไม่มีอะไรต้องแปลจะได้ไม่มีแถวค้างสถานะ processing ตลอดไป)
        $tracker = null;
        $reference = $products->count() === 1 ? (string) $products->first()->sku : "{$products->count()} products";

        $localeBasedAttributeIds = Attribute::where('is_locale_based', true)->pluck('id');
        $nameAttributeId = Attribute::idForCode('pname');
        $thaiLocaleId = Locale::idForCode('th');
        $localeList = Locale::active()->map(fn ($locale) => ['id' => $locale->id])->all();
        $queued = 0;
        $missingWithNoSource = 0;

        foreach ($products as $product) {
            $applicableAttributeIds = $this->applicableLocaleBasedAttributeIds($product->family_id, $localeBasedAttributeIds);
            if ($applicableAttributeIds->isEmpty()) {
                continue;
            }

            // รวมแถวที่ locale_id เป็น NULL ด้วย (scope global/bulk-import
            // ที่จะถูก fold เข้ากับภาษาไทยด้านล่าง) — ไม่ใช่แค่แถวของ
            // locale ที่เปิดใช้งานอยู่เท่านั้น ดู docblock ของ
            // foldGlobalValueIntoThai()
            $valuesByAttribute = ProductValue::where('product_id', $product->id)
                ->whereIn('attribute_id', $applicableAttributeIds)
                ->whereNull('channel_id')
                ->get(['attribute_id', 'locale_id', 'value'])
                ->groupBy('attribute_id');

            foreach ($applicableAttributeIds as $attributeId) {
                $rawValuesByLocale = [];
                foreach ($valuesByAttribute->get($attributeId) ?? [] as $row) {
                    $rawValuesByLocale[$row->locale_id ?? 'global'] = $row->value;
                }
                $valuesByLocale = $this->foldGlobalValueIntoThai($rawValuesByLocale, $thaiLocaleId);
                $isNameAttribute = $attributeId === $nameAttributeId;

                $coverage = $this->resolveAttributeCoverage($valuesByLocale, $localeList, $product->sku, $isNameAttribute, $thaiLocaleId, $preferredSourceLocaleId);
                if (empty($coverage['missingLocaleIds'])) {
                    continue;
                }

                if ($coverage['sourceLocaleId'] === null || $coverage['sourceValue'] === '') {
                    $missingWithNoSource++;

                    continue;
                }

                $tracker ??= JobTracker::openTranslation('products', $reference, auth()->id());
                $tracker->noteTranslationQueued();
                AutoTranslateProductValueJob::dispatch($product->id, $attributeId, $coverage['sourceLocaleId'], $coverage['sourceValue'], $tracker->id);
                $queued++;
            }
        }

        return ['queued' => $queued, 'missingWithNoSource' => $missingWithNoSource];
    }

    /**
     * แอ็กชัน "Translate" ของแต่ละสินค้า บนหน้ารายงาน Missing Translations
     */
    public function queueMissingTranslations(Product $product): RedirectResponse
    {
        $result = $this->queueProductTranslationJobs(collect([$product]));

        if ($result['queued'] > 0) {
            return back()->with('success', "Queued {$result['queued']} field(s) for translation.");
        }

        return back()->with(
            $result['missingWithNoSource'] > 0 ? 'error' : 'success',
            $result['missingWithNoSource'] > 0
                ? 'Nothing to translate — no source value found in any language yet. Type a value into at least one language first.'
                : 'This product is already fully translated.'
        );
    }

    /**
     * แอ็กชัน "Translate selected" แบบ bulk บนหน้ารายงาน Missing Translations —
     * เวลาติ๊กเลือกสินค้าในรายงานแล้วกดปุ่มนี้ จะส่ง product id ที่ติ๊กไว้มาที่นี่
     */
    public function queueMissingTranslationsBulk(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        $products = Product::whereIn('id', $validated['product_ids'])->get(['id', 'sku', 'family_id']);
        $result = $this->queueProductTranslationJobs($products);

        return back()->with('success', "Queued {$result['queued']} field(s) for translation across {$products->count()} product(s).");
    }

    /**
     * ค้นหาว่าสินค้าอยู่ในหมวดหมู่ไหนบ้าง โดยใช้ SKU (หรือบางส่วนของ SKU) —
     * ทุกสินค้าที่ `sku` ตรงกับที่ค้นหา จะคืนพาธเต็มตั้งแต่ root ไปจนถึง leaf
     * ของทุกหมวดหมู่ที่ผูกอยู่ผ่าน `product_category` ไม่ใช่แค่หมวดแม่ตัวบนสุด
     */
    public function categoryPathBySku(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'min:1'],
        ]);

        $products = Product::where('sku', 'ilike', '%'.$validated['sku'].'%')->get(['id', 'sku']);

        $names = $this->resolveProductNamesInCurrentLocale($products->pluck('id'));

        $productCategoryIds = DB::table('product_category')
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['product_id', 'category_id'])
            ->groupBy('product_id');

        $categoriesById = Category::all(['id', 'code', 'name', 'parent_id'])->keyBy('id');

        $buildPath = function (int $categoryId) use ($categoriesById): array {
            $path = [];
            $category = $categoriesById->get($categoryId);

            while ($category) {
                array_unshift($path, ['id' => $category->id, 'code' => $category->code, 'name' => $category->name]);
                $category = $category->parent_id ? $categoriesById->get($category->parent_id) : null;
            }

            return $path;
        };

        // ถ้าสินค้าถูกติ๊กหลายระดับในหมวดหมู่สายเดียวกัน (ตัวเลือกหมวดหมู่จะ
        // auto-check ทุกหมวดแม่ขึ้นไปจนถึง root ให้เอง) ถ้าไม่กรองออกก็จะโชว์
        // พาธซ้ำๆ หลายบรรทัด ซึ่งเป็นแค่พาธเดิมที่สั้นกว่ากันไปเรื่อยๆ เอาจริงๆ
        // แค่หมวดที่ลึกที่สุดในแต่ละสายก็พอแล้ว เพราะพาธของมันมีหมวดแม่ครบอยู่แล้ว
        // เลยต้องตัด id ที่เป็นหมวดแม่ของหมวดอื่นทิ้งไป
        $ancestorIdsOf = function (int $categoryId) use ($categoriesById): array {
            $ids = [];
            $category = $categoriesById->get($categoryId);
            while ($category?->parent_id) {
                $ids[] = $category->parent_id;
                $category = $categoriesById->get($category->parent_id);
            }

            return $ids;
        };

        $results = $products->map(function (Product $product) use ($names, $productCategoryIds, $buildPath, $ancestorIdsOf) {
            $categoryIds = $productCategoryIds->get($product->id, collect())->pluck('category_id')->map(fn ($id) => (int) $id);
            $allAncestorIds = $categoryIds->flatMap($ancestorIdsOf)->unique();
            $leafCategoryIds = $categoryIds->diff($allAncestorIds);

            return [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => ($names[$product->id] ?? null) ?: $product->sku,
                'categories' => $leafCategoryIds->map(fn ($id) => $buildPath($id))->values(),
            ];
        })->values();

        return response()->json([
            'query' => $validated['sku'],
            'results' => $results,
        ]);
    }

    /**
     * "ส่งออกด่วน" ของตาราง product — เข้าคิว (QuickExportProductsJob) แล้วแจ้งที่กระดิ่งเมื่อไฟล์
     * พร้อม เดิมสร้างไฟล์ใน request เลย ไฟล์ทั้งระบบ (~730 คอลัมน์) เกิน max_execution_time
     * export เฉพาะแถวที่ติ๊กไว้ถ้ามี ไม่งั้นตามฟิลเตอร์ค้นหาปัจจุบัน (ดู ProductQuickExporter)
     */
    public function quickExport(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'format' => ['required', 'in:csv,xls,xlsx'],
            'ids' => ['nullable', 'array'],
            'ids.*' => ['integer'],
            'search' => ['nullable', 'string'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string'],
            'types' => ['nullable', 'array'],
            'types.*' => ['in:simple,configurable'],
            'category_id' => ['nullable', 'integer'],
        ]);

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => 'quick_export',
            // 'pending' ตามที่ import/export อื่นใช้ — หน้า Job Tracker poll/แสดง loading เฉพาะ pending/processing
            'status' => 'pending',
            'user_id' => $request->user()?->id,
        ]);

        // locale ของหน้าจอผู้ใช้ — worker รันด้วย APP_LOCALE หัวคอลัมน์จะได้เป็นภาษาที่ผู้ใช้เห็น
        QuickExportProductsJob::dispatch($tracker->id, $validated + ['locale' => app()->getLocale()]);

        return back()
            ->with('success', __('Preparing your export file — you will be notified (bell icon) when it is ready to download.'))
            ->with('flash_link', JobTracker::downloadQueueLink($request->user()));
    }

    /**
     * The products list's own filters on top of GridManager's (name / attribute values are EAV, the
     * category comes from the categories page's count link, Delete is hidden unless filtered for) —
     * shared by index() and the "export what the list shows" scope of exportData().
     */
    private function applyListFilters($query, array $filtersInput, mixed $attributeFilters, mixed $categoryId): void
    {
        $nameAttributeId = Attribute::idForCode('pname');

        $nameValue = $filtersInput['name'] ?? null;
        if ($nameValue !== null && $nameValue !== '' && $nameAttributeId) {
            $query->whereHas('values', function ($q) use ($nameAttributeId, $nameValue) {
                $q->where('attribute_id', $nameAttributeId)->where('value', 'ilike', "%{$nameValue}%");
            });
        }

        foreach ((array) $attributeFilters as $filter) {
            $attributeId = $filter['attribute_id'] ?? null;
            $value = $filter['value'] ?? null;
            if (! $attributeId || $value === null || $value === '') {
                continue;
            }

            $query->whereHas('values', function ($q) use ($attributeId, $value) {
                $q->where('attribute_id', $attributeId)->where('value', 'ilike', '%'.$value.'%');
            });
        }

        // มาจากตัวเลขจำนวนสินค้าที่กดได้ในหน้ารายการ Categories (ดู
        // resources/js/pages/catalog/categories/index.tsx) — ไม่ใช่
        // column filter ของ GridManager เพราะ `categories` เป็นความสัมพันธ์
        // many-to-many (pivot table product_category) ไม่ใช่คอลัมน์จริงบน
        // `products`
        if ($categoryId) {
            $query->whereHas('categories', fn ($q) => $q->where('categories.id', $categoryId));
        }

        // สินค้าสถานะ Delete ซ่อนจากรายการโดยตั้งต้น — จะโผล่ก็ต่อเมื่อกรอง
        // "Product Status" เองเท่านั้น (filters[status] ถูก applyFilters()
        // ของ GridManager จัดการให้แล้วเป็น exact match)
        if (($filtersInput['status'] ?? '') === '') {
            $query->where('status', '!=', Product::STATUS_DELETE);
        }
    }

    /**
     * ส่งออกจากหน้าลิสต์สินค้า — ไฟล์เดียวกับ "ไฟล์ตัวอย่างพร้อมข้อมูลกลุ่มนี้" ของหน้านำเข้า
     * (คอลัมน์เดียวกัน แก้แล้วนำเข้ากลับได้) เลือกได้อย่างเดียวว่ากลุ่มสินค้าไหน หรือทั้งหมด
     * เข้าคิว BuildImportSampleDataJob (config_code product_export) แล้วแจ้งที่กระดิ่ง
     */
    public function exportData(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'format' => ['required', Rule::in(['csv', 'xlsx'])],
            // products = the rows ticked in the list; filter = every row the list's current search / filters show
            'scope' => ['required', Rule::in(['all_groups', 'groups', 'products', 'filter'])],
            'categories' => ['required_if:scope,groups', 'array'],
            'categories.*' => ['integer'],
            'products' => ['required_if:scope,products', 'array', 'max:50000'],
            'products.*' => ['integer'],
            'search' => ['nullable', 'string'],
            'filters' => ['nullable', 'array'],
            'attribute_filters' => ['nullable', 'array'],
            'category_id' => ['nullable', 'integer'],
            // the list's column header filters (f[key]), as the list applies them
            'f' => ['nullable', 'array'],
        ]);

        // the list's rows are resolved now (what the user is looking at), not when the job runs
        $productIds = match ($validated['scope']) {
            'products' => array_values(array_unique(array_map('intval', $validated['products']))),
            'filter' => $this->exportListedIds($request, $validated),
            default => [],
        };

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => 'product_export',
            'status' => 'pending',
            'user_id' => $request->user()?->id,
        ]);

        BuildImportSampleDataJob::dispatch($tracker->id, [
            'format' => $validated['format'],
            'family' => null,
            // both list scopes reach the job as a list of product ids
            'scope' => in_array($validated['scope'], ['products', 'filter'], true) ? 'products' : $validated['scope'],
            'categories' => array_map('intval', $validated['categories'] ?? []),
            'products' => $productIds,
            'scope_families' => [],
            'locale' => app()->getLocale(),
        ]);

        // the "Creating file…" dialog posts with fetch and polls ownFileStatus
        if ($request->wantsJson()) {
            return response()->json([
                'tracker_id' => $tracker->id,
                'status_url' => route('importExport.jobs.ownFileStatus', $tracker, false),
            ]);
        }

        return back()
            ->with('success', __('Preparing your export file — you will be notified (bell icon) when it is ready to download.'))
            ->with('flash_link', JobTracker::downloadQueueLink($request->user()));
    }

    /** ลิงก์ดาวน์โหลดจากการแจ้งเตือนของ exportData() — เฉพาะเจ้าของงาน */
    public function downloadExportData(Request $request, JobTracker $jobTracker): StreamedResponse
    {
        abort_unless(
            $jobTracker->config_code === 'product_export'
                && $jobTracker->user_id === $request->user()?->id
                && $jobTracker->status === 'completed'
                && $jobTracker->result_file_path
                && Storage::disk('local')->exists($jobTracker->result_file_path),
            404
        );

        return Storage::disk('local')->download($jobTracker->result_file_path, basename($jobTracker->result_file_path));
    }

    /** ต้นไม้หมวดหมู่สำหรับตัวเลือกกลุ่มสินค้าของ dialog ส่งออก */
    public function exportCategoryTree(): JsonResponse
    {
        return response()->json(Category::treeArray());
    }

    /**
     * ลิงก์ดาวน์โหลดจากการแจ้งเตือนของ QuickExportProductsJob — เฉพาะเจ้าของงานเท่านั้น
     */
    public function downloadQuickExport(Request $request, JobTracker $jobTracker): StreamedResponse
    {
        abort_unless(
            $jobTracker->config_code === 'quick_export'
                && $jobTracker->user_id === $request->user()?->id
                && $jobTracker->status === 'completed'
                && $jobTracker->result_file_path
                && Storage::disk('local')->exists($jobTracker->result_file_path),
            404
        );

        return Storage::disk('local')->download($jobTracker->result_file_path, basename($jobTracker->result_file_path));
    }

    private function formatAttributeValue(Attribute $attribute, ?string $rawValue): mixed
    {
        return AttributeValueFormatter::format($attribute, $rawValue);
    }

    /**
     * ลบไฟล์บน public disk ที่ถูกตัดออกจากการเปลี่ยนแปลงค่าจริงๆ
     * ค่าแบบ image/file เป็น path string เดี่ยวๆ ดังนั้นแค่มีการเปลี่ยนค่าก็ลบ
     * ไฟล์เก่าทิ้งไปเลย ส่วนค่าแบบ gallery/video เป็น array ของ path เข้ารหัสแบบ
     * JSON (video รองรับหลายไฟล์เหมือน gallery แล้ว — ดู MAX_VIDEO_COUNT) และ
     * frontend เปิดให้ผู้ใช้เก็บของเดิมส่วนใหญ่ไว้ พร้อมเพิ่ม/ลบทีละไฟล์ได้ — เลย
     * จะลบเฉพาะ path ที่มีอยู่ใน $oldValue แต่ไม่มีใน $newValue เท่านั้น
     * แทนที่จะลบชุดเก่าทั้งหมด
     */
    private function deleteRemovedAttributeFiles(Attribute $attribute, string $oldValue, ?string $newValue): void
    {
        if (in_array($attribute->type, ['gallery', 'video'], true)) {
            // video เพิ่งมาเป็น array ทีหลัง (เดิมเป็น path string เดี่ยวๆ มาตลอด)
            // — ค่าเก่าที่มีอยู่แล้วในระบบตอนนี้เลย "ไม่ใช่" JSON เลย ห่อเป็น
            // array ตัวเดียวแทนที่จะปล่อยให้ json_decode คืน null (=> ไม่ลบไฟล์
            // เก่าเลยตอนแก้ไขครั้งแรกหลังอัปเดตฟีเจอร์นี้)
            $oldPaths = json_decode($oldValue, true);
            if (! is_array($oldPaths)) {
                $oldPaths = $oldValue !== '' ? [$oldValue] : [];
            }
            $newPaths = $newValue !== null ? json_decode($newValue, true) : [];
            if (! is_array($newPaths)) {
                $newPaths = $newValue ? [$newValue] : [];
            }
            $removedPaths = array_diff($oldPaths, $newPaths);

            foreach ($removedPaths as $path) {
                if ($path) {
                    Storage::disk('public')->delete($path);
                }
            }

            return;
        }

        Storage::disk('public')->delete($oldValue);
    }

    /**
     * เช็คความยาว (≤5 นาที) และขนาด (≥480×480px) ของไฟล์สำหรับ attribute type
     * `video` — Laravel validator ไม่มี rule สำเร็จรูปให้ทั้งสองอย่างนี้ และการ
     * จะอ่านค่าพวกนี้ได้ต้องแกะ metadata ของไฟล์ MP4 จริงๆ ซึ่ง getID3
     * (james-heinrich/getid3 เป็น PHP ล้วนๆ ไม่ต้องพึ่ง ffmpeg binary) อ่านให้
     * โดยตรงจากไฟล์บนดิสก์เลย จะคืนข้อความแจ้งผู้ใช้ตามเงื่อนไขแรกที่ผิดพลาด
     * หรือคืน null ถ้าไฟล์ผ่านเกณฑ์ทั้งหมด
     *
     * ทำงานคู่กับการเช็คฝั่ง client ใน edit.tsx (ใช้ metadata จาก <video> ของ
     * browser) ซึ่งจะเช็คก่อนและดักไฟล์ที่ผิดเงื่อนไขได้ส่วนใหญ่ก่อนที่จะถูกส่งมา
     * ด้วยซ้ำ แต่ตัวนี้คือด่านสุดท้ายที่ดักรีเควสต์ที่ยิงตรงมาที่ endpoint
     * (ข้าม UI ไปเลย) ไม่ให้หลุดผ่านไปได้
     */
    private function validateVideoConstraints(UploadedFile $file): ?string
    {
        $info = (new \getID3)->analyze($file->getRealPath());

        $duration = $info['playtime_seconds'] ?? null;
        if ($duration !== null && $duration > 300) {
            return 'Video must be 5 minutes or shorter.';
        }

        $width = $info['video']['resolution_x'] ?? null;
        $height = $info['video']['resolution_y'] ?? null;
        if ($width !== null && $height !== null && ($width < 480 || $height < 480)) {
            return 'Video must be at least 480x480px.';
        }

        return null;
    }

    /**
     * เช็คขนาดขั้นต่ำของไฟล์สำหรับ attribute type `image`/`gallery` —
     * ใช้แนวคิดและรูปแบบเดียวกับ validateVideoConstraints() ด้านบน แต่ใช้
     * getimagesize() (มีมากับ PHP อยู่แล้ว ไม่ต้องพึ่ง dependency เพิ่มแค่เพื่อ
     * เช็คขนาด) แทน getID3 ฟังก์ชันนี้จะถูกเรียกก็ต่อเมื่อ rule `image` ของ
     * Laravel ผ่านมาแล้วเท่านั้น ดังนั้น $file ที่ได้จะเป็นไฟล์รูปจริงที่อ่านได้เสมอ
     */
    private function validateImageConstraints(UploadedFile $file): ?string
    {
        $size = @getimagesize($file->getRealPath());
        [$width, $height] = $size !== false ? $size : [null, null];

        if ($width !== null && $height !== null && ($width < self::MIN_IMAGE_DIMENSION || $height < self::MIN_IMAGE_DIMENSION)) {
            return sprintf('Image must be at least %dx%dpx.', self::MIN_IMAGE_DIMENSION, self::MIN_IMAGE_DIMENSION);
        }

        return null;
    }

    /**
     * รายการ attribute ที่ใช้กำหนดแกน variant ของสินค้าแบบ configurable ได้
     * (ต้องมี options ให้เลือก) แต่ละตัวจะพ่วง family_ids มาด้วย เพื่อให้ตัวเลือก
     * variant-attribute ในหน้า Create/Edit จำกัดตัวเองให้เหลือแค่ attribute ที่
     * ถูก assign ให้ family ที่เลือกไว้จริงๆ — ไม่งั้นจะมีตัวเลือกที่ไม่เกี่ยวกับ
     * family ของสินค้าโผล่มาแบบเงียบๆ และไม่โผล่ในกลุ่ม attribute ที่กรองตาม
     * family ของหน้า Edit
     */
    private function configurableAttributeOptions()
    {
        return Attribute::with(['options', 'families:id'])
            ->has('options')
            // Product Type (producttype) มีปุ่มเลือกเป็นของตัวเองแล้ว (ดู
            // $productTypeAttribute ใน create()/buildProductFormProps())
            // ไม่ควรโผล่ในตัวเลือกของ variant-attribute picker ด้วย — ไม่มีใคร
            // อยากได้ variant สินค้าแยกตาม "Hand Tools vs Power Tools"
            ->where('code', '!=', self::PRODUCT_TYPE_ATTRIBUTE_CODE)
            ->select('id', 'code', 'name', 'type')
            ->get()
            ->map(function (Attribute $attribute) {
                $attribute->family_ids = $attribute->families->pluck('id');

                return $attribute;
            });
    }

    /**
     * แอตทริบิวต์ "Product Type" (producttype) แบบเดี่ยว พร้อม options ที่ mirror
     * มาจาก master `product_types` (ดู MasterAttributeOptionSync) — ใช้ทั้งหน้า
     * Create (เลือกตอนสร้างสินค้าใหม่ได้เลย) และหน้า Edit (แผง Product Info)
     */
    private function productTypeAttributeFor(?User $user = null): ?Attribute
    {
        $attr = Attribute::with('options')->where('code', self::PRODUCT_TYPE_ATTRIBUTE_CODE)->first();
        if (! $attr) {
            return null;
        }
        if ($user && ! $this->canUserViewAttribute($user, $attr)) {
            return null;
        }
        $attr->editable = $user ? $this->canUserEditAttribute($user, $attr) : true;
        $this->decorateOptionsWithMappedPlatforms($attr);

        return $attr;
    }

    public function create(): Response
    {
        $attributes = $this->configurableAttributeOptions();

        return Inertia::render('catalog/products/create', [
            'attributes' => $attributes,
            'productTypeAttribute' => $this->productTypeAttributeFor(auth()->user()),
        ]);
    }

    /**
     * Trim ค่า sku ทั้งของสินค้าหลักและทุก variant ก่อน validate — กันช่องว่าง
     * หน้า/หลังที่หลุดมาจาก copy-paste (ฝั่ง frontend เองก็ trim ตอน blur แล้ว
     * แต่ backend ต้อง trim ซ้ำเผื่อมี request ตรงๆ ที่ไม่ผ่าน UI นี้)
     */
    private function trimSkuInputs(Request $request): void
    {
        $request->merge(['sku' => trim((string) $request->input('sku', ''))]);

        $variants = (array) $request->input('variants', []);
        foreach ($variants as $index => $variant) {
            $variants[$index]['sku'] = trim((string) ($variant['sku'] ?? ''));
        }
        $request->merge(['variants' => $variants]);
    }

    public function store(Request $request): RedirectResponse
    {
        $productTypeAttributeId = Attribute::where('code', self::PRODUCT_TYPE_ATTRIBUTE_CODE)->value('id');

        $this->trimSkuInputs($request);

        $validator = Validator::make($request->all(), [
            'sku' => ['required', 'string', 'max:100', 'regex:'.self::SKU_REGEX, 'unique:products,sku'],
            // ไม่มี family_id/category_id ให้เลือกตอนสร้างสินค้าแล้ว (เอาออกตาม
            // ที่ user ขอ) — สินค้าใหม่จะยังไม่มีตระกูล/กลุ่มสินค้าจนกว่าจะไปเลือก
            // กลุ่มสินค้าที่หน้าแก้ไข (ผ่านแอตทริบิวต์ productgroupname ในแผง
            // "Master Categories" — ดู products/edit.tsx) ระหว่างนั้น
            // effectiveFamilyIds() จะคืน [] ว่างเปล่า เลยยังไม่มีฟิลด์ attribute
            // ไหนให้กรอกเลยนอกจาก SKU (ดู buildProductFormProps())
            'type' => ['required', 'in:simple,configurable'],
            'enabled' => ['required', 'boolean'],
            'show_on_home' => ['sometimes', 'boolean'],
            // ประเภทสินค้า (producttype attribute — mirror จาก master
            // product_types) เลือกได้เลยตอนสร้าง แต่ไม่บังคับ — ยังไม่ผูก
            // ProductValue ตัวนี้จนกว่าจะบันทึกสำเร็จ (ดูด้านล่าง)
            'product_type_code' => [
                'nullable', 'string', 'max:255',
                $productTypeAttributeId ? Rule::exists('attribute_options', 'code')->where('attribute_id', $productTypeAttributeId) : 'string',
            ],
            'configurable_attributes' => ['nullable', 'array'],
            'configurable_attributes.*' => ['integer', 'exists:attributes,id'],
            'variants' => ['nullable', 'array'],
            // 'distinct' ดัก SKU ของ variant สองแถวที่ generate มาชนกันเอง ส่วน
            // notIn ดัก SKU ของ variant ที่ไปชนกับ SKU ของสินค้าแม่เอง — ทั้งสอง
            // เคสนี้เมื่อก่อนหลุดผ่าน `unique:products,sku` ไปได้ (เพราะมันเช็ค
            // แค่แถวที่บันทึกลง DB ไปแล้ว) แล้วไปชนกับ unique constraint ของ DB
            // ตรงๆ ในลูปด้านล่าง ทำให้เกิด QueryException ดิบๆ (500) แทนที่จะเป็น
            // validation error ที่อ่านรู้เรื่อง
            'variants.*.sku' => [
                'required_if:type,configurable',
                'string',
                'max:100',
                'regex:'.self::SKU_REGEX,
                'distinct',
                'unique:products,sku',
                Rule::notIn([$request->input('sku')]),
            ],
            'variants.*.price' => ['nullable', 'numeric'],
            'variants.*.qty' => ['nullable', 'integer'],
            'variants.*.attributes' => ['nullable', 'array'],
        ], [
            'sku.regex' => 'SKU may only contain letters, numbers, dashes (-) and underscores (_).',
            'variants.*.sku.regex' => 'SKU may only contain letters, numbers, dashes (-) and underscores (_).',
        ]);

        // variants.*.attributes เป็น associative map ที่ key คือ attribute id
        // (`{attributeId: value}`) ซึ่ง rule แบบ dot-notation ของ Laravel เช็คแค่
        // "value" ไม่ได้เช็ค "key" — ถ้า attribute id ที่ส่งมาไม่มีจริง เมื่อก่อน
        // จะไปชนกับ FK constraint ของ product_values.attribute_id ตรงๆ ทำให้
        // เกิด raw 500 แทนที่จะเป็น validation error
        $validator->after(function ($validator) use ($request) {
            $validAttributeIds = null;

            foreach ((array) $request->input('variants', []) as $index => $variant) {
                $attributeIds = array_keys((array) ($variant['attributes'] ?? []));
                if (empty($attributeIds)) {
                    continue;
                }

                $validAttributeIds ??= Attribute::pluck('id')->map(fn ($id) => (string) $id)->all();
                $unknown = array_diff(array_map('strval', $attributeIds), $validAttributeIds);

                foreach ($unknown as $badId) {
                    $validator->errors()->add("variants.{$index}.attributes", "Unknown attribute id \"{$badId}\".");
                }
            }
        });

        $validated = $validator->validate();

        $parentProduct = null;

        DB::transaction(function () use ($validated, $request, &$parentProduct) {
            $parentProduct = Product::create([
                'sku' => $validated['sku'],
                'type' => $validated['type'],
                // สินค้าใหม่เริ่มที่สถานะ New เสมอ (Product::$attributes) — เผยแพร่ได้เฉพาะ Active
                'enabled' => $validated['enabled'] && Product::canPublishWithStatus(Product::STATUS_NEW),
                'show_on_home' => $validated['show_on_home'] ?? false,
                'configurable_attributes' => $validated['configurable_attributes'] ?? null,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);

            $parentProduct->applySmartDefaults();

            $productTypeCode = trim((string) ($validated['product_type_code'] ?? ''));
            if ($productTypeCode !== '') {
                $productTypeAttributeId = Attribute::where('code', self::PRODUCT_TYPE_ATTRIBUTE_CODE)->value('id');
                if ($productTypeAttributeId) {
                    ProductValue::create([
                        'product_id' => $parentProduct->id,
                        'attribute_id' => $productTypeAttributeId,
                        'channel_id' => null,
                        'locale_id' => null,
                        'value' => $productTypeCode,
                    ]);
                }
            }

            if ($validated['type'] === 'configurable' && ! empty($validated['variants'])) {
                $priceAttr = Attribute::where('code', 'price')->first();
                $qtyAttr = Attribute::where('code', 'qty')->first();

                foreach ($validated['variants'] as $variantData) {
                    $childProduct = Product::create([
                        'sku' => $variantData['sku'],
                        'parent_id' => $parentProduct->id,
                        'family_id' => $parentProduct->family_id,
                        'type' => 'simple',
                        'enabled' => $parentProduct->enabled,
                        'show_on_home' => $parentProduct->show_on_home,
                        'created_by' => $request->user()?->id,
                        'updated_by' => $request->user()?->id,
                    ]);

                    $childProduct->applySmartDefaults();

                    // updateOrCreate (ไม่ใช่ create) — applySmartDefaults() เขียน pid/pname ไปแล้ว และ
                    // attributes ของ combination อาจซ้ำกับ price/qty ได้ ถ้า create ซ้ำ scope เดิมจะชน
                    // uq_product_values_scope เป็น 500
                    $variantScope = fn ($attributeId) => [
                        'product_id' => $childProduct->id,
                        'attribute_id' => $attributeId,
                        'attribute_group_id' => null,
                        'channel_id' => null,
                        'locale_id' => null,
                    ];

                    // บันทึกราคา
                    if ($priceAttr && isset($variantData['price']) && $variantData['price'] !== '') {
                        ProductValue::updateOrCreate($variantScope($priceAttr->id), ['value' => (string) $variantData['price']]);
                    }

                    // บันทึกจำนวน
                    if ($qtyAttr && isset($variantData['qty']) && $variantData['qty'] !== '') {
                        ProductValue::updateOrCreate($variantScope($qtyAttr->id), ['value' => (string) $variantData['qty']]);
                    }

                    // บันทึก attribute ของ combination (เช่น รหัส/ID ของสี, ไซซ์)
                    if (! empty($variantData['attributes'])) {
                        foreach ($variantData['attributes'] as $attrId => $attrVal) {
                            if ($attrVal !== null && $attrVal !== '') {
                                ProductValue::updateOrCreate($variantScope($attrId), ['value' => (string) $attrVal]);
                            }
                        }
                    }
                }

                $newVariantValues = $this->variantValueSnapshot($parentProduct);
                $this->recordProductValueChanges($parentProduct, [], $newVariantValues, 'variant_values_updated');
            }
        });

        // ต่างจาก update()/destroy() ตรงที่ตอนสร้างสินค้าใหม่จะไม่มีการยิง
        // websocket push ของ ProductDataChanged (สินค้าที่เพิ่งสร้างจะมีความ
        // หมายก็ต่อเมื่อค้นเจอ/แก้ไขได้จริงๆ เท่านั้น) แต่ storefront cache
        // ก็ยังต้องรู้เรื่องนี้อยู่ดี — ดูที่ Product::bumpStorefrontVersion()
        Product::bumpStorefrontVersion();

        // พาผู้ใช้ไปหน้า Edit เลย — เพราะฟอร์ม Create เก็บแค่ SKU/family/type/
        // variants เท่านั้น ถ้าไม่ทำแบบนี้ผู้ใช้ต้องไปหาสินค้าที่เพิ่งสร้างเองในตาราง
        // ก่อนถึงจะเริ่มใส่เนื้อหาจริงๆ ได้ (ชื่อ, รูป, หมวดหมู่, ...) จะกลับไปหน้า
        // index แทนก็ต่อเมื่อ role นั้นสร้างสินค้าได้แต่แก้ไขไม่ได้เท่านั้น
        $user = $request->user();
        if ($user && $user->hasPermission('products', 'edit_products')) {
            return to_route('catalog.products.edit', $parentProduct)->with('success', 'Product created successfully.');
        }

        return to_route('catalog.products.index')->with('success', 'Product created successfully.');
    }

    /**
     * สร้างสินค้าใหม่โดย copy จากสินค้าเดิม: family/type/ค่า attribute/หมวดหมู่
     * เหมือนกันหมด แต่ใช้ SKU ใหม่ที่ผู้ใช้กรอกมา (ต้องไม่ซ้ำ) จะเริ่มต้นเป็นสถานะ
     * disabled เสมอ (ไม่ว่าตัวต้นฉบับจะเปิดหรือปิดอยู่ก็ตาม) เพื่อไม่ให้สินค้า
     * ที่ยังไม่ได้ตรวจสอบดันไปออนไลน์โดยไม่ตั้งใจภายใต้ SKU ที่สอง — ผู้ใช้ต้อง
     * ไปตรวจสอบ/ปรับแก้ที่หน้า Edit เอง (ซึ่งจะพาไปที่นั่นต่อ) แล้วค่อยเปิดใช้งาน
     * เอง ถ้าเป็นสินค้าแบบ configurable ก็จะ copy variant ไปด้วย โดยแต่ละตัว
     * ถูก duplicate ด้วยวิธีเดียวกันแล้วผูก parent ใหม่ให้เป็นสินค้าที่เพิ่งสร้าง
     */
    public function duplicate(Request $request, Product $product): RedirectResponse
    {
        // "Save as Template" (products/edit.tsx) เรียก endpoint เดียวกันนี้ด้วย
        // as_template=true — ต่างจาก Duplicate ปกติตรงที่ไม่ copy ค่า attribute/
        // หมวดหมู่ใดๆ มาจากต้นฉบับเลย (ดู copyValues ที่ copyProductData()
        // ด้านล่าง) ได้แค่ "โครงสร้างเปล่าๆ" (family/type/configurable_attributes
        // — กำหนดว่ามีฟิลด์ไหนให้กรอกบ้าง) ไม่ใช่ "สำเนาที่มีข้อมูลติดมาด้วย"
        $asTemplate = $request->boolean('as_template');

        // ผู้ใช้ต้องกรอก SKU ของสินค้าใหม่เองใน dialog ก่อนทำสำเนา/เทมเพลต (เดิม
        // auto-generate เป็น "{sku}-copy_N" ซึ่งต้องไปแก้ทีหลังที่หน้า Edit ทุกครั้ง)
        // — rule ชุดเดียวกับ store() ส่วน dialog เองก็เช็คซ้ำล่วงหน้าผ่าน checkSku()
        // แล้ว แต่ต้องเช็คซ้ำที่นี่อีกรอบเผื่อมีคนแย่ง SKU เดียวกันไประหว่างนั้น
        $request->merge(['sku' => trim((string) $request->input('sku', ''))]);
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:100', 'regex:'.self::SKU_REGEX, 'unique:products,sku'],
        ], [
            'sku.regex' => 'SKU may only contain letters, numbers, dashes (-) and underscores (_).',
            'sku.unique' => 'This SKU is already in use.',
        ]);

        $duplicate = DB::transaction(function () use ($product, $request, $asTemplate, $validated) {
            try {
                $newProduct = Product::create([
                    'sku' => $validated['sku'],
                    'family_id' => $product->family_id,
                    'type' => $product->type,
                    'enabled' => false,
                    'configurable_attributes' => $product->configurable_attributes,
                    'created_by' => $request->user()?->id,
                    'updated_by' => $request->user()?->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                // มีคนเอา SKU นี้ไปใช้ระหว่างที่ validate ผ่านแล้ว
                throw ValidationException::withMessages(['sku' => 'This SKU is already in use.']);
            }

            $this->copyProductData($product, $newProduct, copyValues: ! $asTemplate);

            if (strtolower($product->type) === 'configurable') {
                foreach (Product::where('parent_id', $product->id)->get() as $variant) {
                    // SKU ของ variant ตั้งตาม SKU ใหม่ของสินค้าแม่: ถ้า variant เดิม
                    // ขึ้นต้นด้วย "{sku แม่เดิม}-" ก็สลับ prefix เป็น SKU ใหม่ (เช่น
                    // OLD-RED -> NEW-RED) ไม่งั้นต่อท้าย SKU ใหม่ด้วย SKU variant เดิม
                    $oldPrefix = $product->sku.'-';
                    $suffix = str_starts_with($variant->sku, $oldPrefix)
                        ? substr($variant->sku, strlen($oldPrefix))
                        : $variant->sku;
                    $variantSku = $newProduct->sku.'-'.$suffix;

                    $createVariant = fn (string $sku) => Product::create([
                        'sku' => $sku,
                        'parent_id' => $newProduct->id,
                        'family_id' => $variant->family_id,
                        'type' => 'simple',
                        'enabled' => false,
                        'created_by' => $request->user()?->id,
                        'updated_by' => $request->user()?->id,
                    ]);

                    // ชนกับ SKU ที่มีอยู่แล้ว (หรือยาวเกิน) ค่อย fallback ไปเลขรัน "_N"
                    $newVariant = mb_strlen($variantSku) <= 100 && ! Product::where('sku', $variantSku)->exists()
                        ? $createVariant($variantSku)
                        : CodeGenerator::createWithRetry('products', $variantSku, $createVariant, column: 'sku');

                    $this->copyProductData($variant, $newVariant, copyValues: ! $asTemplate);
                }
            }

            return $newProduct;
        });

        AuditLog::record('duplicated', $duplicate, null, [
            'duplicated_from_id' => $product->id,
            'duplicated_from_sku' => $product->sku,
            'as_template' => $asTemplate,
        ]);

        $message = $asTemplate
            ? "Created template \"{$duplicate->sku}\" (empty structure, disabled). Fill in the details before enabling."
            : "Duplicated as \"{$duplicate->sku}\" (disabled). Review and update before enabling.";

        return to_route('catalog.products.edit', $duplicate)->with('success', $message);
    }

    /**
     * เช็คล่วงหน้าว่า SKU ที่ผู้ใช้กรอกใน dialog ทำสำเนา/บันทึกเป็นเทมเพลตใช้ได้
     * ไหม (รูปแบบถูก + ยังไม่ซ้ำ) — ใช้แค่โชว์ผลระหว่างพิมพ์ ตัวตัดสินจริงยังเป็น
     * validation ใน duplicate() เสมอ
     */
    public function checkSku(Request $request): JsonResponse
    {
        $sku = trim((string) $request->query('sku', ''));

        if ($sku === '') {
            return response()->json(['available' => false, 'reason' => 'required']);
        }
        if (mb_strlen($sku) > 100 || ! preg_match(self::SKU_REGEX, $sku)) {
            return response()->json(['available' => false, 'reason' => 'invalid']);
        }

        $taken = Product::where('sku', $sku)->exists();

        return response()->json(['available' => ! $taken, 'reason' => $taken ? 'taken' : null]);
    }

    /**
     * Copy ค่า attribute และการ assign หมวดหมู่จาก $source ไปยัง $target
     * attribute ที่ตั้ง flag `is_unique` ไว้ (barcode_*, `pid`, ...) จะถูก
     * ข้ามไปโดยตั้งใจ — ถ้า copy ค่าไปตรงๆ จะทำให้ตัว duplicate มีค่า "unique"
     * เหมือนตัวต้นฉบับเป๊ะ ซึ่งไม่ว่าจะไม่มีความหมาย (สินค้าสองชิ้นใช้บาร์โค้ด
     * เดียวกัน) หรือผิดไปเลยก็ตาม ส่วน `pid` จะซ่อมตัวเองผ่าน applySmartDefaults()
     * (เรียกก่อน เพื่อให้การ copy ค่าที่ไม่ unique อย่าง `pname` ในขั้นตอนถัดไป
     * ยังเขียนทับค่าเริ่มต้น "= SKU" ของมันด้วยชื่อจริงจากต้นฉบับได้)
     *
     * $copyValues = false (ใช้โดย "Save as Template") ข้าม ProductValue/หมวดหมู่
     * ทั้งหมด เหลือแค่ applySmartDefaults() (pid/pname ของตัวมันเอง) — ได้
     * โครงสร้างเปล่าๆ ตาม family/type เดิม โดยไม่มีข้อมูลจริงติดมาจากต้นฉบับเลย
     */
    private function copyProductData(Product $source, Product $target, bool $copyValues = true): void
    {
        if (! $copyValues) {
            $target->applySmartDefaults();

            return;
        }

        ProductValue::where('product_id', $source->id)
            ->whereHas('attribute', fn ($q) => $q->where('is_unique', false))
            ->get(['attribute_id', 'attribute_group_id', 'channel_id', 'locale_id', 'value'])
            ->each(fn (ProductValue $value) => ProductValue::updateOrCreate(
                [
                    'product_id' => $target->id,
                    'attribute_id' => $value->attribute_id,
                    'attribute_group_id' => $value->attribute_group_id,
                    'channel_id' => $value->channel_id,
                    'locale_id' => $value->locale_id,
                ],
                ['value' => $value->value]
            ));

        $categoryIds = $source->categories()->pluck('categories.id');
        if ($categoryIds->isNotEmpty()) {
            $target->categories()->sync($categoryIds);
        }

        // หลังคัดลอกค่า + หมวดหมู่ — group ของ pid/pname คำนวณจากหมวดหมู่จริงแล้ว และชื่อที่คัดลอกมา
        // ไม่ถูกบังด้วยแถว "ชื่อ = SKU" ที่สร้างไว้ก่อนใน group อื่น
        $target->unsetRelation('categories');
        $target->applySmartDefaults();
    }

    /**
     * `?platform=` (optional) มาจากปุ่มแก้ไขในหน้า Products Mapping ของแต่ละ
     * marketplace (resources/js/pages/catalog/marketplace/{platform}-products.tsx
     * — ดูคอมเมนต์ตรงปุ่มแก้ไขในไฟล์นั้น) เพื่อให้หน้า Edit นี้รู้ว่าแอดมินกำลัง
     * โฟกัสอยู่ที่ platform ไหน แล้วโชว์ chip บอกว่าฟิลด์ไหนถูก map เข้ากับ payload
     * ของ platform นั้นบ้าง (ดู platformFieldMappingsFor() ด้านล่าง) ไม่ส่งมาก็ยัง
     * ทำงานปกติทุกอย่างเหมือนเดิม แค่ไม่มี chip นี้โผล่มาเฉยๆ
     */
    public function edit(Request $request, Product $product): Response
    {
        $this->forProduct($product);

        $listing = $this->listingContext($request, $product);

        return Inertia::render(
            'catalog/products/edit',
            [
                ...$this->buildProductFormProps($product, $request->query('platform') ?? $listing['listing']['platform'] ?? null),
                'listingContext' => $listing,
            ],
        );
    }

    /**
     * Read-only counterpart to edit() — same exact data (see
     * buildProductFormProps()), rendered by a separate page
     * (resources/js/pages/catalog/products/show.tsx) with every field
     * displayed as plain text/chips instead of form controls. update()
     * redirects here after a successful save so an admin sees a plain
     * confirmation of what was actually stored, without re-deriving a
     * second, possibly-drifting view of the same product from scratch.
     */
    public function show(Request $request, Product $product): Response
    {
        $listing = $this->listingContext($request, $product);

        return Inertia::render('catalog/products/show', [
            ...$this->buildProductFormProps($product, $listing['listing']['platform'] ?? null),
            'listingContext' => $listing,
        ]);
    }

    /**
     * ?listing= (opened from the E-Commerce work grid): what that marketplace listing has now next
     * to each PIM value its push reads (ListingFieldComparison). Only a listing linked to this
     * product, on a shop the user can access; otherwise none.
     */
    private function listingContext(Request $request, Product $product): ?array
    {
        $id = $request->integer('listing');
        if ($id <= 0) {
            return null;
        }
        $listing = MarketplaceListing::with('shop.platform')->find($id);
        if (! $listing || (int) $listing->product_id !== (int) $product->id || ! $listing->shop || ! $request->user()?->canAccessShop($listing->shop)) {
            return null;
        }

        return app(ListingFieldComparison::class)->forListing($listing, $product);
    }

    /**
     * ผลกระทบของการเปลี่ยน หมวดหมู่/หมวดหมู่ย่อย/กลุ่มสินค้า ก่อนบันทึกจริง — หน้าแก้ไขสินค้าเรียก
     * ตอนกดบันทึกแล้วค่า 3 ตัวนี้ต่างจากที่บันทึกไว้ เพื่อเตือนผู้ใช้ว่าตระกูลแอตทริบิวต์ (= ฟิลด์ที่
     * ต้องกรอก) จะเปลี่ยนอย่างไร ไม่บันทึกอะไร
     *
     * หมวดหมู่หลังบันทึก = สายเดียว root → หมวดลึกสุดที่เลือก (ดู ProductCategoryLinker::assignCategory())
     * ไม่เลือกเลย = ถอดหมด
     * ช่องที่ "จะถูกซ่อน" = attribute ของตระกูลที่ถูกเอาออกซึ่งไม่มีในตระกูลใหม่ และมีค่ากรอกไว้แล้ว
     * (ค่ายังอยู่ใน DB ไม่ได้ถูกลบ — เปลี่ยนกลับเมื่อไหร่ก็เห็นอีกครั้ง)
     */
    public function masterCategoryImpact(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'codes' => ['nullable', 'array', 'max:3'],
            'codes.*' => ['nullable', 'string', 'max:100'],
        ]);
        $codes = array_values(array_filter($validated['codes'] ?? [], fn ($c) => is_string($c) && $c !== ''));

        $currentFamilyIds = $this->familyAttributeResolver->effectiveFamilyIds($product);

        // เหมือนตอนบันทึกจริง (ProductCategoryLinker::assignCategory): สายเดียวของหมวดลึกสุดที่เลือก
        $chains = Category::whereIn(DB::raw('lower(code)'), array_map('strtolower', $codes))->pluck('id')
            ->map(fn ($id) => ProductCategoryLinker::chainIds((int) $id));
        $nextCategoryIds = $chains->sortByDesc(fn (array $chain) => count($chain))->first() ?? [];
        $nextFamilyIds = $this->familyAttributeResolver->familyIdsForCategoryIds($nextCategoryIds);

        $removedFamilyIds = array_values(array_diff($currentFamilyIds, $nextFamilyIds));
        $addedFamilyIds = array_values(array_diff($nextFamilyIds, $currentFamilyIds));

        $attributeIdsOf = fn (array $familyIds) => empty($familyIds)
            ? []
            : FamilyAttribute::whereIn('family_id', $familyIds)->pluck('attribute_id')->map(fn ($id) => (int) $id)->unique()->all();
        $currentAttributeIds = $attributeIdsOf($currentFamilyIds);
        $nextAttributeIds = $attributeIdsOf($nextFamilyIds);
        $droppedAttributeIds = array_values(array_diff($currentAttributeIds, $nextAttributeIds));
        $newAttributeIds = array_values(array_diff($nextAttributeIds, $currentAttributeIds));

        $filledAttributeIds = ProductValue::where('product_id', $product->id)
            ->whereNotNull('value')->where('value', '!=', '')->where('value', '!=', '[]')
            ->distinct()->pluck('attribute_id')->map(fn ($id) => (int) $id)->all();

        $hiddenFilled = Attribute::whereIn('id', array_intersect($droppedAttributeIds, $filledAttributeIds))->orderBy('id')->get();
        $newRequiredEmptyCount = Attribute::whereIn('id', array_diff($newAttributeIds, $filledAttributeIds))->where('is_required', true)->count();

        $familyNames = AttributeFamily::whereIn('id', array_merge($currentFamilyIds, $nextFamilyIds))->get(['id', 'code', 'name'])->keyBy('id');
        $describe = fn (array $ids) => collect($ids)->map(fn ($id) => $familyNames->get($id))->filter()
            ->map(fn ($f) => ['id' => $f->id, 'name' => $f->name ?: $f->code])->values()->all();

        return response()->json([
            'changes_families' => ! empty($removedFamilyIds) || ! empty($addedFamilyIds),
            'removed_families' => $describe($removedFamilyIds),
            'added_families' => $describe($addedFamilyIds),
            'hidden_filled_count' => $hiddenFilled->count(),
            'hidden_filled' => $hiddenFilled->take(10)->map(fn (Attribute $a) => $a->name ?: $a->code)->values()->all(),
            'new_required_empty_count' => $newRequiredEmptyCount,
        ]);
    }

    /**
     * เปิดหน้าดูสินค้าด้วยรหัสสินค้า แทน id ภายใน — ไว้ส่งลิงก์ให้คนอื่น/พิมพ์เข้าเอง แล้ว redirect
     * ไป products.show ตามปกติ ตรงตัวก่อน (SKU ยาวเหมือนกันแต่ต่างตัวพิมพ์เล็ก/ใหญ่ถือเป็นคนละ
     * ตัวได้) ไม่เจอค่อยหาแบบไม่สนตัวพิมพ์ ถ้าแบบไม่สนตัวพิมพ์เจอมากกว่า 1 ตัวถือว่าไม่เจอ
     * แทนที่จะเดาเปิดตัวใดตัวหนึ่ง query string (เช่น ?platform=) ส่งต่อไปด้วย
     */
    public function showBySku(Request $request, string $sku): RedirectResponse
    {
        $sku = trim($sku);
        $productId = Product::where('sku', $sku)->value('id');

        if ($productId === null) {
            $matches = Product::whereRaw('LOWER(sku) = LOWER(?)', [$sku])->limit(2)->pluck('id');
            abort_unless($matches->count() === 1, 404);
            $productId = $matches->first();
        }

        $query = $request->getQueryString();

        return redirect(route('catalog.products.show', $productId).($query ? '?'.$query : ''));
    }

    /**
     * Cascading lookup ของแผง "Master Categories" (หมวดหมู่ > หมวดหมู่ย่อย >
     * กลุ่มสินค้า) — คืน option เฉพาะ "ลูก" ของ parent_code ที่ระบุเท่านั้น
     * (code ของแต่ละระดับต่อกันเป็นสาย เช่น 'a025' -> 'a025001' ดู
     * ProductCategoryLinker) แทนที่จะให้ buildProductFormProps() ส่ง option
     * ทั้งต้นไม้ (psubcatname 188 ตัว, productgroupname 888 ตัว) มาให้ตั้งแต่
     * โหลดหน้า Edit ครั้งแรกทั้งที่ผู้ใช้เห็น/เลือกได้แค่ลูกของหมวดที่เลือกไว้
     * ตอนนั้นจริงๆ (ดู cascadedMasterCategoryAttributes ใน edit.tsx ที่เดิม
     * กรอง options ชุดใหญ่นี้ด้วย code prefix ฝั่ง client — ย้าย filter เดียวกัน
     * มาทำฝั่ง server แทน ผลลัพธ์เหมือนกันทุกประการ แค่ไม่ต้องขนมาทั้งก้อนก่อน)
     * ไม่รองรับ pcatname (ระดับบนสุด) เพราะมีแค่ 19 ตัว ส่งมาเต็มๆ ได้เลยตั้งแต่
     * buildProductFormProps() โดยไม่ต้องมี endpoint แยก
     */
    public function masterCategoryOptions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', Rule::in(['psubcatname', 'productgroupname'])],
            'parent_code' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        $attribute = Attribute::where('code', $validated['code'])->first();
        if (! $attribute) {
            return response()->json(['options' => []]);
        }

        $user = auth()->user();
        if ($user && ! $this->canUserViewAttribute($user, $attribute)) {
            abort(403);
        }

        $options = AttributeOption::where('attribute_id', $attribute->id)
            ->where('code', 'ilike', $validated['parent_code'].'%')
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get(['id', 'code', 'admin_label', 'is_active']);

        return response()->json(['options' => $options]);
    }

    /**
     * แปลง category code (ค่าที่เลือกไว้ในฟิลด์ pcatname/psubcatname/
     * productgroupname ของแผง Master Categories) กลับเป็น Category id จริง —
     * ใช้เฉพาะตอนกดปุ่ม "แก้ไข" บนแผงนั้นเพื่อพาไปหน้าแก้ไขกลุ่มสินค้า/
     * หมวดหมู่ย่อยนั้นโดยตรง (route /catalog/product-groups/{id}/edit ต้องการ
     * id ตัวเลข ไม่ใช่ code) — ตัวเลือกในฟิลด์เหล่านี้ mirror มาจาก
     * categories.code เป๊ะๆ (ดู ProductCategoryLinker) แต่ id ที่ frontend
     * ถืออยู่ในมือ (จาก AttributeOption ของ masterCategoryOptions()) เป็นคนละ
     * id กับ Category ตัวจริง เลยต้อง resolve กลับด้วย code แทน
     */
    public function resolveCategoryByCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:100'],
        ]);

        $category = Category::where('code', $validated['code'])->first(['id']);
        if (! $category) {
            return response()->json(['id' => null], 404);
        }

        return response()->json(['id' => $category->id]);
    }

    /**
     * อัปโหลดรูปเดี่ยวสำหรับฝังลงในเนื้อหา HTML ของ attribute แบบ rich-text
     * (textarea) โดยตรง — เช่นตอนกดปุ่มรูปภาพในตัวแก้ไขรายละเอียดสินค้า (ดู
     * resources/js/components/rich-text-editor.tsx) คนละกรณีกับไฟล์ของ
     * attribute ชนิด image/gallery ที่ update() จัดการอยู่แล้ว (ตัวนั้นเก็บ
     * ทั้ง value ของ attribute เป็น path เดียวหรือ JSON array ของ path)
     * เพราะรูปที่ฝังในเนื้อหาต้องได้ URL กลับมาทันทีเพื่อแทรกเข้า editor
     * ระหว่างที่ยังแก้ไขอยู่ ก่อนที่จะกด Save ฟอร์มทั้งหน้าด้วยซ้ำ
     */
    public function uploadDescriptionImage(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'image' => ['required', 'image', 'max:4096'],
        ]);

        $path = $validated['image']->store('product-descriptions', 'public');

        return response()->json(['url' => Storage::url($path)]);
    }

    /**
     * อัปโหลดไฟล์เดี่ยวของ attribute แบบ image/gallery/video/file ทันทีตอนที่ผู้ใช้เลือกไฟล์
     * บนหน้าแก้ไขสินค้า (ก่อนกด Save ทั้งฟอร์มด้วยซ้ำ) เพื่อให้ frontend โชว์ progress bar
     * การอัปโหลดจริงต่อไฟล์ (ดู resources/js/hooks/use-file-upload-rows.ts) แทนที่จะรอ
     * อัปโหลดไปพร้อมกับ multipart ของทั้งฟอร์มตอน submit เหมือนเดิม
     *
     * ใช้กฎ validation เดียวกับ $storeAttributeFile closure ใน update()/store() ทุกอย่าง
     * (rules ตาม attribute type, validateVideoConstraints, validateImageConstraints) แล้ว
     * เก็บลง disk เดียวกัน ('product-attributes') คืนแค่ path string กลับไป — ฝั่ง frontend
     * จะส่ง path นี้กลับมาตอน submit ทั้งฟอร์มเป็น "kept path" ตัวเดิมที่ update() มีโค้ด
     * รองรับ string ปนกับ File object อยู่แล้ว (ดูคอมเมนต์ของลูป $request->file('values'))
     * เลยไม่ต้องแก้ logic ฝั่ง save เลยสักบรรทัด
     *
     * เหมือน uploadDescriptionImage() ด้านบน: ไฟล์จะค้างอยู่บน disk แบบกำพร้าถ้าผู้ใช้ไม่กด
     * Save ในที่สุด (เลือกไฟล์แล้วปิดแท็บทิ้งไปเฉยๆ) — ยอมรับ tradeoff นี้เหมือนกับรูปที่ฝัง
     * ใน rich-text description อยู่แล้ว ไม่ได้เป็นพฤติกรรมใหม่ที่ไม่เคยมีมาก่อนในระบบ
     */
    public function uploadAttributeFile(Request $request, Product $product, Attribute $attribute): JsonResponse
    {
        $rules = match (true) {
            in_array($attribute->type, ['image', 'gallery'], true) => ['image', 'max:4096'],
            $attribute->type === 'video' => ['file', 'mimes:mp4', 'max:102400'],
            default => ['file', 'max:10240'],
        };

        $validated = $request->validate(['file' => $rules]);
        $file = $validated['file'];

        if ($attribute->type === 'video') {
            $videoError = $this->validateVideoConstraints($file);
            if ($videoError !== null) {
                throw ValidationException::withMessages(['file' => $videoError]);
            }
        }

        if (in_array($attribute->type, ['image', 'gallery'], true)) {
            $imageError = $this->validateImageConstraints($file);
            if ($imageError !== null) {
                throw ValidationException::withMessages(['file' => $imageError]);
            }
        }

        $path = $file->store('product-attributes', 'public');

        return response()->json(['path' => $path, 'url' => Storage::url($path)]);
    }

    /**
     * ตระกูลแอตทริบิวต์ที่ "มีผลจริง" กับสินค้าตัวนี้ตอนนี้ — thin wrapper รอบ
     * EffectiveFamilyAttributeResolver::effectiveFamilyIds() (ย้ายตรรกะเต็มๆ
     * ไปไว้ที่นั่นเพื่อให้ที่อื่นนอก controller นี้ เช่น backfill command ใช้ซ้ำได้
     * — คงชื่อ/signature เดิมไว้ตรงนี้เพื่อไม่ต้องแก้ทุก call site ในไฟล์นี้)
     */
    private function effectiveFamilyIds(Product $product): array
    {
        return $this->familyAttributeResolver->effectiveFamilyIds($product);
    }

    /**
     * thin wrapper รอบ
     * EffectiveFamilyAttributeResolver::resolveEffectiveFamilyAttributes() —
     * ดู docblock ที่นั่นสำหรับรายละเอียดตรรกะเต็มๆ
     */
    private function resolveEffectiveFamilyAttributes(array $effectiveFamilyIds, array $with = []): Collection
    {
        return $this->familyAttributeResolver->resolveEffectiveFamilyAttributes($effectiveFamilyIds, $with);
    }

    /**
     * ยุบ array ที่ frontend ส่งมาซ้อน 4 ชั้น (attribute_id -> groupKey ->
     * channelKey -> localeKey -> value) ให้เหลือ 3 ชั้น โดยรวม attribute_id
     * กับ groupKey เข้าเป็น composite key เดียว "attributeId|groupKey" —
     * ใช้กับทั้ง $request->input('values') และ $request->file('values') ใน
     * update() เพื่อให้ทุก loop ที่มีอยู่แล้ว (เช็ค required/unique, เพดาน
     * gallery/video, merge ไฟล์อัปโหลด, บันทึกค่าจริง) ยังวนแบบ 3 ชั้นเดิมได้
     * โดยไม่ต้องแก้โครงสร้าง loop ทุกจุดให้ลึกขึ้นอีกชั้น — ดู
     * attributeIdFromCompositeKey()/groupKeyFromCompositeKey() คู่กัน
     *
     * @param  array<int|string, mixed>  $nested
     * @return array<string, mixed>
     */
    private function flattenGroupedValues(array $nested): array
    {
        $flat = [];
        foreach ($nested as $attributeId => $groupValues) {
            if (! is_array($groupValues)) {
                continue;
            }
            foreach ($groupValues as $groupKey => $channelValues) {
                $flat["{$attributeId}|{$groupKey}"] = $channelValues;
            }
        }

        return $flat;
    }

    private function attributeIdFromCompositeKey(string $compositeKey): int
    {
        return (int) explode('|', $compositeKey, 2)[0];
    }

    private function groupKeyFromCompositeKey(string $compositeKey): string
    {
        return explode('|', $compositeKey, 2)[1] ?? 'ungrouped';
    }

    /**
     * A per-product platform-category override (products.{platform}_category_id
     * — set from that platform's own category picker on this same Edit
     * Product form, independent of the PIM `categories` tree) always wins
     * over whatever the product's PIM categories map to — see e.g.
     * TikTokProductSyncService::resolveTikTokCategoryId(), which checks
     * $product->tiktok_category_id before ever looking at $product->
     * categories(). Nothing previously cleared it when the PIM category
     * assignment changed, so a product left with a stale override kept
     * silently pushing to the OLD platform category forever, even after its
     * PIM category (and that category's own platform mapping) moved on —
     * same class of staleness ProductCategoryLinker::
     * deriveLegacyCodesFromCategories() already guards against for the
     * legacy pcatname/psubcatname/productgroupname attributes; this is the
     * equivalent guard for these four columns.
     *
     * Called from update()/updateMasterCategories() only once the PIM
     * category assignment has *actually* settled for this request — update()
     * mutates `categories` in two separate steps (the category_ids tree sync,
     * then ProductCategoryLinker::assignCategory() further down from the Master
     * Categories panel's own values), so this must run after both, against
     * $newCategoryIds as the truly final set, not an intermediate one.
     * $oldOverrides is captured (via $product->only([...])) BEFORE any of
     * this request's writes touched $product, so $product->{$column} here
     * already holds this save's final value for each column. Only clears an
     * override the admin didn't actively touch on this same save (new value
     * === old value, i.e. just carried over from page load) — an override
     * deliberately changed in the very same request that also changed the
     * PIM category is respected, not treated as stale.
     *
     * Also reports which platforms lost their EFFECTIVE resolved category
     * entirely because of this — i.e. went from "override or a mapped
     * category" to "nothing at all" — the exact gap that would make
     * {Platform}ProductSyncService::resolve{Platform}CategoryId() start
     * throwing on the next push. Doesn't flag a platform that still
     * resolves to *something* (even a different category than before),
     * only a platform that's now completely unmapped — see update()/
     * updateMasterCategories() for how the caller turns this into a
     * "warning" flash so the admin finds out here, on save, instead of only
     * discovering it the next time a push fails.
     *
     * @return string[] display names of platforms that lost their mapping (e.g. ['Lazada', 'TikTok'])
     */
    private function reconcilePlatformCategoryOverrides(Product $product, array $oldCategoryIds, array $newCategoryIds, array $oldOverrides): array
    {
        $platformLabels = [
            'shopee_category_id' => 'Shopee',
            'lazada_category_id' => 'Lazada',
            'tiktok_category_id' => 'TikTok',
            'woocommerce_category_id' => 'WooCommerce',
        ];

        foreach (array_keys($platformLabels) as $column) {
            $new = $product->{$column};
            $old = $oldOverrides[$column] ?? null;

            // Compared as strings, not ===: these columns have no cast on
            // the model, so $new (from this request's validated input) and
            // $old (read back from Eloquent) aren't guaranteed to be the
            // same PHP type (e.g. "123" vs 123) even when they represent
            // the same id — a strict === here would treat every save as
            // "changed" and never actually clear anything.
            if ($new !== null && (string) $new === (string) ($old ?? '')) {
                $product->{$column} = null;
            }
        }

        if ($product->isDirty()) {
            $product->save();
        }

        $lostPlatforms = [];
        foreach ($platformLabels as $column => $label) {
            $before = $oldOverrides[$column] ?? Category::whereIn('id', $oldCategoryIds)->whereNotNull($column)->value($column);
            if ($before === null) {
                continue;
            }

            $after = $product->{$column} ?? Category::whereIn('id', $newCategoryIds)->whereNotNull($column)->value($column);
            if ($after === null) {
                $lostPlatforms[] = $label;
            }
        }

        return $lostPlatforms;
    }

    /**
     * PIM attribute ids that Lazada's category schema marks mandatory for
     * $product's resolved Lazada category — surfaced on the Edit Product
     * form as a "Required by Lazada" chip (see RenderAttributeInput's
     * renderChips() in edit.tsx) so a gap like "missing Input Voltage" shows
     * up before a save queues a doomed push, not only after it fails (see
     * AutoSyncProductToMarketplaceJob / LazadaProductSyncService::
     * assertMandatoryFieldsPresent(), which is the thing that actually
     * enforces this at push time).
     *
     * Reads only the locally cached `lazada_category_attributes` table (kept
     * in sync by LazadaAttributeMappingController's two sync actions, one
     * row per (category_id, field name) — see LazadaCategoryAttribute's
     * docblock), the same source LazadaAttributeMappingController::
     * lazadaAttributesForCategory() already trusts for the attribute-mapping
     * page — not a live Lazada API call on every Edit Product page load.
     * Previously read `lazada_attributes.category_id`/`.mandatory` directly,
     * which had a confirmed bug: those columns held one shared value per
     * field *name* across every category, so re-syncing any other category
     * that happened to share a field name (e.g. "brand") silently overwrote
     * this category's answer. Fixed by moving to
     * `lazada_category_attributes`, which keys mandatory-ness by
     * (category_id, name) instead — no longer goes stale this way.
     */
    private function lazadaMandatoryAttributeIds(Product $product): array
    {
        $lazadaCategoryId = $product->lazada_category_id
            ?: $product->categories()->whereNotNull('lazada_category_id')->value('lazada_category_id');

        if (! $lazadaCategoryId) {
            return [];
        }

        $mandatoryNames = LazadaCategoryAttribute::where('category_id', $lazadaCategoryId)
            ->where('mandatory', true)
            ->pluck('lazada_attribute_name');

        if ($mandatoryNames->isEmpty()) {
            return [];
        }

        // Raw Lazada schema names fed by a *fixed* target_field rather than
        // the admin-configurable `lazada_attribute` group — same translation
        // LazadaProductSyncService::buildPayload() hardcodes into its
        // $skuFields array. 'SellerSku' is deliberately not here: it's
        // always $product->sku directly, no PIM attribute involved, so
        // there's no field on this form to flag for it.
        $fixedFieldByRawName = [
            'name' => 'name',
            'price' => 'price',
            'qty' => 'qty',
            'quantity' => 'qty',
            'package_weight' => 'weight',
            'package_length' => 'length',
            'package_width' => 'width',
            'package_height' => 'height',
        ];

        $targetFields = [];
        $customNames = [];
        foreach ($mandatoryNames as $rawName) {
            if ($rawName === 'SellerSku') {
                continue;
            }
            if (isset($fixedFieldByRawName[$rawName])) {
                $targetFields[] = $fixedFieldByRawName[$rawName];
            } else {
                $customNames[] = $rawName; // เช่น 'brand', 'input_voltage'
            }
        }

        $attributeIds = [];

        if (! empty($targetFields)) {
            $attributeIds = array_merge(
                $attributeIds,
                LazadaAttributeMapping::whereIn('target_field', $targetFields)->pluck('attribute_id')->all()
            );
        }

        if (! empty($customNames)) {
            $attributeIds = array_merge(
                $attributeIds,
                LazadaAttributeMapping::where('target_field', 'lazada_attribute')
                    ->whereIn('lazada_attribute_name', $customNames)
                    ->pluck('attribute_id')->all()
            );

            // 'brand' has a second, more common resolution path that never
            // goes through LazadaAttributeMapping at all — the product's own
            // `pbrand` attribute, whose selected AttributeOption carries the
            // Lazada brand mapping (see MarketplaceSyncGate::brandMapped()'s
            // pbrand branch, which this mirrors).
            if (in_array('brand', $customNames, true) && ($pbrandId = Attribute::idForCode('pbrand'))) {
                $attributeIds[] = $pbrandId;
            }
        }

        return array_values(array_unique($attributeIds));
    }

    /**
     * PIM attribute ids that Shopee's category schema marks mandatory for
     * $product's resolved Shopee category — surfaced on the Edit Product
     * form as a "Shopee required" chip (see RenderAttributeInput's
     * renderChips() in edit.tsx), mirroring lazadaMandatoryAttributeIds()
     * above. See AutoSyncProductToMarketplaceJob /
     * ShopeeProductSyncService::buildPayload(), which is what actually
     * enforces this at push time.
     *
     * Reads only the locally cached `shopee_category_attributes` table
     * (kept in sync by ShopeeAttributeMappingController's two sync actions,
     * one row per (category_id, shopee_attribute_id) — see
     * ShopeeCategoryAttribute's docblock), the same source
     * ShopeeAttributeMappingController::shopeeAttributesForCategory()
     * already trusts for the attribute-mapping page — not a live Shopee API
     * call on every Edit Product page load.
     *
     * Unlike Lazada, Shopee's per-category attribute schema (from
     * get_attribute_tree, cached here) is a wholly separate concept from
     * its fixed structural payload fields (name/price/qty/weight/length/
     * width/height/description/video) — the category schema never overlaps
     * with those (no "package_weight" raw-name trick to translate the way
     * lazadaMandatoryAttributeIds()'s $fixedFieldByRawName does), so this
     * method only ever needs to walk the `shopee_attribute` target_field
     * group.
     *
     * `pbrand` is added unconditionally whenever the product has *any*
     * resolved Shopee category — ShopeeProductSyncService::
     * resolveShopeeBrandId() throws on every push with no brand resolved,
     * regardless of category (brand isn't part of get_attribute_tree's
     * schema at all; it comes from a wholly separate API, get_brand_list),
     * so there is no per-category "is brand mandatory here" flag to read
     * the way Lazada's `brand` custom attribute has one — mirrors
     * MarketplaceSyncGate::brandMapped()'s pbrand branch.
     */
    private function shopeeMandatoryAttributeIds(Product $product): array
    {
        $shopeeCategoryId = $product->shopee_category_id
            ?: $product->categories()->whereNotNull('shopee_category_id')->value('shopee_category_id');

        if (! $shopeeCategoryId) {
            return [];
        }

        $mandatoryShopeeAttributeIds = ShopeeCategoryAttribute::where('category_id', $shopeeCategoryId)
            ->where('mandatory', true)
            ->pluck('shopee_attribute_id');

        $attributeIds = [];

        if ($mandatoryShopeeAttributeIds->isNotEmpty()) {
            $attributeIds = ShopeeAttributeMapping::where('target_field', 'shopee_attribute')
                ->whereIn('shopee_attribute_id', $mandatoryShopeeAttributeIds)
                ->pluck('attribute_id')->all();
        }

        if ($pbrandId = Attribute::idForCode('pbrand')) {
            $attributeIds[] = $pbrandId;
        }

        return array_values(array_unique($attributeIds));
    }

    /**
     * PIM attribute ids that TikTok's category schema marks mandatory for
     * $product's resolved TikTok category — surfaced on the Edit Product
     * form as a "TikTok required" chip (see RenderAttributeInput's
     * renderChips() in edit.tsx), mirroring shopeeMandatoryAttributeIds()
     * above almost exactly. See AutoSyncProductToMarketplaceJob /
     * TikTokProductSyncService::resolveProductAttributes(), which is what
     * actually enforces this at push time (against a live re-fetched
     * schema, not this cache — see that method's docblock).
     *
     * Reads only the locally cached `tiktok_category_attributes` table
     * (kept in sync by TikTokAttributeMappingController's two sync actions,
     * one row per (category_id, tiktok_attribute_id) — see
     * TikTokCategoryAttribute's docblock), the same source
     * TikTokAttributeMappingController::tiktokAttributesForCategory()
     * already trusts for the attribute-mapping page — not a live TikTok API
     * call on every Edit Product page load.
     *
     * Like Shopee (and unlike Lazada), TikTok's per-category attribute
     * schema (from getAttributes(), cached here) is a wholly separate
     * concept from its fixed structural payload fields (name/price/qty/
     * weight/length/width/height/description/video) — getAttributes() only
     * ever returns PRODUCT_PROPERTY-type custom attributes, never those
     * structural fields, so there's no raw-name-to-target_field translation
     * needed the way lazadaMandatoryAttributeIds()'s $fixedFieldByRawName
     * has. This method only ever needs to walk the `tiktok_attribute`
     * target_field group.
     *
     * `pbrand` is added unconditionally whenever the product has *any*
     * resolved TikTok category — TikTokProductSyncService::
     * resolveTikTokBrandId() throws on every push with no brand resolved,
     * regardless of category (brand isn't part of getAttributes()'s schema
     * at all; buildPayload() sends it as a wholly separate fixed `brand.id`
     * field), so there is no per-category "is brand mandatory here" flag to
     * read the way Lazada's `brand` custom attribute has one — mirrors
     * shopeeMandatoryAttributeIds()'s identical pbrand handling and
     * MarketplaceSyncGate::brandMapped()'s pbrand branch.
     */
    private function tiktokMandatoryAttributeIds(Product $product): array
    {
        $tiktokCategoryId = $product->tiktok_category_id
            ?: $product->categories()->whereNotNull('tiktok_category_id')->value('tiktok_category_id');

        if (! $tiktokCategoryId) {
            return [];
        }

        $mandatoryTikTokAttributeIds = TikTokCategoryAttribute::where('category_id', $tiktokCategoryId)
            ->where('mandatory', true)
            ->pluck('tiktok_attribute_id');

        $attributeIds = [];

        if ($mandatoryTikTokAttributeIds->isNotEmpty()) {
            $attributeIds = TikTokAttributeMapping::where('target_field', 'tiktok_attribute')
                ->whereIn('tiktok_attribute_id', $mandatoryTikTokAttributeIds)
                ->pluck('attribute_id')->all();
        }

        if ($pbrandId = Attribute::idForCode('pbrand')) {
            $attributeIds[] = $pbrandId;
        }

        return array_values(array_unique($attributeIds));
    }

    /**
     * Everything the Edit/Read product pages need — split out from edit()
     * (which used to build this inline) purely so show() can render the
     * exact same data read-only instead of maintaining a second, parallel
     * query path that could quietly drift out of sync with what edit() (and
     * therefore what a save through update() actually persists) considers
     * "this product's full data".
     */
    private function buildProductFormProps(Product $product, ?string $platform = null): array
    {
        // ดึง pivot family_attributes ของ "ทุก" ตระกูลที่มีผลกับสินค้านี้ตอนนี้
        // (ดู effectiveFamilyIds()) — resolveEffectiveFamilyAttributes() จัดการ
        // เรื่องลำดับความสำคัญของตระกูล + คงทุก group ของ attribute ที่ family
        // ผู้ชนะผูกไว้เอง (รวมเป็น query เดียว ไม่ยิงแยกทีละ family กัน N+1) ไว้แล้ว
        $effectiveFamilyIds = $this->effectiveFamilyIds($product);
        $familyAttributes = $this->resolveEffectiveFamilyAttributes($effectiveFamilyIds, ['attribute.options', 'attributeGroup']);
        // only the families this product uses (group badges + family_code below) — loading every
        // family with its translations cost ~1.2 MB on each edit/show page (896 families, 2026-12)
        $families = AttributeFamily::select('id', 'code', 'name')->whereIn('id', $effectiveFamilyIds)->get();

        $user = auth()->user();
        $lazadaMandatoryAttributeIds = $this->lazadaMandatoryAttributeIds($product);
        $shopeeMandatoryAttributeIds = $this->shopeeMandatoryAttributeIds($product);
        $tiktokMandatoryAttributeIds = $this->tiktokMandatoryAttributeIds($product);
        $platformFieldMappings = $this->platformFieldMappingsFor($platform);

        // จัดกลุ่ม attribute แบบไดนามิกตาม attributeGroup
        $groupsData = [];
        foreach ($familyAttributes as $fa) {
            $group = $fa->attributeGroup;
            $attr = $fa->attribute;
            if (! $group || ! $attr) {
                continue;
            }

            // producttype มีแผงของตัวเองแล้ว (ดู $productTypeAttribute ด้านล่าง) —
            // ข้ามแม้จะถูกผูกไว้กับ family จริงๆ ก็ตาม (family "General Chemical
            // Products" ผูกไว้เป็นตัวอย่างเดิม) ไม่งั้นสินค้าในตระกูลนั้นจะเห็นฟิลด์
            // เดียวกันซ้ำสองที่
            if ($attr->code === self::PRODUCT_TYPE_ATTRIBUTE_CODE) {
                continue;
            }

            // เช็คว่า user มีสิทธิ์ดูกลุ่ม attribute นี้หรือเปล่า
            if ($user && ! $this->canUserViewAttributeGroup($user, $group)) {
                continue;
            }

            // เช็คว่า user มีสิทธิ์ดู attribute ตัวนี้โดยเฉพาะหรือเปล่า
            if ($user && ! $this->canUserViewAttribute($user, $attr)) {
                continue;
            }

            $groupId = $group->id;
            if (! isset($groupsData[$groupId])) {
                $groupsData[$groupId] = [
                    'id' => $group->id,
                    'code' => $group->code,
                    'name' => $group->name ?: ucfirst($group->code),
                    // เก็บ label ของทุกภาษาไว้เลย เพื่อให้ frontend สลับภาษาที่แสดง
                    // ได้ทันที (หยิบจากตรงนี้) ไม่ต้องรอ round-trip ไปเซิร์ฟเวอร์
                    // เพื่อ resolve `name` ข้างบนใหม่ทุกครั้งที่เปลี่ยนภาษา
                    'translations' => $group->translations,
                    'attributes' => [],
                    // เก็บลำดับ family_id ที่เจอครั้งแรกไว้เฉยๆ ก่อน — จะแปลงเป็น
                    // 'families' (id/code/name) ตอนท้าย ดูคอมเมนต์ที่จุดแปลงด้านล่าง
                    '_family_ids' => [],
                ];
            }
            if (! in_array($fa->family_id, $groupsData[$groupId]['_family_ids'], true)) {
                $groupsData[$groupId]['_family_ids'][] = $fa->family_id;
            }
            $attr->editable = $this->canUserEditAttributeGroup($user, $group) && $this->canUserEditAttribute($user, $attr);
            $attr->lazada_mandatory = in_array($attr->id, $lazadaMandatoryAttributeIds, true);
            $attr->shopee_mandatory = in_array($attr->id, $shopeeMandatoryAttributeIds, true);
            $attr->tiktok_mandatory = in_array($attr->id, $tiktokMandatoryAttributeIds, true);
            $attr->platform_field_mapping = $platformFieldMappings[$attr->id] ?? null;
            $this->decorateOptionsWithMappedPlatforms($attr);
            $groupsData[$groupId]['attributes'][] = $attr;
        }

        // เอากลุ่มที่ว่างเปล่าออก (กลุ่มที่ไม่มี attribute ที่มองเห็นได้เลย)
        $groupsData = array_filter($groupsData, fn ($group) => ! empty($group['attributes']));

        // แปลง '_family_ids' ที่เก็บไว้ตอนวนลูปด้านบนเป็น 'families' (id/code/name
        // เต็มๆ จาก $families ที่โหลดไว้ตอนต้นเมธอด) — มีไว้ให้ frontend โชว์ว่า
        // แท็บ/panel นี้ (โดยเฉพาะแท็บ "Lazada" ที่ใช้ AttributeGroup row เดียวกัน
        // ทุกตระกูล ดู LazadaAttributeFamilyGenerator::GROUP_CODE) จริงๆ แล้วฟิลด์
        // มาจากตระกูลไหนบ้าง เพราะ group เดียวรับ field จากได้หลายตระกูลพร้อมกัน
        // (เช่น หมวดหมู่เดียวผูกทั้ง lazada_family_2 และ lazada_family_3) — ไม่งั้น
        // ผู้ใช้จะไม่มีทางรู้เลยว่าต้องไปแก้ฟิลด์ที่หน้า Attribute Family ตัวไหน
        $familiesById = $families->keyBy('id');
        $groupsData = array_map(function ($group) use ($familiesById) {
            $group['families'] = collect($group['_family_ids'])
                ->map(fn ($familyId) => $familiesById->get($familyId))
                ->filter()
                ->map(fn ($family) => ['id' => $family->id, 'code' => $family->code, 'name' => $family->name])
                ->values()
                ->all();
            unset($group['_family_ids']);

            return $group;
        }, $groupsData);

        // ถ้า family ของสินค้ายังไม่มี family attributes ที่ผูกไว้เลย ให้โชว์ system attribute ทั้งหมดไว้ในกลุ่ม General แทน
        // หมายเหตุ: ตรงนี้ต้องเช็คจาก attribute assignments ดิบๆ ของ family เอง ไม่ใช่เช็คจาก $groupsData
        // เพราะไม่งั้น family ที่มี attribute ผูกไว้จริง แต่ user ดันไม่มีสิทธิ์ดู จะเผลอไหลไปโชว์
        // system attribute ทั้งหมดแทน ทั้งที่ควรจะโชว์เป็นกลุ่มว่างเปล่าตามความถูกต้อง
        //
        // เงื่อนไข !empty($effectiveFamilyIds) กันไว้ด้วย — fallback นี้มีไว้เฉพาะ
        // กรณี "มีตระกูลที่ resolve ได้จริง แต่ตระกูลนั้นดันยังไม่มี attribute ผูกไว้
        // เลยสักตัว" เท่านั้น ถ้าสินค้ายังไม่มีกลุ่มสินค้าที่ผูกตระกูลไว้เลย
        // (effectiveFamilyIds() คืน [] ว่างเปล่า) ต้องปล่อยให้
        // $groupsData ว่างจริงๆ ไม่ใช่โชว์ system attribute ทั้งหมดแทน — ไม่งั้นสินค้า
        // ทุกตัวที่ยังไม่ได้ผูกกลุ่มสินค้ากับตระกูลอะไรเลย (ค่าเริ่มต้นของสินค้าใหม่
        // ทุกตัวตอนนี้ ตั้งแต่เอา family ออกจากหน้า Create ไปแล้ว) จะเห็น attribute
        // ทั้งระบบให้กรอกอยู่ดี ทั้งที่ user ตั้งใจให้ "ไม่มีตระกูลผูก = ไม่มีฟิลด์โชว์"
        if ($familyAttributes->isEmpty() && ! empty($effectiveFamilyIds)) {
            $allAttributes = Attribute::with('options')
                ->whereNotIn('code', self::MASTER_CATEGORY_ATTRIBUTE_CODES)
                ->where('code', '!=', self::PRODUCT_TYPE_ATTRIBUTE_CODE)
                ->get();

            // ถ้ามีการเช็คสิทธิ์ user ก็กรองตามนั้นด้วย
            if ($user) {
                $allAttributes = $allAttributes->filter(fn ($attr) => $this->canUserViewAttribute($user, $attr));
            }

            $allAttributes->each(function ($attr) use ($user, $lazadaMandatoryAttributeIds, $shopeeMandatoryAttributeIds, $tiktokMandatoryAttributeIds, $platformFieldMappings) {
                $attr->editable = $this->canUserEditAttribute($user, $attr);
                $attr->lazada_mandatory = in_array($attr->id, $lazadaMandatoryAttributeIds, true);
                $attr->shopee_mandatory = in_array($attr->id, $shopeeMandatoryAttributeIds, true);
                $attr->tiktok_mandatory = in_array($attr->id, $tiktokMandatoryAttributeIds, true);
                $attr->platform_field_mapping = $platformFieldMappings[$attr->id] ?? null;
                $this->decorateOptionsWithMappedPlatforms($attr);
            });

            if ($allAttributes->isNotEmpty()) {
                $groupsData[] = [
                    'id' => 0,
                    'code' => 'general',
                    'name' => 'General',
                    'attributes' => $allAttributes->values()->all(),
                ];
            }
        } else {
            // $groupsData is already in the real, curated order at this point —
            // $familyAttributes was loaded ->orderBy('sort_order') above, and
            // group_id keys land in $groupsData in first-appearance order, so
            // this reflects exactly the drag-and-drop order set on the
            // Attribute Family edit page (resources/js/pages/catalog/
            // attribute-families/edit.tsx — see its handleReorderGroup()).
            //
            // A hardcoded ['general', 'specifications', ...] re-sort used to
            // run here, re-ranking groups by a fixed list matched on `code`.
            // That silently broke any family with a group whose code wasn't
            // in the list (e.g. a custom 'purchasing'/'accounting' group,
            // created via the group-management UI, no seeder entry) — such a
            // group always fell through to the same fallback rank, sorting it
            // ahead of 'tis_certification' ("Others") even when the user had
            // deliberately dragged "Others" below it. Removed rather than
            // extended: the real order was already correct and available;
            // the hardcoded list was strictly a second, conflicting source of
            // truth for the same thing.
            $groupsData = array_values($groupsData);
        }

        // สินค้าที่ไม่มีกลุ่มสินค้าที่ผูกตระกูลเลย (effectiveFamilyIds() ว่างเปล่า
        // — ค่าเริ่มต้นของสินค้าใหม่ทุกตัวตอนนี้ จนกว่าจะไปกำหนดกลุ่มสินค้า)
        // จะไม่มี group ไหนเลยตรงนี้ตามที่ตั้งใจ (ดูเงื่อนไข !empty($effectiveFamilyIds)
        // ด้านบน) — แต่ฟิลด์ SKU ฝั่ง frontend (products/edit.tsx) ถูกปักไว้ใน
        // panel ของ group ที่ code = 'general' โดยเฉพาะ ไม่ใช่ element แยกต่างหาก
        // ถ้าไม่มี group 'general' เลย ฟิลด์ SKU จะหายไปจากหน้าด้วย ทั้งที่ควรแก้ไข
        // ได้เสมอไม่ว่าจะผูกตระกูลไว้หรือไม่ก็ตาม เลยต้องยัด group 'general' เปล่าๆ
        // (ไม่มี attribute เลย) เข้าไปเสมอเป็นตัวสุดท้าย เพื่อให้ SKU ยังโชว์อยู่
        if (empty($groupsData)) {
            $groupsData[] = ['id' => 0, 'code' => 'general', 'name' => 'General', 'attributes' => []];
        }

        // โหลดค่าล่วงหน้าเฉพาะที่ไม่ผูก channel (global attribute) บวกกับ channel
        // ค่าเริ่มต้น ครบทุกภาษา ส่วนค่าของ channel อื่นจะโหลดทีหลังตอน user
        // สลับ channel selector ผ่าน GET .../attribute-values เพื่อไม่ให้
        // payload ตอนโหลดครั้งแรกใหญ่เกินไป
        $channels = Channel::cachedAll()->map(fn (Channel $c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name]);
        $defaultChannelId = $channels->first()['id'] ?? null;

        // จัดกลุ่มลิสต์ channel แบบแบนๆ ตาม sales platform (Lazada, ...) สำหรับ
        // tree แบบพับเก็บได้ใน sidebar ของหน้า Edit Product — channel ที่ไม่มี shop
        // ผูกอยู่ (เช่น channel เว็บไซต์เริ่มต้น) จะตกไปอยู่กลุ่ม "Website" และ
        // ไม่มี shop_id เพราะไม่มีอะไรให้ publish checkbox ตอบด้วย
        $shopByChannelId = SalesPlatformShop::with('platform:id,name')
            ->whereNotNull('channel_id')
            ->get()
            ->keyBy('channel_id');

        // สถานะ live ที่ยืนยันแล้วของ shop ต่างๆ ของสินค้านี้ (ดูที่
        // LazadaProductSyncService::syncLiveStatus()) — แยกกันคนละเรื่องกับ
        // publishedShopIds ด้านล่าง ที่แปลว่า "ติ๊กว่าจะ publish" เฉยๆ ตัวนี้
        // ตอบคำถาม "เรา push อันนี้ไปแล้วหรือยัง?" เพื่อไม่ต้องกดปุ่ม Push
        // เพื่อรู้คำตอบเพียงอย่างเดียว — ดูที่ live badge ในแผง Sales Channels
        $liveStatusByShopId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('status', 'live')
            ->get(['sales_platform_shop_id', 'last_synced_at'])
            ->keyBy('sales_platform_shop_id');

        // ร้านที่สินค้านี้จับคู่ (Product Matching) แล้ว — ชุดเดียวกับ step Push
        // (PlatformPushController) แผง Sales Channels ใช้คัดให้เห็นแค่ร้านที่ขายจริง
        $matchedShopIds = (new MarketplaceSyncGate)->knownShopIds($product);

        // Channels without a shop (plain "Website" channels) always show —
        // only marketplace shops are subject to the role's shop restriction
        // (see User::canAccessShop()). Filtered before map() so a restricted
        // shop never even reaches the Sales Channels panel, matching the
        // same visibility restriction already applied to the Shopee/Lazada/
        // TikTok product-mapping pages' shop lists.
        $currentUser = auth()->user();
        $channelGroups = $channels
            ->filter(function ($channel) use ($shopByChannelId, $currentUser) {
                $shop = $shopByChannelId->get($channel['id']);

                return ! $shop || ($currentUser?->canAccessShop($shop) ?? true);
            })
            ->map(function ($channel) use ($shopByChannelId, $liveStatusByShopId, $matchedShopIds) {
                $shop = $shopByChannelId->get($channel['id']);
                $liveStatus = $shop ? $liveStatusByShopId->get($shop->id) : null;

                return [
                    'id' => $channel['id'],
                    'code' => $channel['code'],
                    'name' => $channel['name'],
                    'shop_id' => $shop?->id,
                    'platform' => $shop?->platform?->name ?? 'Website',
                    'is_live' => $liveStatus !== null,
                    'live_synced_at' => $liveStatus?->last_synced_at,
                    'matched' => $shop !== null && in_array($shop->id, $matchedShopIds, true),
                ];
            })
            ->groupBy('platform')
            ->map(fn ($group, $platform) => ['platform' => $platform, 'channels' => $group->values()])
            ->values();

        $rawValues = ProductValue::where('product_id', $product->id)
            ->where(function ($q) use ($defaultChannelId) {
                $q->whereNull('channel_id');
                if ($defaultChannelId) {
                    $q->orWhere('channel_id', $defaultChannelId);
                }
            })
            ->get();

        // 4 ชั้น: attribute_id -> groupKey (attribute_group_id เป็น string หรือ
        // 'ungrouped') -> channelKey -> localeKey -> value — groupKey ตรงนี้ต้อง
        // สอดคล้องกับ groupKey ที่ edit.tsx ใช้ตอน render แต่ละ group panel เป๊ะๆ
        // (group.id เป็น string) ไม่งั้นค่าที่ save ไว้จะหาไม่เจอตอนโหลดกลับมา
        $values = [];
        foreach ($rawValues as $val) {
            $groupKey = $val->attribute_group_id ? (string) $val->attribute_group_id : 'ungrouped';
            $channelKey = $val->channel_id ? (string) $val->channel_id : 'global';
            $localeKey = $val->locale_id ? (string) $val->locale_id : 'default';
            $values[$val->attribute_id][$groupKey][$channelKey][$localeKey] = $val->value;
        }

        $variantsData = [];
        if (strtolower($product->type) === 'configurable') {
            $priceAttrId = Attribute::idForCode('price');
            $qtyAttrId = Attribute::idForCode('qty');

            $variants = Product::where('parent_id', $product->id)->get();
            // รวมเป็น query เดียวแล้ว key ด้วย product_id แทนที่จะยิง
            // ProductValue::where('product_id', ...) แยกทีละ variant
            // ในลูปข้างล่าง — เดิมทำแบบนั้นจะกลายเป็น N+1 query สำหรับ
            // configurable product ที่มี N variant
            $variantValuesByProduct = ProductValue::whereIn('product_id', $variants->pluck('id'))
                ->get()
                ->groupBy('product_id');
            foreach ($variants as $variant) {
                $rawVals = $variantValuesByProduct->get($variant->id, collect());
                $variantValues = [];
                $price = '';
                $qty = '';

                foreach ($rawVals as $val) {
                    if ($val->attribute_id == $priceAttrId) {
                        $price = $val->value;
                    } elseif ($val->attribute_id == $qtyAttrId) {
                        $qty = $val->value;
                    } else {
                        // ตรงนี้เก็บเฉพาะ attribute ที่ใช้กำหนด combination (สี, ไซส์, ...)
                        // เท่านั้น — price/qty แยกออกไปโชว์ต่างหากด้านบนแล้ว เพื่อให้
                        // frontend เช็คได้ง่ายๆ ว่า "combination ของ variant นี้ตรงกับ
                        // ที่ generate ใหม่หรือเปล่า" แค่เทียบ map ตัวนี้ตัวเดียวพอ
                        $variantValues[$val->attribute_id] = $val->value;
                    }
                }

                $variantsData[] = [
                    'id' => $variant->id,
                    'sku' => $variant->sku,
                    'price' => $price,
                    'qty' => $qty,
                    'attributes' => $variantValues,
                ];
            }
        }

        // ใช้ effectiveFamilyIds() (ตัวเดียวกับที่คำนวณ assignedGroups ด้านบน)
        // แทน $product->family_id/family ดิบๆ ตรงๆ — คอลัมน์ family_id บนตัว
        // product เองเป็น legacy (เหลือไว้เพราะเคยเลือกได้ตอนสร้าง/แก้ไขสินค้า
        // ก่อนจะย้ายมาผูกตระกูลกับกลุ่มสินค้าแทน — ดู effectiveFamilyIds()) และ
        // ไม่มีช่องให้แก้จากหน้าแก้ไขสินค้าอีกต่อไปแล้ว (edit.tsx ไม่มี selector
        // ของ family_id เหลืออยู่) ปุ่ม Save Product หลักเลยแค่ยิงค่าเดิมกลับไป
        // ทับตัวเองทุกครั้ง ถ้ามีคนไปแก้ไขว่ากลุ่มสินค้านี้ผูกกับตระกูลไหนทีหลัง
        // (ที่แผงจัดการ Category/Attribute Family) คอลัมน์นี้จะไม่มีวันขยับตาม
        // เลย ทำให้ตัวเลข family_id/ชื่อ family_code ที่ส่งไปหน้าแก้ไข/ดูสินค้า
        // ค้างเป็นของตระกูลเก่าอยู่ตลอด (badge "Family" ในหน้า Read และตัวกรอง
        // variant-attribute picker ของหน้าแก้ไข — familyScopedVariantAttributes
        // ใน edit.tsx — อ้างอิงค่านี้ตรงๆ) ทั้งที่ฟิลด์ attribute ที่โชว์จริงด้านบน
        // (assignedGroups) รีเฟรชตามตระกูลใหม่ถูกต้องอยู่แล้วทุกครั้งที่เปิดหน้านี้
        // เอา effectiveFamilyIds()[0] (ตระกูลอันดับแรกตามลำดับความสำคัญ — ตัว
        // เดียวกับที่ frontend สมมติว่ามี "family ปัจจุบัน" แค่ตัวเดียว) มาแทนที่
        // ตรงนี้แก้ปัญหาข้อมูลเก่าค้างได้ทั้งสองจุดโดยไม่ต้องแตะ frontend เลย —
        // แถมยัง "self-heal" คอลัมน์ family_id ให้ตรงของจริงไปในตัว เพราะ Save
        // Product หลักจะเขียนค่านี้ (ที่ตอนนี้เป็นค่าที่ resolve ใหม่แล้ว) กลับไป
        // ทับคอลัมน์เดิมตามปกติ (ดู update())
        $effectiveFamilyId = $effectiveFamilyIds[0] ?? null;
        $family = $effectiveFamilyId ? $families->firstWhere('id', $effectiveFamilyId) : null;

        $categoryIds = $product->categories()->pluck('categories.id')->all();

        // เรียงตามลำดับ self::MASTER_CATEGORY_ATTRIBUTE_CODES เป๊ะๆ (หมวดหมู่ >
        // หมวดหมู่ย่อย > กลุ่มสินค้า) — whereIn() ของ Eloquent ไม่การันตีลำดับผลลัพธ์
        // ตาม array ที่ส่งเข้าไป ต้อง sortBy เอาเอง
        //
        // หมวดหมู่ย่อย/กลุ่มสินค้า (188 / 888 ตัวรวมทั้งระบบ) ไม่ eager-load
        // ทั้งต้นไม้ options มาด้วยอีกต่อไป — edit.tsx ดึงเฉพาะลูกของ parent ที่
        // เลือกอยู่แบบ on-demand ผ่าน masterCategoryOptions() แทน (ดูคอมเมนต์ที่
        // เมธอดนั้น) ที่นี่แนบแค่ option ตัวที่สินค้านี้เลือกอยู่ตอนนี้ (ถ้ามี) ไว้
        // ตัวเดียว พอสำหรับให้ dropdown ของ Edit โชว์ label ค่าปัจจุบันได้ทันทีโดย
        // ไม่ต้องรอ fetch และพอสำหรับหน้า Read (show.tsx, RenderAttributeValue)
        // ที่ไม่มี cascading UI เลยต้องการแค่ label ของค่าปัจจุบันเท่านั้นอยู่แล้ว
        // "หมวดหมู่" (ระดับบนสุด) มีแค่ 19 ตัว ยังส่งเต็มเหมือนเดิม ไม่ต้องมี
        // endpoint แยกให้
        $masterCategoryAttributes = Attribute::whereIn('code', self::MASTER_CATEGORY_ATTRIBUTE_CODES)
            ->get()
            ->sortBy(fn (Attribute $attr) => array_search($attr->code, self::MASTER_CATEGORY_ATTRIBUTE_CODES))
            ->values();
        if ($user) {
            $masterCategoryAttributes = $masterCategoryAttributes->filter(fn ($attr) => $this->canUserViewAttribute($user, $attr))->values();
        }
        // ถ้าต้นไม้ categories ($categoryIds ด้านบน) ถูก assign ไว้จริง แต่
        // ProductValue ของ pcatname/psubcatname/productgroupname ยังไม่เคยถูกเขียน
        // หรือค้างอยู่ (pivot ถูก sync มาจากที่อื่นที่ไม่เคยเรียก
        // ProductCategoryLinker::deriveLegacyCodesFromCategories() ให้จริง) ใช้
        // ค่านี้เป็น fallback ด้านล่างแทน ดูคอมเมนต์ที่ legacyCodesFromCategories()
        $legacyCategoryCodesByAttribute = ProductCategoryLinker::legacyCodesFromCategories($categoryIds);

        $masterCategoryAttributes->each(function (Attribute $attr) use ($user, &$values, $legacyCategoryCodesByAttribute) {
            $attr->editable = $this->canUserEditAttribute($user, $attr);

            // master-category attribute ไม่เคยอยู่ใน family_attributes เลย —
            // groupKey เป็น 'ungrouped' เสมอ (ดู loop สร้าง $values ด้านบน)
            $currentCode = collect($values[$attr->id]['ungrouped'] ?? [])
                ->flatMap(fn ($byLocale) => $byLocale)
                ->first(fn ($v) => is_string($v) && $v !== '');

            if (! $currentCode) {
                $currentCode = $legacyCategoryCodesByAttribute[$attr->code] ?? null;
                if ($currentCode) {
                    // เติมกลับเข้า $values ด้วย (โครงสร้างเดียวกับ loop สร้าง
                    // $values ด้านบน) ไม่งั้น productValues ที่ส่งให้ frontend
                    // จะยังว่างอยู่ดี ทั้งที่ dropdown ควรเลือกค่านี้ไว้แล้ว
                    $values[$attr->id]['ungrouped']['global']['default'] = $currentCode;
                }
            }

            if ($attr->code === self::MASTER_CATEGORY_ATTRIBUTE_CODES[0]) {
                $attr->load('options');

                return;
            }

            $attr->setRelation(
                'options',
                $currentCode ? AttributeOption::where('attribute_id', $attr->id)->where('code', $currentCode)->get() : collect(),
            );
        });

        return [
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'family_id' => $effectiveFamilyId,
                'family_code' => $family ? ($family->name ?: ucfirst($family->code)) : 'Default',
                'type' => ucfirst($product->type),
                'enabled' => (bool) $product->enabled,
                'show_on_home' => (bool) $product->show_on_home,
                'status' => $product->status,
                'configurable_attributes' => $product->configurable_attributes ?? [],
                'shopee_category_id' => $product->shopee_category_id,
                'lazada_category_id' => $product->lazada_category_id,
                'tiktok_category_id' => $product->tiktok_category_id,
                'woocommerce_category_id' => $product->woocommerce_category_id,
                'shopee_brand_id' => $product->shopee_brand_id,
                'lazada_brand_id' => $product->lazada_brand_id,
                'tiktok_brand_id' => $product->tiktok_brand_id,
                'woocommerce_brand_id' => $product->woocommerce_brand_id,
                // ใช้ ISO 8601 ที่มี UTC offset ระบุชัดเจน เพื่อให้ frontend
                // แปลงเป็นเวลาท้องถิ่นได้ ไม่ใช่แค่โชว์ string ดิบๆ ตรงๆ
                'created_at' => ($product->created_at ?? now())->toIso8601String(),
                'updated_at' => ($product->updated_at ?? now())->toIso8601String(),
                'translation_completeness' => $this->translationCompletenessByProduct(collect([$product]))[$product->id] ?? null,
            ],
            'assignedGroups' => $groupsData,
            'masterCategoryAttributes' => $masterCategoryAttributes->values(),
            'productTypeAttribute' => $this->productTypeAttributeFor($user),
            'productValues' => $values,
            'variants' => $variantsData,
            // มีค่าเฉพาะสินค้า configurable เท่านั้น — payload นี้หนักเป็นพิเศษ
            // (attribute ทุกตัวที่มี options ทั้งระบบ ~1.8MB, ดูคอมเมนต์ที่
            // configurableAttributeOptions()) และหน้า Edit ไม่มีช่องให้สลับ
            // Simple ⇄ Configurable แล้ว (ดูคอมเมนต์ "เดิมมีช่อง Product Type"
            // ใน edit.tsx) เลยไม่มีทางที่สินค้า simple จะต้องใช้ตัวเลือกนี้ระหว่าง
            // อยู่ในหน้าเดียวกันโดยไม่รีโหลด
            'configurableAttributes' => strtolower($product->type) === 'configurable' ? $this->configurableAttributeOptions() : [],
            'channels' => $channels,
            'channelGroups' => $channelGroups,
            'categoryIds' => $categoryIds,
            'publishedShopIds' => $product->platformShops()->pluck('sales_platform_shops.id')->all(),
            'associations' => $this->associationsFor($product),
            'canViewHistory' => auth()->user()?->hasPermission('products', 'view_history') ?? false,
            // Sales Channels panel มีสิทธิ์แยกของตัวเอง (resource `sales_channels`)
            // ไม่ได้พ่วงกับ products.edit_products ทั่วไปอีกต่อไป — ดู routes/
            // catalog.php ตรง updateChannels()/push-*/deactivate-*/*-status ทุกตัว
            'canViewSalesChannels' => auth()->user()?->hasPermission('sales_channels', 'view_sales_channels') ?? false,
            'canEditSalesChannels' => auth()->user()?->hasPermission('sales_channels', 'edit_sales_channels') ?? false,
            // Push/Deactivate/Delete-listing/status-check ต่อแพลตฟอร์ม (routes/
            // catalog.php's push-{platform}/deactivate-{platform}/{platform}-status/
            // delete-shopee) แยกสิทธิ์ของตัวเองต่อแพลตฟอร์มแล้ว (marketplace_{platform}.
            // push_products_{platform}) ไม่ได้พ่วงกับ sales_channels,edit_sales_channels
            // ทั่วไปข้างบนอีกต่อไป — canEditSalesChannels ยังคุมแค่การติ๊ก/บันทึกว่า
            // ช่องทางไหน "published" อยู่ (ข้ามแพลตฟอร์มในคำขอเดียว แยกไม่ได้) ส่วน flag
            // ต่อแพลตฟอร์มพวกนี้คุมว่าไอคอน push/deactivate ของแต่ละแพลตฟอร์มกดได้จริงไหม
            'canPushProducts' => [
                'lazada' => auth()->user()?->hasPermission('marketplace_lazada', 'push_products_lazada') ?? false,
                'shopee' => auth()->user()?->hasPermission('marketplace_shopee', 'push_products_shopee') ?? false,
                'tiktok' => auth()->user()?->hasPermission('marketplace_tiktok', 'push_products_tiktok') ?? false,
                'woocommerce' => auth()->user()?->hasPermission('marketplace_woocommerce', 'push_products_woocommerce') ?? false,
            ],
            // แผง "Master Categories" (หมวดหมู่/หมวดหมู่ย่อย/กลุ่มสินค้า) มีสิทธิ์ "แก้ไข"
            // แยกของตัวเอง (resource `master_categories`) ไม่ได้พ่วงกับ
            // products.edit_products ทั่วไปอีกต่อไป — ดู routes/catalog.php ตรง
            // updateMasterCategories() ตั้งใจไม่มี view แยก (ต่างจาก Sales Channels
            // ที่มีทั้งคู่) เพราะแผงนี้เป็นแค่ข้อมูลจัดหมวดหมู่พื้นฐาน ไม่มีเหตุผลต้องซ่อน
            // จากการดู — ดู docblock ของ migration backfill_master_categories_permissions
            'canEditMasterCategories' => auth()->user()?->hasPermission('master_categories', 'edit_master_categories') ?? false,
            // บอกหน้าแก้ไขว่าบันทึกแล้วระบบจะส่ง/ยกเลิกบน marketplace ให้อัตโนมัติหรือไม่
            // (QueueAutoMarketplaceSync) — ใช้เตือนในกล่องยืนยัน "บันทึกร่าง"
            'marketplaceAutoSync' => (bool) config('services.marketplace_sync.auto_enabled'),
            // ✓ ข้างหัวข้อ "แก้ไขสินค้า | SKU" — ร้านที่สินค้านี้ (หรือ variant) ผูกไว้ใน
            // Product Matching แล้ว ทุก platform (กฎเดียวกับคอลัมน์ Matching ของหน้า Product Mapping)
            'matchedShopNames' => $product->exists
                ? (ProductMatchStatus::matchedShopsByProduct(collect([$product->loadMissing('variants:id,parent_id')]), null, auth()->user())[$product->id] ?? [])
                : [],
            // ให้ frontend แปล attribute.master_source (โค้ดดิบ เช่น 'brands')
            // เป็นชื่อที่อ่านง่ายสำหรับ chip "Master: ..." บน field ของ attribute
            // นั้นๆ — รูปแบบเดียวกับที่ AttributeController ส่งให้หน้าแก้ไข
            // attribute ใช้เลือก master_source อยู่แล้ว (labelKey ค่อยไป t()
            // ที่ frontend แทนที่จะแปลที่นี่ เพื่อให้สลับภาษาได้ทันทีโดยไม่ต้อง
            // round-trip)
            'masterSources' => MasterAttributeOptionSync::pickerOptions(),
            // platform ที่มาจาก ?platform= ของ edit() ด้านบน (null ถ้าไม่ได้มาจาก
            // หน้า Products Mapping ของ marketplace ไหนเลย) — ให้ frontend ใช้ขึ้น
            // ข้อความ chip "Mapped to {{platform}} payload" คู่กับ
            // attribute.platform_field_mapping ที่ decorate ไว้ในทุก attribute
            // ด้านบนแล้ว (ดู platformFieldMappingsFor())
            'platformContext' => in_array($platform, self::VALID_PLATFORM_CONTEXTS, true) ? $platform : null,
        ];
    }

    /**
     * Attribute mapping ระดับ global (ไม่ผูกกับหมวดหมู่ ต่างจาก
     * shopeeMandatoryAttributeIds()/ฯลฯ ด้านบน) ของ platform ที่ระบุ — คืน
     * [attribute_id => ['target_field' => ..., 'label' => ..., 'is_custom' => bool]]
     * เฉพาะ attribute ที่มี mapping จริงเท่านั้น (target_field ไม่ null) ใช้
     * แสดง chip บนฟิลด์ในหน้า Edit Product ว่าฟิลด์ไหนป้อนเข้า payload ของ
     * platform ที่แอดมินกำลังโฟกัสอยู่ (มาจากหน้า Products Mapping) — 'label'
     * คือชื่อ field ที่จะเอาไป t() ฝั่ง frontend (ตรงกับ catalog.json key ตัวเดียว
     * กับ name/price/qty/weight/length/width/height/description/video ที่มีอยู่
     * แล้ว) หรือชื่อ platform attribute เฉพาะตัว (เมื่อ is_custom = true, เช่น
     * map เข้ากับ attribute_list ของ Shopee ไม่ใช่ field ตายตัว)
     */
    private function platformFieldMappingsFor(?string $platform): array
    {
        if (! in_array($platform, self::VALID_PLATFORM_CONTEXTS, true)) {
            return [];
        }

        $mappings = match ($platform) {
            'shopee' => ShopeeAttributeMapping::cachedList(),
            'lazada' => LazadaAttributeMapping::cachedList(),
            'tiktok' => TikTokAttributeMapping::cachedList(),
            'woocommerce' => WooCommerceAttributeMapping::cachedList(),
        };

        // ค่า target_field ของกลุ่ม custom-attribute ในแต่ละแพลตฟอร์ม — ใช้ค่าเดียวกับ
        // MarketplaceAttributeMappingController::CUSTOM_TARGET_FIELD แทนพิมพ์ซ้ำ
        $customTargetField = MarketplaceAttributeMappingController::CUSTOM_TARGET_FIELD[$platform];

        // ชื่อ platform attribute เฉพาะตัว (สำหรับ target_field แบบ custom
        // เท่านั้น) — Lazada เก็บชื่อไว้ในตัว mapping เองแล้ว (lazada_attribute_name)
        // ไม่ต้อง lookup เพิ่ม ส่วนอีกสามแพลตฟอร์มเก็บแค่ id เลย pluck ชื่อจาก
        // cachedList() ของ platform attribute นั้นมาจับคู่
        $customLabelsById = match ($platform) {
            'shopee' => ShopeeAttribute::cachedList()->pluck('name', 'id'),
            'tiktok' => TikTokAttribute::cachedList()->pluck('name', 'id'),
            'woocommerce' => WooCommerceAttribute::cachedList()->pluck('name', 'id'),
            default => collect(),
        };
        $customIdField = [
            'shopee' => 'shopee_attribute_id',
            'tiktok' => 'tiktok_attribute_id',
            'woocommerce' => 'woocommerce_attribute_id',
        ][$platform] ?? null;

        return $mappings
            ->whereNotNull('target_field')
            ->keyBy('attribute_id')
            ->map(function ($mapping) use ($platform, $customTargetField, $customLabelsById, $customIdField) {
                $isCustom = $mapping->target_field === $customTargetField;
                $label = $mapping->target_field;
                if ($isCustom) {
                    $label = $platform === 'lazada'
                        ? $mapping->lazada_attribute_name
                        : ($customLabelsById[$mapping->{$customIdField}] ?? null);
                }

                return [
                    'target_field' => $mapping->target_field,
                    'is_custom' => $isCustom,
                    'label' => $label,
                ];
            })
            ->filter(fn ($row) => $row['label'] !== null)
            ->all();
    }

    public function history(Product $product): JsonResponse
    {
        return response()->json(['history' => $this->versionHistoryFor($product)]);
    }

    /**
     * Same audit trail as history() above (every AuditLog row against this
     * product — plain field edits via the Auditable trait, plus the
     * domain-specific attribute_values_updated/variant_values_updated/
     * published_shops_updated/duplicated/pushed_to_{platform} events this
     * controller and SyncProductToMarketplaceJob record explicitly), just
     * reshaped for TimelinePanel (`{event, created_at, actor, diff}`) instead
     * of HistoryPanel's numbered-version table shape — a vertical "who did
     * what, when" view of the product for the Edit Product page's Timeline
     * tab. `category`/`subject_type`/`subject_id` are left out on purpose:
     * those only matter for UserController::history()'s multi-source query
     * (sign-in vs account vs work), and TimelinePanel already treats them as
     * optional for exactly this reason.
     */
    public function timeline(Product $product): JsonResponse
    {
        return response()->json([
            'timeline' => $this->versionHistoryFor($product)->map(fn (array $entry) => [
                'event' => $entry['event'],
                'created_at' => $entry['created_at'],
                'actor' => $entry['user'],
                'diff' => $entry['diff'],
            ])->values(),
        ]);
    }

    /**
     * เช็คแบบ read-only แบบเรียลไทม์ว่าสินค้านี้ live อยู่บน Lazada สำหรับ shop
     * นี้จริงๆ ตอนนี้หรือเปล่า — ถูกเรียกจากหน้า Edit Product ตอนเปิด dialog
     * ยืนยัน Push/Deactivate เพื่อให้เห็นสถานะปัจจุบันจริงๆ ของ Lazada แทนที่
     * จะใช้สถานะที่ cache ไว้ใน product_platform_shops (ซึ่งจะสดแค่เท่าที่
     * bulk sync ครั้งล่าสุดทำไว้ หรืออาจจะยังไม่เคย sync สินค้านี้เลยด้วยซ้ำ)
     * ดูที่ LazadaProductSyncService::checkLiveStatus()
     */
    public function checkLazadaStatus(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        try {
            return response()->json(LazadaProductSyncService::forShop($shop)->checkLiveStatus($product, $shop));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า LAZADA เลย — สร้างหรืออัปเดตลิสติ้งจริง
     * บนหน้าร้านของผู้ขาย เรียกได้เฉพาะ shop ที่สินค้านี้ถูกติ๊กว่า "published"
     * ไว้ชัดเจนแล้วเท่านั้น (ดูที่ platformShops()) ดังนั้นจะไม่มีทางถูกยิงไป
     * shop ที่ไม่มีใครเลือกไว้ได้
     *
     * ใช้วิธี queue แทนที่จะรันตรงๆ (ดูที่ queueMarketplaceSync()) — เมื่อก่อน
     * web worker จะค้างรอจน Lazada ตอบกลับ ไม่ว่าจะใช้เวลานานแค่ไหนก็ตาม
     */
    public function pushToLazada(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'lazada', 'push');
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า LAZADA เลย — ซ่อนลิสติ้งจริงออกจากหน้าร้าน
     * ใช้เงื่อนไข "published" เดียวกับ pushToLazada() แต่ที่ service layer จะมี
     * การเช็คเพิ่มอีกชั้นว่าสินค้านี้เคยถูก push ไปแล้วจริงๆ (ไม่งั้นก็ไม่มีอะไร
     * ให้ deactivate)
     */
    public function deactivateLazada(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'lazada', 'deactivate');
    }

    /**
     * ทำหน้าที่เหมือน checkLazadaStatus() ด้านบน แต่เป็นฝั่ง Shopee — ดูที่
     * ShopeeProductSyncService::checkLiveStatus() ว่าเช็คคำว่า "live" ยังไง
     * (เทียบกับ platform_item_id ที่เรา cache ไว้เอง ไม่ได้ค้นหาด้วย SKU
     * ฝั่ง Shopee)
     */
    public function checkShopeeStatus(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        try {
            return response()->json(ShopeeProductSyncService::forShop($shop)->checkLiveStatus($product, $shop));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า SHOPEE เลย — สร้างหรืออัปเดตลิสติ้งจริง
     * บนหน้าร้านของผู้ขาย ใช้เงื่อนไข "published" เดียวกับ pushToLazada()
     */
    public function pushToShopee(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'shopee', 'push');
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า SHOPEE เลย — ซ่อนลิสติ้งจริงออกจากหน้าร้าน
     * ใช้เงื่อนไข "published" เดียวกับ deactivateLazada()
     */
    public function deactivateShopee(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'shopee', 'deactivate');
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า SHOPEE เลย — ลบลิสติ้งจริงถาวร
     * (ShopeeProductSyncService::delete() ผ่าน v2.product.delete_item — ดู
     * docblock ของ ShopeeClient::deleteItem()) ยกเลิกไม่ได้จากฝั่ง Shopee
     * ใช้เงื่อนไข "published" เดียวกับ deactivateShopee() และใช้ infrastructure
     * queued-job ตัวเดียวกัน — ตอนนี้มีให้เฉพาะ Shopee เท่านั้น ยังไม่ได้ทำ
     * ให้ platform อื่นด้วย
     */
    public function deleteFromShopee(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'shopee', 'delete');
    }

    /**
     * ทำหน้าที่เหมือน checkLazadaStatus()/checkShopeeStatus() ด้านบน แต่แบบ
     * ลดสเปคลง — ดู docblock ของ TikTokProductSyncService::checkLiveStatus():
     * TikTok ยังไม่มี endpoint "Get Product" แบบรายชิ้นที่มีเอกสารรองรับ
     * ดังนั้นต่างจาก Lazada (ถามตรงจาก Lazada) หรือ Shopee (ถามผ่าน
     * platform_item_id) ตัวนี้จะสะท้อนแค่ข้อมูล product_platform_shops
     * ที่เรา cache ไว้เอง ไม่ใช่สถานะจริงของ TikTok ณ ตอนนั้น
     */
    public function checkTikTokStatus(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        try {
            return response()->json(TikTokProductSyncService::forShop($shop)->checkLiveStatus($product, $shop));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * ปุ่ม "Check live status" ในหน้ารายการสินค้า — รัน checkLazadaStatus()/
     * checkShopeeStatus()/checkTikTokStatus() (การเช็คจริงต่อ shop แบบเดียว
     * กับที่ dialog push/deactivate ในหน้า Edit ใช้) กับทุก shop ที่สินค้านี้
     * เชื่อมอยู่ เพื่อให้ cell "Sales Channels" ในหน้ารายการสะท้อนสถานะจริง
     * ปัจจุบันของแต่ละ platform แทนที่จะใช้แต่ค่าที่ bulk sync หรือ push
     * ครั้งล่าสุดทิ้ง cache ไว้ใน product_platform_shops เท่านั้น ถ้า shop ไหน
     * ตอบไม่ได้ (โดน rate limit, token หมดอายุ ฯลฯ) ก็ไม่ทำให้ shop อื่นล้ม
     * ตามไปด้วย — เก็บ error ของมันไว้แล้วส่งกลับไปพร้อมกับผลที่สำเร็จ
     */
    public function checkLiveStatus(Product $product): JsonResponse
    {
        $links = DB::table('product_platform_shops')
            ->join('sales_platform_shops', 'sales_platform_shops.id', '=', 'product_platform_shops.sales_platform_shop_id')
            ->join('sales_platforms', 'sales_platforms.id', '=', 'sales_platform_shops.sales_platform_id')
            ->where('product_platform_shops.product_id', $product->id)
            ->get(['sales_platform_shops.id as shop_id', 'sales_platform_shops.name as shop_name', 'sales_platforms.code as platform_code', 'sales_platforms.name as platform_name']);

        $errors = [];
        foreach ($links as $link) {
            $shop = SalesPlatformShop::find($link->shop_id);
            if (! $shop) {
                continue;
            }

            try {
                match ($link->platform_code) {
                    'lazada' => LazadaProductSyncService::forShop($shop)->checkLiveStatus($product, $shop),
                    'shopee' => ShopeeProductSyncService::forShop($shop)->checkLiveStatus($product, $shop),
                    'tiktok' => TikTokProductSyncService::forShop($shop)->checkLiveStatus($product, $shop),
                    'woocommerce' => WooCommerceProductSyncService::forShop($shop)->checkLiveStatus($product, $shop),
                    default => null,
                };
            } catch (\Throwable $e) {
                $errors[] = "{$link->platform_name} ({$link->shop_name}): {$e->getMessage()}";
            }
        }

        $liveRows = DB::table('product_platform_shops')
            ->join('sales_platform_shops', 'sales_platform_shops.id', '=', 'product_platform_shops.sales_platform_shop_id')
            ->join('sales_platforms', 'sales_platforms.id', '=', 'sales_platform_shops.sales_platform_id')
            ->where('product_platform_shops.product_id', $product->id)
            ->where('product_platform_shops.status', 'live')
            ->get(['sales_platforms.name as platform_name']);

        return response()->json([
            'sales_channels' => [
                'total' => $liveRows->count(),
                'platforms' => $liveRows->groupBy('platform_name')->map->count(),
            ],
            'checked' => $links->count(),
            'errors' => $errors,
        ]);
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า TIKTOK เลย — สร้างหรืออัปเดตลิสติ้งจริง
     * บนหน้าร้านของผู้ขาย ใช้เงื่อนไข "published" เดียวกับ pushToLazada()
     * ตอนนี้จะพังทุกสินค้า — ดู docblock ของ
     * TikTokProductSyncService::buildPayload() ว่าทำไม (ยังไม่รู้ warehouse_id
     * ของ TikTok และยังไม่มี mapping ต้นทาง product-attribute)
     */
    public function pushToTikTok(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'tiktok', 'push');
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า TIKTOK เลย — ซ่อนลิสติ้งจริงออกจากหน้าร้าน
     * ใช้เงื่อนไข "published" เดียวกับ deactivateLazada()
     */
    public function deactivateTikTok(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'tiktok', 'deactivate');
    }

    /**
     * ทำหน้าที่เหมือน checkLazadaStatus()/checkShopeeStatus()/checkTikTokStatus()
     * ด้านบน แต่เป็นฝั่ง WooCommerce — ดูที่
     * WooCommerceProductSyncService::checkLiveStatus() ว่าเช็คคำว่า "live"
     * ยังไง (ถามตรงจาก WooCommerce ด้วย SKU เหมือน Lazada ไม่ได้เชื่อ cache
     * เฉยๆ)
     */
    public function checkWoocommerceStatus(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        try {
            return response()->json(WooCommerceProductSyncService::forShop($shop)->checkLiveStatus($product, $shop));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า WOOCOMMERCE เลย — สร้างหรืออัปเดตลิสติ้ง
     * จริงในร้าน ใช้เงื่อนไข "published" เดียวกับ pushToLazada()
     */
    public function pushToWoocommerce(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'woocommerce', 'push');
    }

    /**
     * ยิงเขียนข้อมูลจริงแบบ live เข้า WOOCOMMERCE เลย — ตั้งลิสติ้งจริงเป็น
     * draft ซ่อนออกจากหน้าร้าน ใช้เงื่อนไข "published" เดียวกับ
     * deactivateLazada()
     */
    public function deactivateWoocommerce(Product $product, SalesPlatformShop $shop): JsonResponse
    {
        return $this->queueMarketplaceSync($product, $shop, 'woocommerce', 'deactivate');
    }

    /**
     * เติมชื่อภาษาอังกฤษของสินค้าตัวนี้ตัวเดียวเข้าไปในดิกชันนารีของ
     * TranslatePress — ดู docblock ของ TranslatePressTranslationSyncService
     * เพื่อดูขอบเขตความปลอดภัยที่แน่ชัด (แตะเฉพาะสินค้าที่ TranslatePress
     * เคย render ไปแล้วเท่านั้น) จะปฏิเสธถ้าความสมบูรณ์ของคำแปลยังไม่ถึง
     * 100% — บังคับตรงนี้ด้วย ไม่ใช่แค่ปิดปุ่มไว้ที่ frontend เพราะมันเขียน
     * เนื้อหาจริง (แม้จะเขียนทับได้ง่ายก็ตาม) ลงเว็บไซต์จริง
     *
     * ทำงานแบบ synchronous ต่างจาก marketplace push ที่ใช้ queue ด้านบน —
     * เพราะนี่คือการเขียน DB ตรงๆ ครั้งเดียวผ่าน SSH tunnel ที่ต้องเปิดปิด
     * ทุกครั้งอยู่แล้ว ไม่ใช่การเรียก API ของ platform ภายนอกที่ latency
     * ไม่แน่นอน เลยไม่มีอะไรต้อง poll
     */
    public function fillWoocommerceTranslationsForProduct(Product $product): JsonResponse
    {
        $completeness = $this->translationCompletenessByProduct(collect([$product]))[$product->id] ?? null;
        if ($completeness !== 100) {
            return response()->json([
                'message' => 'Translation must be 100% complete before pushing to TranslatePress (currently '.($completeness ?? 0).'%).',
            ], 422);
        }

        $tunnel = new WordPressTunnel;

        try {
            $tunnel->open();
            $db = new WordPressDatabase($tunnel->localPort());

            try {
                $result = (new TranslatePressTranslationSyncService($db))->fillOneProduct($product);
            } finally {
                $db->close();
            }
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } finally {
            $tunnel->close();
        }

        return response()->json($result);
    }

    /**
     * ใช้ร่วมกันโดย pushToLazada()/deactivateLazada()/pushToShopee()/
     * deactivateShopee()/pushToTikTok()/deactivateTikTok() — เช็คเงื่อนไข
     * "published" แบบ synchronous ก่อน (ไม่แพง เช็คในเครื่องเลย) แล้วส่งต่อ
     * การเขียนข้อมูล live จริงๆ ไปให้ SyncProductToMarketplaceJob แทนที่จะ
     * เรียก sync service ตรงนี้เอง ส่งกลับ 202 พร้อม job id ทันที ส่วน
     * frontend จะ poll marketplaceSyncJobStatus() เพื่อดูผลจริงทีหลัง
     */
    private function queueMarketplaceSync(Product $product, SalesPlatformShop $shop, string $platform, string $action): JsonResponse
    {
        // Role-scoped shop restriction (see User::canAccessShop()) — checked
        // even though the `marketplace_{$platform}` permission on the route
        // already passed, since that permission is platform-wide and says
        // nothing about *which* shop. Most roles have no restriction rows at
        // all and hit this for free (canAccessShop() short-circuits to true).
        if (! auth()->user()?->canAccessShop($shop)) {
            return response()->json([
                'message' => "You don't have access to '{$shop->name}'.",
            ], 403);
        }

        // ปิด "การเผยแพร่" (enabled) อยู่ = ไม่ให้ push ขึ้น marketplace — ไม่งั้น listing
        // จะขึ้นไปทั้งที่สวิตช์ปิด แล้วโดน auto-sync deactivate กลับในการบันทึกครั้งถัดไป
        // (QueueAutoMarketplaceSync) ส่วน deactivate/delete ยังทำได้ตามปกติ
        if ($action === 'push' && ! $product->enabled) {
            return response()->json([
                'message' => __('This product is not enabled for publishing — turn on "Publishing" and save before pushing.'),
            ], 422);
        }

        $isPublished = $product->platformShops()->where('sales_platform_shops.id', $shop->id)->exists();
        if (! $isPublished) {
            return response()->json([
                'message' => "'{$shop->name}' is not marked as published for this product — check the box next to it first.",
            ], 422);
        }

        // Fail fast, synchronously, instead of letting a doomed job get
        // queued and only discovering "no category mapped" once
        // SyncProductToMarketplaceJob runs it — each
        // {Platform}ProductSyncService::resolve{Platform}CategoryId()
        // method throws the exact same check, but only *after* dispatch.
        // Checked for 'push' only (deactivate/delete never touch category).
        if ($action === 'push' && ! $this->hasMarketplaceCategoryMapped($product, $platform, $shop)) {
            return response()->json([
                'message' => "This product has no {$platform} category set — set one under Marketplace Categories before pushing.",
            ], 422);
        }

        // เช็คแบบเดียวกันกับ category ด้านบน แต่สำหรับ brand — เพิ่งเพิ่มเข้ามา
        // ทีหลัง (เดิม brand ไม่เคยเป็นเงื่อนไขบังคับก่อน push เลยสักแพลตฟอร์ม)
        // ตอนนี้บังคับเหมือน category ทุกแพลตฟอร์ม แม้ในความเป็นจริง brand จะเป็น
        // ข้อมูล optional สำหรับ marketplace ส่วนใหญ่ (สินค้าจำนวนมากไม่มีแบรนด์จริง
        // ก็ยังขายได้) — เป็นการตัดสินใจของแอปนี้เองให้บังคับต้องเลือกอะไรสักอย่าง
        // ก่อนเสมอ (รวมถึงเลือกแถว "No Brand" ของ platform นั้นเองได้ ถ้ามีอยู่ใน
        // ชุดที่ sync มา) ไม่ใช่ปล่อยว่างเงียบๆ เหมือนที่เคยเป็นมา
        if ($action === 'push' && ! $this->hasMarketplaceBrandMapped($product, $platform, $shop)) {
            return response()->json([
                'message' => "This product has no {$platform} brand set — set one under Brand before pushing.",
            ], 422);
        }

        // มาสเตอร์สินค้าออนไลน์: a listing of this product on the shop edited on its store page
        // (OnlineProductController) is locked against pushes from PIM until it is handed back
        if ($action === 'push') {
            $managed = MarketplaceListing::managedLabel($product->id, $shop->id);
            if ($managed !== null) {
                return response()->json([
                    'code' => 'managed_on_store',
                    'message' => "รายการ {$managed} บน '{$shop->name}' จัดการบนหน้าร้าน (มาสเตอร์สินค้าออนไลน์) — คืนให้ PIM ก่อนจึงส่งจาก PIM ได้",
                ], 409);
            }
        }

        // ต้องผ่าน Product Matching ก่อน (ดู MarketplaceSyncGate::knownShopIds()) — ยังไม่
        // รู้จักบนร้านนี้ = จะกลายเป็นการสร้าง listing ใหม่ ต้องให้ผู้ใช้ยืนยันเอง
        // (frontend เห็น code not_matched แล้วถามยืนยัน → ส่งซ้ำพร้อม confirm_new_listing)
        if ($action === 'push' && ! request()->boolean('confirm_new_listing') && ! (new MarketplaceSyncGate)->knownOnShop($product, $shop)) {
            return response()->json([
                'code' => 'not_matched',
                'message' => "สินค้านี้ยังไม่ได้จับคู่ (Product Matching) กับ listing บน '{$shop->name}' — ถ้า push จะสร้างเป็นสินค้าใหม่บน platform",
            ], 409);
        }

        $syncJob = $this->dispatchMarketplaceSyncJob($product, $shop, $platform, $action);

        $message = match ($action) {
            'deactivate' => "Deactivation on '{$shop->name}' queued.",
            'delete' => "Permanent deletion from '{$shop->name}' queued.",
            default => "Push to '{$shop->name}' queued.",
        };

        return response()->json([
            'job_id' => $syncJob->id,
            'status' => 'queued',
            'message' => $message,
        ], 202);
    }

    /**
     * เช็คแบบ synchronous เบาๆ ก่อน dispatch job เท่านั้น (fail fast แทนที่จะ
     * ปล่อยให้ job ไปพังทีหลัง) — logic จริงย้ายไปอยู่ที่ MarketplaceSyncGate
     * แล้ว เพราะ AutoSyncProductToMarketplaceJob (auto-sync path) ต้องเช็ค
     * เงื่อนไขเดียวกันเป๊ะๆ โดยไม่มี HTTP request ให้ return 422
     */
    private function hasMarketplaceCategoryMapped(Product $product, string $platform, ?SalesPlatformShop $shop = null): bool
    {
        return (new MarketplaceSyncGate)->categoryMapped($product, $platform, $shop);
    }

    /**
     * ดูหมายเหตุที่ hasMarketplaceCategoryMapped() ด้านบน — logic ย้ายไปอยู่ที่
     * MarketplaceSyncGate เช่นกัน
     */
    private function hasMarketplaceBrandMapped(Product $product, string $platform, ?SalesPlatformShop $shop = null): bool
    {
        return (new MarketplaceSyncGate)->brandMapped($product, $platform, $shop);
    }

    /**
     * ตัวที่ queue job จริงๆ อยู่เบื้องหลัง queueMarketplaceSync() ด้านบน แต่
     * ไม่มีเงื่อนไข "published อยู่แล้ว" — ถูกใช้ซ้ำโดย pushBulk() (ด้านล่าง)
     * ที่จะ publish สินค้าให้ shop นี้เองก่อนอยู่แล้ว (ดูที่
     * Product::platformShops()) ดังนั้นเงื่อนไขนี้จะผ่านอยู่ดีในกรณีนั้น
     * ส่วนการ validate required-attribute ที่ทั้งสองฝั่งพึ่งพาอยู่นั้นอยู่ใน
     * SyncProductToMarketplaceJob → {Platform}ProductSyncService ไม่ได้
     * ถูกกระทบจากการแยกฟังก์ชันนี้แต่อย่างใด
     *
     * ตัวสร้าง record + dispatch job จริงๆ ย้ายไปอยู่ที่
     * MarketplaceSyncDispatcher แล้ว เพราะ auto-sync path (ดู
     * AutoSyncProductToMarketplaceJob) ต้องการทำแบบเดียวกันเป๊ะๆ โดยไม่มี
     * auth()->id() ให้เรียก (ไม่มี request อยู่เบื้องหลัง)
     */
    private function dispatchMarketplaceSyncJob(Product $product, SalesPlatformShop $shop, string $platform, string $action): ProductMarketplaceSyncJob
    {
        return (new MarketplaceSyncDispatcher)->queue($product, $shop, $platform, $action, auth()->id());
    }

    /**
     * ปิดแล้ว — เดิมเป็นปุ่ม bulk "Share" ของหน้ารายการสินค้า / "Push ที่เลือก" ของหน้า Product
     * Mapping ตอนนี้การเขียนขึ้น marketplace ทำได้จาก step "Push" ของหน้า Map สินค้าทีละสินค้า
     * เท่านั้น (PlatformPushController) — route ยังอยู่เพื่อตอบ error ชัดๆ แทน 404
     */
    public function pushBulk(Request $request): RedirectResponse
    {
        // ปิดแล้ว — การเขียนขึ้น marketplace (push / ปิดการขาย / ลบ) ทำได้จาก step "Push" ของ
        // หน้า Map สินค้า (Product Mapping) ทีละสินค้าเท่านั้น (ดู PlatformPushController)
        return back()->with('error', 'การ Push / ปิดการขายหลายรายการถูกปิดแล้ว — ทำได้ที่ step "Push" ในหน้า Map สินค้าของแต่ละ platform');
    }

    /**
     * ปิดแล้ว — คู่หูของ pushBulk() ด้านบน (ปิดการขายหลายรายการ) ทำได้ที่ step "Push" ของหน้า
     * Map สินค้าทีละสินค้าเท่านั้น
     */
    public function deactivateBulk(Request $request): RedirectResponse
    {
        // ปิดแล้ว — การเขียนขึ้น marketplace (push / ปิดการขาย / ลบ) ทำได้จาก step "Push" ของ
        // หน้า Map สินค้า (Product Mapping) ทีละสินค้าเท่านั้น (ดู PlatformPushController)
        return back()->with('error', 'การ Push / ปิดการขายหลายรายการถูกปิดแล้ว — ทำได้ที่ step "Push" ในหน้า Map สินค้าของแต่ละ platform');
    }

    /**
     * ถูก poll โดยหน้า Edit Product หลังจาก pushToLazada()/pushToShopee()/
     * deactivateLazada()/deactivateShopee() ตอบ response "queued" เริ่มต้น
     * กลับมา จนกว่า status จะไม่ใช่ queued/processing แล้ว
     */
    public function marketplaceSyncJobStatus(Product $product, ProductMarketplaceSyncJob $syncJob): JsonResponse
    {
        if ((int) $syncJob->product_id !== (int) $product->id) {
            abort(404);
        }

        return response()->json([
            'job_id' => $syncJob->id,
            'status' => $syncJob->status,
            'message' => $syncJob->message,
            'result' => $syncJob->result,
        ]);
    }

    /**
     * Optimistic concurrency check for every write path that persists to
     * this product (the main save plus the per-panel Sales Channels /
     * Master Categories saves — see updateChannels()/updateMasterCategories()).
     * The client round-trips the `updated_at` it was handed at page-load
     * (buildProductFormProps(), as an ISO-8601 string via toIso8601String())
     * back as `expected_updated_at` on every save; if the row has since been
     * saved by someone else — another device, another tab, a teammate — this
     * won't match and the save is rejected before anything is written,
     * instead of silently overwriting whatever they just saved with this
     * request's now-stale form state.
     *
     * There's no dedicated version/lock column on `products` to compare
     * against (the `product_versions` table some earlier migration added
     * for this purpose was never wired up to anything — nothing reads or
     * writes it) so `updated_at` is what's available. `$product` must be
     * freshly read under `lockForUpdate()` inside the same transaction
     * right before this call — see update()/updateChannels()/
     * updateMasterCategories() — so the comparison is against the row's
     * true current state, not whatever this request's route-bound instance
     * happened to load before another request's write landed.
     *
     * `expected_updated_at` is optional/nullable — omitting it (e.g. some
     * future caller that doesn't send it) skips the check entirely rather
     * than failing closed, matching how every other optional field in this
     * controller behaves.
     */
    private function assertNotStale(Request $request, Product $product): void
    {
        $expected = $request->input('expected_updated_at');
        if ($expected === null || $expected === '' || $product->updated_at === null) {
            return;
        }

        try {
            $matches = Carbon::parse($expected)->equalTo($product->updated_at);
        } catch (\Exception $e) {
            // ค่าที่ส่งมา parse ไม่ขึ้นเลย (เช่น format ผิดจริงๆ) — ปล่อยผ่านแทนที่จะ
            // บล็อกการเซฟเพราะ bug ฝั่ง client ที่ไม่เกี่ยวกับการชนกันของข้อมูลจริงๆ
            return;
        }

        if (! $matches) {
            throw ValidationException::withMessages([
                'conflict' => 'This product was updated by someone else since you opened this page. Reload the page to see the latest version before saving your changes.',
            ]);
        }
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $this->forProduct($product);
        $this->trimSkuInputs($request);

        // ฟิลด์ SKU ถูก disabled ไว้แล้วในหน้าแก้ไข (products/edit.tsx) เลยไม่ควร
        // เปลี่ยนค่าได้ผ่าน UI ปกติ — แต่ยังกันไว้ฝั่ง backend อีกชั้นเผื่อมีการยิง
        // request ตรงๆ (เช่น API/devtools) เฉพาะตอนค่าที่ส่งมาจริงๆ ต่างจากค่าเดิม
        // ในระบบเท่านั้นถึงจะบังคับ regex — ป้องกันไม่ให้ SKU เก่าที่เคยกรอกไว้ก่อน
        // มีกฎนี้ (อาจมีอักขระอื่นปนอยู่) ทำให้ save ฟิลด์อื่นไม่ผ่านไปด้วย
        //
        // เทียบกับค่าที่ trim() แล้วทั้งสองฝั่ง (ไม่ใช่แค่ฝั่ง request) — ไม่งั้น
        // ถ้า SKU เดิมใน DB มีช่องว่างหน้า/หลังติดมาด้วย (ข้อมูลเก่าก่อนมี trim
        // ฝั่งนี้) ค่าที่ trim แล้วจาก trimSkuInputs() ด้านบนจะเทียบไม่ตรงกับค่าเดิม
        // ที่ยังไม่ได้ trim เสมอ ทำให้ระบบเข้าใจผิดว่า "เปลี่ยนแล้ว" ทั้งที่ผู้ใช้ไม่ได้
        // แตะฟิลด์นี้เลย (มันถูก disabled อยู่) แล้วไปบังคับ regex ใหม่กับ SKU เก่าที่
        // มีอักขระอื่นปนอยู่ด้วย จน save ไม่ผ่านอีกเลยตลอดกาล เพราะแก้ฟิลด์นี้เองไม่ได้
        $skuChanged = $request->input('sku') !== trim((string) $product->sku);

        $validator = Validator::make($request->all(), [
            'sku' => [
                'required', 'string', 'max:100',
                'unique:products,sku,'.$product->id,
                ...($skuChanged ? ['regex:'.self::SKU_REGEX] : []),
            ],
            // ไม่บังคับแล้ว (เอาช่อง Family ออกจากหน้าแก้ไขไปแล้ว — เลือกกลุ่มสินค้า
            // ที่แผง "Master Categories" แทน) สินค้าที่สร้างใหม่ทุกตัวตอนนี้ไม่มี
            // family_id ติดมาตั้งแต่ต้นด้วยซ้ำ (ดู store()) ถ้ายังบังคับ required
            // อยู่ ปุ่ม Save Product หลักจะ error ทุกครั้งสำหรับสินค้าพวกนี้
            'family_id' => ['nullable', 'exists:attribute_families,id'],
            'type' => ['required', 'in:simple,configurable,Simple,Configurable'],
            'enabled' => ['required', 'boolean'],
            'show_on_home' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'required', Rule::in(Product::STATUSES)],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['exists:categories,id'],
            'shopee_category_id' => ['nullable', 'integer', 'exists:shopee_categories,id'],
            'lazada_category_id' => ['nullable', 'integer', 'exists:lazada_categories,id'],
            'tiktok_category_id' => ['nullable', 'integer', 'exists:tiktok_categories,id'],
            'woocommerce_category_id' => ['nullable', 'integer', Rule::exists('woocommerce_categories', 'id')->where('woocommerce_site_id', WooCommerceSiteContext::current()->primaryId() ?? 0)], // primary site's column
            'shopee_brand_id' => ['nullable', 'integer', 'exists:shopee_brands,id'],
            'lazada_brand_id' => ['nullable', 'integer', 'exists:lazada_brands,id'],
            'tiktok_brand_id' => ['nullable', 'integer', 'exists:tiktok_brands,id'],
            'woocommerce_brand_id' => ['nullable', 'integer', Rule::exists('woocommerce_brands', 'id')->where('woocommerce_site_id', WooCommerceSiteContext::current()->primaryId() ?? 0)], // primary site's column
            'published_shop_ids' => ['nullable', 'array'],
            'published_shop_ids.*' => ['exists:sales_platform_shops,id'],
            'associations' => ['nullable', 'array'],
            'associations.related' => ['nullable', 'array'],
            'associations.related.*' => ['exists:products,id'],
            'associations.up_sell' => ['nullable', 'array'],
            'associations.up_sell.*' => ['exists:products,id'],
            'associations.cross_sell' => ['nullable', 'array'],
            'associations.cross_sell.*' => ['exists:products,id'],
            'values' => ['nullable', 'array'],
            'configurable_attributes' => ['nullable', 'array'],
            'configurable_attributes.*' => ['integer', 'exists:attributes,id'],
            'variants' => ['nullable', 'array'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.sku' => ['required_if:type,configurable', 'string', 'max:100', 'distinct'],
            'variants.*.price' => ['nullable', 'numeric'],
            'variants.*.qty' => ['nullable', 'integer'],
            'variants.*.attributes' => ['nullable', 'array'],
        ], [
            'sku.regex' => 'SKU may only contain letters, numbers, dashes (-) and underscores (_).',
        ]);

        // เช็คกันแบบเดียวกับตอน store() เรื่อง "attribute id ใน variants.*.attributes
        // ที่ไม่รู้จัก" — ดูคอมเมนต์ตรงนั้นได้เลย เมื่อก่อน update() ไม่มีการเช็ค field
        // นี้เลย ปล่อยผ่านแบบไม่ validate อะไรเลย
        // variant SKU เก่าที่มีอยู่แล้วก่อนกฎ regex นี้ (อาจมีอักขระอื่นปนอยู่)
        // ต้อง grandfather เหมือนฟิลด์ sku หลักด้านบน — บังคับ regex เฉพาะแถวที่
        // ค่าจริงๆ เปลี่ยนไปจากเดิม (หรือเป็นแถว variant ใหม่ที่ยังไม่มี id)
        // เท่านั้น ไม่งั้น save สินค้าเก่าที่มี variant SKU ไม่ตรง pattern จะพังไปด้วย
        // — ต้อง trim() ค่าที่ดึงมาจาก DB ด้วย (ไม่ใช่แค่ค่าที่ส่งมาจาก request)
        // ไม่งั้น variant SKU เก่าที่มีช่องว่างติดมาด้วยจะเทียบไม่ตรงกับค่าที่ trim
        // แล้วเสมอ ทำให้ระบบเข้าใจผิดว่า "เปลี่ยนแล้ว" ทั้งที่ผู้ใช้ไม่ได้แก้อะไรเลย
        // (บั๊กเดียวกับที่เจอใน $skuChanged ของฟิลด์ sku หลักด้านบน)
        $existingVariantSkus = Product::where('parent_id', $product->id)
            ->pluck('sku', 'id')
            ->map(fn ($sku) => trim((string) $sku));

        // ออกจาก New ไปแล้ว ย้อนกลับมา New ไม่ได้ (ดู Product::canChangeStatus())
        $validator->after(function ($validator) use ($request, $product) {
            $requested = $request->input('status');
            if (is_string($requested) && ! Product::canChangeStatus($product->status, $requested)) {
                $validator->errors()->add('status', __('Status cannot be changed back to New once the product has left New.'));
            }
        });

        $validator->after(function ($validator) use ($request) {
            $validAttributeIds = null;

            foreach ((array) $request->input('variants', []) as $index => $variant) {
                $attributeIds = array_keys((array) ($variant['attributes'] ?? []));
                if (empty($attributeIds)) {
                    continue;
                }

                $validAttributeIds ??= Attribute::pluck('id')->map(fn ($id) => (string) $id)->all();
                $unknown = array_diff(array_map('strval', $attributeIds), $validAttributeIds);

                foreach ($unknown as $badId) {
                    $validator->errors()->add("variants.{$index}.attributes", "Unknown attribute id \"{$badId}\".");
                }
            }
        });

        $validator->after(function ($validator) use ($request, $existingVariantSkus) {
            foreach ((array) $request->input('variants', []) as $index => $variant) {
                $sku = trim((string) ($variant['sku'] ?? ''));
                if ($sku === '') {
                    continue;
                }

                $variantId = $variant['id'] ?? null;
                $oldSku = $variantId ? ($existingVariantSkus[$variantId] ?? null) : null;

                if ($sku !== $oldSku && ! preg_match(self::SKU_REGEX, $sku)) {
                    $validator->errors()->add(
                        "variants.{$index}.sku",
                        'SKU may only contain letters, numbers, dashes (-) and underscores (_).'
                    );
                }
            }
        });

        $validated = $validator->validate();

        $lostPlatformMappings = [];

        DB::transaction(function () use ($validated, $request, $product, &$lostPlatformMappings) {
            // lockForUpdate() ก่อน ไม่ใช่แค่เช็ค $product->updated_at ที่โหลดมา
            // ตั้งแต่ต้น request — ป้องกัน race แคบๆ ที่ request คู่ขนานอีกตัว
            // insert/update แถวนี้เสร็จไปแล้วระหว่างที่ request นี้กำลัง validate
            // อยู่ (ก่อนถึงบรรทัดนี้) ให้เห็นค่าจริงที่สุดเท่าที่จะทำได้ ก่อนตัดสินใจ
            // ว่าค่าที่ client ถืออยู่ล้าสมัยหรือยัง ($product ตัวเดิมยังใช้ต่อได้
            // ปกติด้านล่าง — lock เป็น row-level lock ในฐานข้อมูล ไม่ผูกกับ
            // instance ของ Eloquent ตัวไหนเป็นการเฉพาะ)
            $this->assertNotStale($request, Product::where('id', $product->id)->lockForUpdate()->firstOrFail());

            $oldCategoryIds = $product->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->sort()->values()->all();

            // Captured before update() below overwrites these — used once the
            // PIM category assignment has fully settled for this request, by
            // reconcilePlatformCategoryOverrides() further down.
            $oldPlatformCategoryOverrides = $product->only([
                'shopee_category_id', 'lazada_category_id', 'tiktok_category_id', 'woocommerce_category_id',
            ]);

            $product->update([
                'sku' => $validated['sku'],
                'family_id' => $validated['family_id'] ?? null,
                'type' => strtolower($validated['type']),
                // เผยแพร่ได้เฉพาะสถานะ Active — เปลี่ยนเป็น Hold/Delete (หรือยังเป็น New) = ไม่เผยแพร่ทันที
                // enabled ที่เปลี่ยนเป็น false จะไป trigger ProductDataChanged → ยกเลิกการขายบน
                // Marketplace อัตโนมัติ (QueueAutoMarketplaceSync) เหมือนปิดสวิตช์เอง
                'enabled' => $validated['enabled'] && Product::canPublishWithStatus($validated['status'] ?? $product->status),
                'show_on_home' => $validated['show_on_home'] ?? (bool) $product->show_on_home,
                'status' => $validated['status'] ?? $product->status,
                'configurable_attributes' => $validated['configurable_attributes'] ?? $product->configurable_attributes,
                'shopee_category_id' => $validated['shopee_category_id'] ?? null,
                'lazada_category_id' => $validated['lazada_category_id'] ?? null,
                'tiktok_category_id' => $validated['tiktok_category_id'] ?? null,
                'woocommerce_category_id' => $validated['woocommerce_category_id'] ?? null,
                'shopee_brand_id' => $validated['shopee_brand_id'] ?? null,
                'lazada_brand_id' => $validated['lazada_brand_id'] ?? null,
                'tiktok_brand_id' => $validated['tiktok_brand_id'] ?? null,
                'woocommerce_brand_id' => $validated['woocommerce_brand_id'] ?? null,
                'updated_by' => $request->user()?->id,
            ]);

            $newCategoryIds = collect($validated['category_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $product->categories()->sync($newCategoryIds);
            $categoryChanged = $oldCategoryIds !== $newCategoryIds;

            if ($categoryChanged) {
                ProductCategoryLinker::deriveLegacyCodesFromCategories($product, $newCategoryIds);

                // categories()->sync() never fires Product's own model events
                // (it's a pivot-table change, not a $product->save()) — same
                // reasoning as the published_shops_updated log right below.
                ProductCategoryLinker::recordChange($product, $oldCategoryIds, $newCategoryIds, ProductCategoryLinker::SOURCE_PRODUCT_EDIT);
            }

            $oldShopIds = $product->platformShops()->pluck('sales_platform_shops.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $newShopIds = collect($validated['published_shop_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $product->platformShops()->sync($newShopIds);
            if ($oldShopIds !== $newShopIds) {
                AuditLog::record('published_shops_updated', $product, ['shop_ids' => $oldShopIds], ['shop_ids' => $newShopIds]);
            }

            $this->syncAssociations($product, $validated['associations'] ?? []);

            // ฝั่ง frontend ส่ง values เป็น array ซ้อนกัน 4 ชั้น: attribute_id ->
            // groupKey (attribute_group_id เป็น string หรือ 'ungrouped') ->
            // channelKey ('global' หรือ channel id) -> localeKey ('default'
            // หรือ locale id) -> value — flattenGroupedValues() ยุบชั้น
            // attribute_id/groupKey ทั้งสองเข้าเป็น composite key เดียว
            // "attributeId|groupKey" ทันที เพื่อให้ทุก loop ด้านล่าง (เช็ค
            // required/unique, เพดานไฟล์ gallery/video, loop merge ไฟล์อัปโหลด,
            // loop บันทึกค่าจริง) ยังคงเป็นโครงสร้าง 3 ชั้น (channelKey ->
            // localeKey -> value) แบบเดิมได้เกือบทั้งหมด แทนที่จะต้องแก้ทุก loop
            // ให้ลึกขึ้นอีกชั้น — ตัวเดียวกันนี้ยังใช้ flatten
            // $request->file('values') ด้วย เพราะไฟล์ก็ซ้อนแบบเดียวกัน
            $values = $this->flattenGroupedValues($request->input('values', []));

            // pcatname/psubcatname/productgroupname (แผง "Master Categories" มุมขวาของหน้าแก้ไข — ดู
            // buildProductFormProps()) มากับ $values — ใช้เลือกหมวดเท่านั้น (ดู assignCategory ด้านล่าง)
            $masterCategoryAttributeIds = Attribute::whereIn('code', self::MASTER_CATEGORY_ATTRIBUTE_CODES)->pluck('id');
            // pcatname/psubcatname/productgroupname ไม่เคยอยู่ใน family_attributes
            // เลย (ไม่ได้ผูกกับ group ไหนทั้งนั้น) — groupKey ของฟิลด์พวกนี้เป็น
            // 'ungrouped' เสมอฝั่ง frontend (ดู renderMasterCategoryField())
            //
            // อ่าน 'default' ก่อน แล้ว fallback ไป locale ไหนก็ได้ที่มีค่า — ถ้า
            // attribute พวกนี้ถูกติ๊ก is_locale_based ไว้ (เป็นอยู่จริงใน DB) frontend
            // จะส่งค่ามาใต้ locale id (เช่น '1') ไม่ใช่ 'default' เดิมอ่านแค่ 'default'
            // เลยได้ค่าว่างทั้ง 3 ตัว → เข้าใจว่าผู้ใช้ล้าง
            // ทิ้งหมด → detach category ทั้งหมดของสินค้า (บั๊กจริง: กด Save ของแผง
            // Master Categories แล้ว พอกด Save Product ตระกูลแอตทริบิวต์หายต้องกด
            // บันทึกแผงนี้ใหม่อีกรอบ)
            $masterCategoryCodeByAttribute = $masterCategoryAttributeIds
                ->filter(fn ($attributeId) => isset($values["{$attributeId}|ungrouped"]['global']))
                ->mapWithKeys(fn ($attributeId) => [$attributeId => $attributeId])
                ->map(function ($attributeId) use ($values) {
                    $localeValues = $values["{$attributeId}|ungrouped"]['global'] ?? [];
                    if (! is_array($localeValues)) {
                        return null;
                    }
                    // หน้าแก้ไขปัจจุบันส่งค่าที่ 'default' เสมอ (ดู masterCategoryValueKeys ใน
                    // edit.tsx) — มี key นี้ = ใช้ค่านี้ แม้จะว่าง (ผู้ใช้ล้างเอง) ไม่ไปหยิบค่าเก่า
                    // จากช่องภาษาที่ค้างอยู่แทน fallback ไปช่องภาษาเฉพาะ client รุ่นเก่าที่ไม่ส่ง 'default'
                    if (array_key_exists('default', $localeValues)) {
                        $default = $localeValues['default'];

                        return is_string($default) && $default !== '' ? $default : null;
                    }

                    return collect($localeValues)->first(fn ($code) => is_string($code) && $code !== '');
                });
            // แผง Master Categories อยู่ในคำขอนี้ → ตั้งหมวดใน product_category (ที่เก็บหมวดที่เดียว — DB cleanup
            // Phase 3b) จากหมวดลึกสุดที่เลือก code ทั้ง 4 ตัวคำนวณตาม (ProductCategoryLinker::assignCategory) และ
            // เอา 3 ฟิลด์นี้ออกจาก $values — ไม่ให้ loop บันทึกค่าทั่วไปด้านล่างเขียน code ที่ผู้ใช้ส่งมาทับค่าที่คำนวณ
            if ($masterCategoryCodeByAttribute->isNotEmpty()) {
                $codeOfAttribute = Attribute::whereIn('id', $masterCategoryCodeByAttribute->keys())->pluck('code', 'id');
                try {
                    $chosenCategoryId = ProductCategoryLinker::categoryIdFromCodes(
                        $masterCategoryCodeByAttribute->mapWithKeys(fn ($code, $attributeId) => [$codeOfAttribute[$attributeId] => $code])->all()
                    );
                } catch (\DomainException $e) {
                    throw ValidationException::withMessages(['productgroupname' => $e->getMessage()]);
                }
                ProductCategoryLinker::assignCategory($product, $chosenCategoryId);
            }
            foreach ($masterCategoryAttributeIds as $masterCategoryAttributeId) {
                unset($values["{$masterCategoryAttributeId}|ungrouped"]);
            }

            // Only NOW is the PIM category assignment truly settled for this
            // request — categories()->sync() above and ProductCategoryLinker::assignCategory()
            // just above can each independently change it (the tree picker vs.
            // the Master Categories panel's own values), so this has to read
            // the category set fresh rather than trust $newCategoryIds, which
            // only reflects the first of those two steps.
            $finalCategoryIds = $product->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($finalCategoryIds !== $oldCategoryIds) {
                $lostPlatformMappings = $this->reconcilePlatformCategoryOverrides($product, $oldCategoryIds, $finalCategoryIds, $oldPlatformCategoryOverrides);
                // หมวดเปลี่ยนจากแผง Master Categories — code หมวดไม่ผ่าน loop บันทึกค่าแล้ว ($valuesChanged ไม่จับ)
                // ต้องตั้ง $categoryChanged เอง ไม่งั้น ProductDataChanged (auto-sync marketplace/cache หน้าร้าน) ไม่ยิง
                if (! $categoryChanged) {
                    $categoryChanged = true;
                    ProductCategoryLinker::recordChange($product, $oldCategoryIds, $finalCategoryIds, ProductCategoryLinker::SOURCE_MASTER_PANEL);
                }
            }

            // เก็บ error แบบ "values.{attributeId}" => message ไว้ตรงนี้ ทั้งจาก
            // รอบอัปโหลดไฟล์และรอบเช็ค required/unique ด้านล่าง แล้วค่อยโยน
            // ValidationException รวมกันทีเดียว เพื่อให้การบันทึกทั้งหมด
            // ถูกยกเลิกไปพร้อมกัน (transaction rollback) แทนที่จะบันทึกไปครึ่งๆ
            // กลางๆ แล้วมาสะดุดที่ field ที่ผิด
            $valueErrors = [];

            $storeAttributeFile = function (Attribute $attribute, $file) use (&$valueErrors) {
                if (! $file) {
                    return null;
                }

                // ใช้กฎเดียวกับ field รูปภาพ/ไฟล์ของ CategoryController (รูป 4MB,
                // ไฟล์ทั่วไป 10MB) — เมื่อก่อน loop นี้เก็บไฟล์ที่อัปโหลดได้ทุกชนิด
                // โดยไม่จำกัด mime-type หรือขนาดเลย ส่วนวิดีโอแยกเงื่อนไขเอง:
                // เฉพาะ MP4 เท่านั้น ขนาดไม่เกิน 100MB — ให้ตรงกับข้อกำหนดอัปโหลด
                // วิดีโอของ Lazada เอง เพราะ attribute นี้มีไว้ใช้กับฟิลด์ "video"
                // (Video URL) ที่เป็น optional ของ Lazada
                $rules = match (true) {
                    in_array($attribute->type, ['image', 'gallery'], true) => ['image', 'max:4096'],
                    $attribute->type === 'video' => ['file', 'mimes:mp4', 'max:102400'],
                    default => ['file', 'max:10240'],
                };

                $validator = Validator::make(['file' => $file], ['file' => $rules]);

                if ($validator->fails()) {
                    $valueErrors["values.{$attribute->id}"] = "{$attribute->name}: ".$validator->errors()->first('file');

                    return null;
                }

                // ระยะเวลา/ขนาดของไฟล์ validator ของ Laravel เช็คให้ไม่ได้ —
                // เลยทำเป็นรอบที่สอง เช็คต่อเมื่อ mime/size ผ่านแล้วเท่านั้น
                // เพื่อให้ไฟล์ผิดฟอร์แมตโดน error ที่เจาะจงกว่าและถูกกว่าด้านบน
                // แทนที่จะให้ getID3 พยายามอ่านไฟล์ (แล้วน่าจะพังอยู่ดี)
                if ($attribute->type === 'video') {
                    $videoError = $this->validateVideoConstraints($file);
                    if ($videoError !== null) {
                        $valueErrors["values.{$attribute->id}"] = "{$attribute->name}: {$videoError}";

                        return null;
                    }
                }

                if (in_array($attribute->type, ['image', 'gallery'], true)) {
                    $imageError = $this->validateImageConstraints($file);
                    if ($imageError !== null) {
                        $valueErrors["values.{$attribute->id}"] = "{$attribute->name}: {$imageError}";

                        return null;
                    }
                }

                return $file->store('product-attributes', 'public');
            };

            foreach ($this->flattenGroupedValues($request->file('values', [])) as $compositeKey => $channelFiles) {
                $attributeId = $this->attributeIdFromCompositeKey($compositeKey);
                $attribute = Attribute::find($attributeId);
                if (! $attribute) {
                    continue;
                }

                if (is_array($channelFiles)) {
                    foreach ($channelFiles as $channelKey => $localeFiles) {
                        if (is_array($localeFiles)) {
                            foreach ($localeFiles as $localeKey => $file) {
                                if (is_array($file)) {
                                    // Gallery/Video: ตอนนี้ frontend ส่ง path เดิมที่ยังเก็บไว้
                                    // (เป็น string) ปนมากับไฟล์ใหม่ที่เพิ่งเลือก โดยอยู่ใน
                                    // index เดียวกันของ array คำขอแบบ multipart จะแยก
                                    // ไฟล์อัปโหลดกับ field ธรรมดาออกจากกันเสมอแม้อยู่ใน
                                    // array เดียวกัน ดังนั้น string ที่เก็บไว้จึงรอดมาอยู่ใน
                                    // $values ผ่านการอ่าน input() ด้านบนอยู่แล้ว — ให้เอา
                                    // path ของไฟล์ใหม่ที่เพิ่งอัปโหลดมารวมกลับเข้าไปแทนที่จะ
                                    // ทิ้งไป (เมื่อก่อนอัปโหลดใหม่ทีนึงจะทับ gallery/video ทั้งหมด)
                                    $keptPaths = array_values(array_filter(
                                        (array) ($values[$compositeKey][$channelKey][$localeKey] ?? []),
                                        fn ($v) => is_string($v) && $v !== ''
                                    ));
                                    $incomingFiles = array_values(array_filter($file));

                                    $isVideo = $attribute->type === 'video';
                                    $maxCount = $isVideo ? self::MAX_VIDEO_COUNT : self::MAX_GALLERY_IMAGES;
                                    $noun = $isVideo ? 'videos' : 'images';

                                    // เช็คก่อนที่จะเก็บไฟล์ที่ส่งเข้ามาแม้แต่ไฟล์เดียว
                                    // (ไม่ใช่เช็คทีหลัง) เพื่อไม่ให้คำขอที่เกิน limit
                                    // ทิ้งไฟล์กำพร้าไว้บน disk โดยไม่มี product_values
                                    // row ไหนอ้างอิงถึงเลย
                                    if (count($keptPaths) + count($incomingFiles) > $maxCount) {
                                        $valueErrors["values.{$attributeId}"] = "{$attribute->name}: You can upload up to {$maxCount} {$noun}.";

                                        continue;
                                    }

                                    $newPaths = array_values(array_filter(array_map(
                                        fn ($f) => $storeAttributeFile($attribute, $f),
                                        $incomingFiles
                                    )));
                                    $values[$compositeKey][$channelKey][$localeKey] = json_encode(array_merge($keptPaths, $newPaths));
                                } elseif ($file) {
                                    $path = $storeAttributeFile($attribute, $file);
                                    if ($path) {
                                        $values[$compositeKey][$channelKey][$localeKey] = $path;
                                    }
                                }
                            }
                        } elseif ($localeFiles) {
                            $path = $storeAttributeFile($attribute, $localeFiles);
                            if ($path) {
                                $values[$compositeKey][$channelKey]['default'] = $path;
                            }
                        }
                    }
                } elseif ($channelFiles) {
                    $path = $storeAttributeFile($attribute, $channelFiles);
                    if ($path) {
                        $values[$compositeKey]['global']['default'] = $path;
                    }
                }
            }

            $touchedAttributeIds = collect($values)->keys()
                ->filter(fn ($key) => is_numeric(explode('|', $key, 2)[0]))
                ->map(fn ($key) => $this->attributeIdFromCompositeKey($key))
                ->unique()
                ->values();
            $oldProductValues = $this->productValueSnapshot($product->id, $touchedAttributeIds);

            $user = $request->user();

            // หา group ที่แต่ละ attribute ที่ถูกแก้ไปสังกัดอยู่ ในบริบทของ family
            // ของ product นี้ — ต้องมีตัวนี้เพื่อให้การเช็ค permission ด้านล่างบังคับ
            // กฎเดียวกับที่ edit() ใช้ตอน render อยู่แล้ว คือ "ถ้า group เป็น
            // read-only จะทับกฎที่ attribute เดี่ยวๆ แก้ไขได้" (ดู docblock ของ
            // canUserEditAttributeGroup()) ถ้าไม่มีตัวเช็คนี้ คำขอที่ยิงตรงมาที่
            // endpoint นี้เลย (ข้าม UI ที่บังคับกฎนี้อยู่) จะยังเขียนค่าลง attribute
            // ที่ group แม่เป็น read-only ได้อยู่ดี
            // ใช้ effectiveFamilyIds() ตัวเดียวกับที่ buildProductFormProps() ใช้
            // ตอน render หน้าแก้ไข — ไม่งั้น attribute ที่มาจากตระกูลที่ 2 (ผูก
            // เพิ่มทีหลังที่กลุ่มสินค้า) จะหา group ไม่เจอตรงนี้ แล้วเผลอข้ามการเช็ค
            // สิทธิ์ระดับ group ไปแบบเงียบๆ
            //
            // groupBy() ไม่ใช่ keyBy() — 1 attribute อยู่ได้หลาย group พร้อมกันแล้ว
            // (ทั้งภายใน family เดียวกัน และข้าม family ถ้า effective มากกว่าหนึ่ง
            // family) ต้องเช็คทุก group ที่ attribute นั้นสังกัดอยู่ ไม่ใช่แค่ group
            // เดียวที่เจอล่าสุด — ถ้า group ไหน group หนึ่ง read-only ก็ต้องปฏิเสธ
            // (deny-if-any-restricted เหมือนที่ AttributeAccessPolicy ใช้อยู่แล้ว)
            $attributeGroupsById = FamilyAttribute::with('attributeGroup')
                ->whereIn('family_id', $this->effectiveFamilyIds($product))
                ->whereIn('attribute_id', $touchedAttributeIds)
                ->get()
                ->groupBy('attribute_id')
                ->map(fn ($rows) => $rows->pluck('attributeGroup')->filter());

            $canEditTouchedAttribute = function ($attribute) use ($user, $attributeGroupsById) {
                if (! $user) {
                    return true;
                }
                $groups = $attributeGroupsById->get($attribute->id, collect());
                foreach ($groups as $group) {
                    if (! $this->canUserEditAttributeGroup($user, $group)) {
                        return false;
                    }
                }

                return $this->canUserEditAttribute($user, $attribute);
            };

            // groupKey แบบตัวเลขต้องตรงกับตำแหน่งจริงของ attribute นั้นในบริบทของ
            // product นี้เท่านั้น กันคำขอที่ยิงตรงมาที่ endpoint (ข้าม UI ที่คำนวณ
            // groupKey ให้ถูกต้องอยู่แล้ว) ส่ง group id มั่วๆ/ของ attribute อื่นเข้ามา
            //
            // 'ungrouped' ยอมรับเสมอ ไม่ว่า attribute นั้นจะมี group จริงตอนนี้
            // หรือไม่ก็ตาม (ต่างจากเดิมที่ปฏิเสธถ้ามี group จริงอยู่) — เพราะมีแถว
            // ที่ถูกสร้างเป็น "ungrouped" (attribute_group_id = NULL) ได้จากหลาย
            // ทางที่ไม่ผ่าน UI นี้เลย (เช่น Product::applySmartDefaults() ตอนสร้าง/
            // duplicate สินค้าใหม่, backfill ที่ยังไม่ได้รันย้อนหลัง) ถ้า attribute
            // ตัวนั้นถูกผูกเข้า group จริงทีหลัง ฟิลด์ในหน้าแก้ไขจะโชว์ว่างเปล่า
            // (ค่าเดิมยังอยู่ใต้ 'ungrouped' ไม่ใช่ group จริง) และถ้าผู้ใช้ไม่ได้
            // แตะฟิลด์นั้นเลย ค่าเดิมก็จะถูกส่งกลับมาเป็น 'ungrouped' เหมือนเดิม —
            // การบล็อกไม่ให้ save ทั้งหน้าเพราะเรื่องนี้สร้างความเสียหายมากกว่า
            // ปล่อยให้เขียนทับที่ตำแหน่งเดิมไปก่อน (backfill รอบถัดไปจะซ่อมให้เอง)
            $isValidGroupKey = function (int $attributeId, string $groupKey) use ($attributeGroupsById) {
                if ($groupKey === 'ungrouped') {
                    return true;
                }

                $realGroupIds = $attributeGroupsById->get($attributeId, collect())->pluck('id')->all();

                return is_numeric($groupKey) && in_array((int) $groupKey, $realGroupIds, true);
            };

            // บังคับ flag is_required/is_unique ของแต่ละ attribute ที่ฝั่ง server —
            // เมื่อก่อนมีแค่เครื่องหมาย "*" สวยๆ บน frontend ไม่มีอะไรกันไม่ให้
            // ค่า "required" ว่างเปล่า หรือค่า "unique" ที่ซ้ำกันถูกบันทึกเข้าไปได้เลย
            // จะเช็คเฉพาะ scope ที่มีอยู่จริงในคำขอนี้เท่านั้น (channel/locale ที่ user
            // ยังไม่ได้เปิดดูจะไม่ถูกโหลดเข้าฟอร์ม เลยเช็คตรงนี้ไม่ได้) และข้ามไป
            // สำหรับ attribute ที่ user คนนี้ไม่มีสิทธิ์แก้ไข เหมือนกับที่ loop
            // การบันทึกด้านล่างข้ามไปแบบเงียบๆ เช่นกัน
            if (is_array($values)) {
                foreach ($values as $compositeKey => $channelValues) {
                    $attributeId = $this->attributeIdFromCompositeKey($compositeKey);
                    $groupKey = $this->groupKeyFromCompositeKey($compositeKey);
                    $attribute = Attribute::find($attributeId);
                    if (! $attribute || ! is_array($channelValues)) {
                        continue;
                    }
                    if (! $canEditTouchedAttribute($attribute)) {
                        continue;
                    }
                    if (! $isValidGroupKey($attributeId, $groupKey)) {
                        $valueErrors["values.{$attributeId}"] = "{$attribute->name}: invalid group placement.";

                        continue;
                    }

                    foreach ($channelValues as $channelKey => $localeValues) {
                        $channelId = $channelKey === 'global' ? null : $channelKey;
                        if (! is_array($localeValues)) {
                            continue;
                        }

                        foreach ($localeValues as $localeKey => $val) {
                            $localeId = $localeKey === 'default' || ! $attribute->is_locale_based ? null : $localeKey;
                            $isEmpty = $val === null || $val === '' || (is_array($val) && empty($val));

                            if ($attribute->is_required && $isEmpty) {
                                $valueErrors["values.{$attributeId}"] = "{$attribute->name} is required.";

                                continue;
                            }

                            if ($attribute->is_unique && ! $isEmpty) {
                                $stringVal = is_array($val) ? json_encode($val) : (string) $val;
                                // ไม่กรองด้วย attribute_group_id โดยตั้งใจ — ค่า
                                // "unique" (เช่น barcode) ต้องไม่ซ้ำข้ามสินค้า
                                // ไม่ว่าจะอยู่ placement ไหนก็ตาม ถ้าไปกรองด้วย
                                // group จะกลายเป็นว่าค่าเดียวกันซ้ำได้ตราบใดที่
                                // ไปโผล่คนละ group placement กัน ซึ่งผิดความหมาย
                                // ของ "unique" เดิมที่ต้องการจริงๆ
                                $taken = ProductValue::where('attribute_id', $attributeId)
                                    ->where('channel_id', $channelId)
                                    ->where('locale_id', $localeId)
                                    ->where('value', $stringVal)
                                    ->where('product_id', '!=', $product->id)
                                    ->exists();

                                if ($taken) {
                                    $valueErrors["values.{$attributeId}"] = "{$attribute->name} value \"{$stringVal}\" is already in use.";
                                }
                            }
                        }
                    }
                }
            }

            // เพดานจำนวนไฟล์ของ gallery/video (MAX_GALLERY_IMAGES/MAX_VIDEO_COUNT)
            // เมื่อก่อนถูกบังคับแค่ในลูปอัปโหลดไฟล์ด้านบน ซึ่งวนแค่ entry ของ
            // $request->file('values') ที่มีไฟล์ใหม่จริงๆ ปนมาเท่านั้น — request
            // ที่ส่งมาแค่ path เดิมที่เก็บไว้ล้วนๆ (ไม่มีไฟล์ใหม่เลย เช่น ยิงตรงไป
            // ที่ endpoint ข้าม UI ที่บังคับ limit ไว้แล้ว) จะไม่ผ่านลูปนั้นเลย เลย
            // หลุด limit ไปได้ — เช็คซ้ำอีกชั้นตรงนี้กับค่าสุดท้ายที่จะบันทึกจริงๆ
            // (หลังลูปไฟล์ด้านบน merge เสร็จแล้ว) ให้ authoritative จริง ไม่ใช่แค่ฝั่ง client
            if (is_array($values)) {
                foreach ($values as $compositeKey => $channelValues) {
                    if (! is_array($channelValues)) {
                        continue;
                    }

                    $attributeId = $this->attributeIdFromCompositeKey($compositeKey);
                    $attribute = Attribute::find($attributeId);
                    if (! $attribute || ! in_array($attribute->type, ['gallery', 'video'], true)) {
                        continue;
                    }

                    $maxCount = $attribute->type === 'video' ? self::MAX_VIDEO_COUNT : self::MAX_GALLERY_IMAGES;
                    $noun = $attribute->type === 'video' ? 'videos' : 'images';

                    foreach ($channelValues as $localeValues) {
                        if (! is_array($localeValues)) {
                            continue;
                        }

                        foreach ($localeValues as $val) {
                            if (is_array($val) && count($val) > $maxCount) {
                                $valueErrors["values.{$attributeId}"] = "{$attribute->name}: You can upload up to {$maxCount} {$noun}.";
                            }
                        }
                    }
                }
            }

            if (! empty($valueErrors)) {
                throw ValidationException::withMessages($valueErrors);
            }

            if (is_array($values)) {
                foreach ($values as $compositeKey => $channelValues) {
                    $attributeId = $this->attributeIdFromCompositeKey($compositeKey);
                    $groupKey = $this->groupKeyFromCompositeKey($compositeKey);
                    $attributeGroupId = $groupKey === 'ungrouped' ? null : (int) $groupKey;
                    $attribute = Attribute::find($attributeId);
                    if (! $attribute || ! is_array($channelValues)) {
                        continue;
                    }

                    // เช็คว่า user มีสิทธิ์แก้ไข attribute นี้หรือไม่ (รวมถึงเช็คว่า
                    // attribute group ของมันไม่ได้เป็น read-only ด้วย — ดู $canEditTouchedAttribute ด้านบน)
                    if (! $canEditTouchedAttribute($attribute)) {
                        continue;
                    }
                    if (! $isValidGroupKey($attributeId, $groupKey)) {
                        continue;
                    }

                    foreach ($channelValues as $channelKey => $localeValues) {
                        $channelId = $channelKey === 'global' ? null : $channelKey;

                        if (! is_array($localeValues)) {
                            continue;
                        }

                        foreach ($localeValues as $localeKey => $val) {
                            // attribute ที่ไม่แยกภาษาเก็บแถว NULL แถวเดียวเสมอ — กันแท็บที่เปิดค้างไว้ก่อนปิด
                            // is_locale_based (pim:normalize-locale-values) ส่งค่ามาใต้ key ภาษาแล้วสร้างแถวรายภาษากลับมา
                            $localeId = $localeKey === 'default' || ! $attribute->is_locale_based ? null : $localeKey;

                            // เมื่อก่อนไฟล์อัปโหลดที่ถูกแทนที่จะค้างอยู่บน disk ตลอดไป —
                            // เก็บค่าที่บันทึกไว้ก่อนหน้าการเขียนครั้งนี้ไว้ก่อน เพื่อจะได้
                            // เอามาลบทิ้งด้านล่าง หลังจากบันทึกค่าใหม่ (หรือลบค่า) เรียบร้อยแล้ว
                            $isFileAttribute = in_array($attribute->type, ['image', 'gallery', 'file', 'video'], true);
                            $oldStoredValue = $isFileAttribute
                                ? ProductValue::where('product_id', $product->id)
                                    ->where('attribute_id', $attributeId)
                                    ->where('attribute_group_id', $attributeGroupId)
                                    ->where('channel_id', $channelId)
                                    ->where('locale_id', $localeId)
                                    ->value('value')
                                : null;

                            // ถ้า gallery ถูกล้างจนเหลือรูปเป็นศูนย์ ค่าที่ส่งมาจะเป็น `[]`
                            // (ยังนับว่าถูกแตะต้อง เลยยังต้อง diff/บันทึกอยู่ดี) — ให้ถือว่า
                            // เหมือนกับ null/'' แทนที่จะเก็บเป็น string "[]" ตรงๆ เพื่อให้
                            // สอดคล้องกับการเช็ค is_required ด้านบน
                            $isEmptyVal = $val === null || $val === '' || (is_array($val) && empty($val));

                            if (! $isEmptyVal) {
                                $newStoredValue = is_array($val) ? json_encode($val) : (string) $val;

                                ProductValue::updateOrCreate(
                                    [
                                        'product_id' => $product->id,
                                        'attribute_id' => $attributeId,
                                        'attribute_group_id' => $attributeGroupId,
                                        'channel_id' => $channelId,
                                        'locale_id' => $localeId,
                                    ],
                                    [
                                        'value' => $newStoredValue,
                                    ]
                                );
                            } else {
                                $newStoredValue = null;

                                ProductValue::where('product_id', $product->id)
                                    ->where('attribute_id', $attributeId)
                                    ->where('attribute_group_id', $attributeGroupId)
                                    ->where('channel_id', $channelId)
                                    ->where('locale_id', $localeId)
                                    ->delete();
                            }

                            if ($isFileAttribute && $oldStoredValue && $oldStoredValue !== $newStoredValue) {
                                $this->deleteRemovedAttributeFiles($attribute, $oldStoredValue, $newStoredValue);
                            }
                        }
                    }
                }
            }

            $newProductValues = $this->productValueSnapshot($product->id, $touchedAttributeIds);
            $valuesChanged = $this->recordProductValueChanges($product, $oldProductValues, $newProductValues);

            if ($valuesChanged || $categoryChanged || $product->wasChanged(['sku', 'family_id', 'type', 'enabled'])) {
                event(new ProductDataChanged($product->id, $product->enabled));
                Product::bumpStorefrontVersion();
            } elseif ($product->wasChanged(['status', 'show_on_home'])) {
                // status (chip บนหน้า storefront) และ show_on_home (แสดงที่หน้า Home
                // หรือไม่) ไม่เกี่ยวกับ Marketplace — ล้างแค่ cache หน้าร้าน ไม่ยิง
                // ProductDataChanged (ซึ่งจะไป trigger auto push/deactivate)
                Product::bumpStorefrontVersion();
            }

            // ซิงค์ Variants (ลูกๆ ที่เป็น Cartesian Product)
            $oldVariantValues = $this->variantValueSnapshot($product);

            // ใช้ $request->has (ไม่ใช่ !empty) เพื่อให้กรณีล้าง variant ทั้งหมด
            // ในหน้า Edit UI — คือส่ง `variants: []` มาหลังจาก regenerate โดยไม่ได้
            // เลือก attribute เลย — ยังคงลบลูกที่กลายเป็นกำพร้าด้านล่างได้อยู่ แทนที่
            // จะเข้าใจผิดว่า array ว่างๆ นี้แปลว่า "ไม่ได้ส่ง field มา ปล่อย variants
            // ไว้เหมือนเดิม"
            if (strtolower($validated['type']) === 'configurable' && $request->has('variants')) {
                $priceAttr = Attribute::where('code', 'price')->first();
                $qtyAttr = Attribute::where('code', 'qty')->first();
                $existingVariantIds = [];

                foreach ($validated['variants'] ?? [] as $variantData) {
                    $childProduct = null;
                    if (! empty($variantData['id'])) {
                        $childProduct = Product::find($variantData['id']);
                    }

                    if ($childProduct) {
                        // เมื่อก่อนการเปลี่ยนชื่อ (rename) variant ที่มีอยู่แล้วไม่มีการเช็ค
                        // ความซ้ำเลย — ถ้า SKU ไปชนกับ product/variant อื่น จะโดน
                        // unique constraint ของ DB ตรงๆ ทำให้เกิด QueryException
                        // ดิบๆ (500) แทนที่จะเป็น validation error ที่สวยงาม
                        $skuTaken = Product::where('sku', $variantData['sku'])
                            ->where('id', '!=', $childProduct->id)
                            ->exists();

                        if ($skuTaken) {
                            throw ValidationException::withMessages([
                                'variants' => "SKU \"{$variantData['sku']}\" is already in use.",
                            ]);
                        }

                        $childProduct->update([
                            'sku' => $variantData['sku'],
                            'enabled' => $product->enabled,
                            'status' => $product->status,
                            'show_on_home' => (bool) $product->show_on_home,
                            'updated_by' => $request->user()?->id,
                        ]);
                    } else {
                        // เช็ค SKU ไม่ให้ซ้ำ สำหรับ variant ใหม่
                        $request->validate([
                            'variants.*.sku' => ['unique:products,sku'],
                        ]);

                        $childProduct = Product::create([
                            'sku' => $variantData['sku'],
                            'parent_id' => $product->id,
                            'family_id' => $product->family_id,
                            'type' => 'simple',
                            'enabled' => $product->enabled,
                            'status' => $product->status,
                            'show_on_home' => (bool) $product->show_on_home,
                            'created_by' => $request->user()?->id,
                            'updated_by' => $request->user()?->id,
                        ]);

                        $childProduct->applySmartDefaults();
                    }

                    $existingVariantIds[] = $childProduct->id;

                    // อัปเดตราคา
                    if ($priceAttr) {
                        if (isset($variantData['price']) && $variantData['price'] !== '') {
                            ProductValue::updateOrCreate(
                                [
                                    'product_id' => $childProduct->id,
                                    'attribute_id' => $priceAttr->id,
                                ],
                                ['value' => (string) $variantData['price']]
                            );
                        } else {
                            ProductValue::where('product_id', $childProduct->id)->where('attribute_id', $priceAttr->id)->delete();
                        }
                    }

                    // อัปเดตจำนวนคงเหลือ (qty)
                    if ($qtyAttr) {
                        if (isset($variantData['qty']) && $variantData['qty'] !== '') {
                            ProductValue::updateOrCreate(
                                [
                                    'product_id' => $childProduct->id,
                                    'attribute_id' => $qtyAttr->id,
                                ],
                                ['value' => (string) $variantData['qty']]
                            );
                        } else {
                            ProductValue::where('product_id', $childProduct->id)->where('attribute_id', $qtyAttr->id)->delete();
                        }
                    }

                    // บันทึกชุดค่า attribute ที่ผสมกัน (variant ใหม่)
                    if (! empty($variantData['attributes'])) {
                        foreach ($variantData['attributes'] as $attrId => $attrVal) {
                            if ($attrVal !== null && $attrVal !== '') {
                                ProductValue::updateOrCreate(
                                    [
                                        'product_id' => $childProduct->id,
                                        'attribute_id' => $attrId,
                                    ],
                                    ['value' => (string) $attrVal]
                                );
                            }
                        }
                    }
                }

                // ลบ variant ที่ถูกเอาออกจาก frontend ลบทีละตัว (ไม่ใช้ query delete
                // แบบ bulk) เพื่อให้ Eloquent ยิง event `deleted` และ Auditable
                // บันทึกการลบไว้จริงๆ
                Product::where('parent_id', $product->id)->whereNotIn('id', $existingVariantIds)->get()->each->delete();
            } elseif (strtolower($validated['type']) !== 'configurable') {
                // Product Type ถูกเปลี่ยนจาก Configurable ออกไป (หรือเป็น Simple
                // อยู่แล้ว) — product แบบ Simple มี variant ลูกไม่ได้ เลยต้องลบ
                // ตัวที่ยังเหลืออยู่ทิ้งไป แทนที่จะปล่อยให้เป็นลูกกำพร้าอยู่ใต้
                // parent ที่ไม่ได้แสดงตัวว่าเป็น configurable แล้ว
                Product::where('parent_id', $product->id)->get()->each->delete();
            }

            $product->applySmartDefaults();
            foreach ($product->variants as $variant) {
                $variant->applySmartDefaults();
            }

            $newVariantValues = $this->variantValueSnapshot($product);
            $this->recordProductValueChanges($product, $oldVariantValues, $newVariantValues, 'variant_values_updated');
        });

        // กลับไปหน้า Edit เดิม (ไม่ใช่หน้า Read แบบก่อนหน้านี้) — ผู้ใช้ขอให้บันทึก
        // แบบปกติแล้วอยู่หน้าแก้ไขต่อเลย ไม่ต้องเด้งไปหาหน้า view เพื่อกลับมาแก้ต่อ
        // เอง สินค้าที่บันทึกไปแล้วยังดูได้ตามปกติจากปุ่ม "View Product" ในเมนู More
        //
        // ต้องส่ง ?platform= (ถ้ามี) กลับไปด้วย ไม่งั้น edit()'s platformContext/
        // attr.platform_field_mapping (chip "Mapped to {platform} payload" —
        // ดู platformFieldMappingsFor()) จะหายไปเงียบๆ ทุกครั้งที่กด Save เพราะ
        // ค่านี้มาจาก query string ของ request ตอนเปิดหน้าเท่านั้น ไม่ได้เก็บไว้
        // ที่ไหนถาวรเลย — บั๊กจริงที่เจอจาก code review: redirect เดิมทิ้ง query
        // string ไปหมด ทำให้ chip นี้ใช้ได้แค่ตอนเพิ่งกดแก้ไขมาจากหน้า Products
        // Mapping เท่านั้น พอกด Save ครั้งแรกก็หายไปเลย ทั้งที่ยังแก้ไขต่ออยู่ที่
        // สินค้าตัวเดิม แพลตฟอร์มเดิม
        $redirect = to_route('catalog.products.edit', array_filter([
            'product' => $product,
            'platform' => in_array($request->query('platform'), self::VALID_PLATFORM_CONTEXTS, true)
                ? $request->query('platform')
                : null,
            // opened from the E-Commerce work grid: its listing beside the fields (listingContext())
            'listing' => $request->integer('listing') ?: null,
        ]));

        // "Save and translate other languages" (เมนูปุ่ม Save ของ edit.tsx) — หลัง
        // บันทึกสำเร็จแล้วเท่านั้น สั่งคิวแปลแบบเดียวกับ queueMissingTranslations()
        // แต่ใช้ภาษาที่ผู้ใช้กำลังแก้อยู่เป็นต้นทาง และเติมเฉพาะภาษาที่ยังว่าง
        // (หรือเป็นสำเนาต้นฉบับ) ไม่เขียนทับคำแปลที่มีอยู่แล้ว
        $translationNote = '';
        if ($request->boolean('translate_other_locales') && $request->user()?->hasPermission('product_translations', 'edit_product_translations')) {
            $sourceLocaleId = Locale::active()->firstWhere('id', $request->integer('translation_source_locale_id'))?->id;
            $result = $this->queueProductTranslationJobs(collect([$product->fresh()]), $sourceLocaleId);
            $translationNote = $result['queued'] > 0
                ? " Queued {$result['queued']} field(s) for translation."
                : ' Nothing to translate — every other language already has a value.';
        }

        // $lostPlatformMappings (from reconcilePlatformCategoryOverrides(),
        // via the transaction closure above) — surfaced here as a 'warning'
        // flash instead of the usual plain 'success' so it can't be missed
        // right now, AND as a bell notification (AppNotifier) so it isn't
        // lost the moment that one-shot toast disappears — the save itself
        // succeeded, but a platform this product used to have a category
        // mapped for now has none at all, and nothing else in the app would
        // tell the admin that until the next push simply fails on it.
        if (! empty($lostPlatformMappings)) {
            $platforms = implode(', ', $lostPlatformMappings);
            $message = "Product updated, but the category change left {$platforms} with no category mapped anymore — remap it under that platform's tab before pushing this product.";

            AppNotifier::notify(
                $request->user()?->id,
                "Category mapping needs attention — {$product->sku}",
                $message,
                'warning',
                route('catalog.products.edit', $product)
            );

            return $redirect->with('warning', $message.$translationNote);
        }

        return $redirect->with('success', 'Product updated successfully.'.$translationNote);
    }

    /**
     * Per-panel save: which shops the product is marked "published" to.
     * Same sync + audit as update()'s Sales Channels slice.
     */
    public function updateChannels(Request $request, Product $product): RedirectResponse
    {
        $validated = $request->validate([
            'published_shop_ids' => ['nullable', 'array'],
            'published_shop_ids.*' => ['exists:sales_platform_shops,id'],
        ]);

        DB::transaction(function () use ($validated, $request, $product) {
            $this->assertNotStale($request, Product::where('id', $product->id)->lockForUpdate()->firstOrFail());

            $oldShopIds = $product->platformShops()->pluck('sales_platform_shops.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $newShopIds = collect($validated['published_shop_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();
            $product->platformShops()->sync($newShopIds);

            if ($oldShopIds !== $newShopIds) {
                AuditLog::record('published_shops_updated', $product, ['shop_ids' => $oldShopIds], ['shop_ids' => $newShopIds]);
                // sync() ด้านบนแตะแค่ pivot table เฉยๆ ไม่ทำให้ products.updated_at
                // ขยับเองตามธรรมชาติ — ต้อง touch() มือ ไม่งั้นทั้ง OCC check ของแผงนี้
                // เองตอน save ซ้ำ และของฟอร์มใหญ่ (update() เทียบ updated_at ตัวเดียวกัน)
                // จะไม่รู้เลยว่ามีการเปลี่ยนแปลงเกิดขึ้นไปแล้วจากแผงนี้
                $product->touch();
            }
        });

        return back()->with('success', 'Sales channels saved.');
    }

    /**
     * Toggle-publish สำหรับ "ร้านเดียว" — ต่างจาก updateChannels()/publish()
     * ด้านบนตรงที่ทั้งคู่ sync() ทั้งชุด (แทนที่รายชื่อร้านที่ publish ไว้ทั้งหมด
     * ในคำขอเดียว) ซึ่งปลอดภัยก็ต่อเมื่อผู้เรียกรู้จัก published_shop_ids ของทุก
     * platform พร้อมกัน (แบบที่ edit.tsx's Sales Channels panel ทำ) — endpoint
     * นี้มีไว้ให้หน้า marketplace hub ของแต่ละ platform (lazada-products.tsx/
     * shopee-products.tsx/tiktok-products.tsx's quick-view sidebar) ที่รู้จัก
     * แค่ร้านของ platform เดียวเรียกได้อย่างปลอดภัย — ถ้าเรียก sync() จากตรงนั้น
     * จะไป detach ร้านของ platform อื่นที่ไม่ได้ส่งมาด้วยโดยไม่ตั้งใจ (เช่น เปิด
     * หน้า Lazada hub แล้วติ๊ก publish ร้าน Lazada จะเผลอไป unpublish ร้าน Shopee/
     * TikTok ของสินค้าเดียวกันไปด้วย) ตัวนี้แก้แค่ร้านเดียวที่ระบุ (attach/detach)
     * ไม่แตะ pivot row ของร้านอื่นเลย
     */
    public function toggleShopPublished(Request $request, Product $product, SalesPlatformShop $shop): JsonResponse
    {
        if (! $request->user()?->canAccessShop($shop)) {
            return response()->json([
                'message' => "You don't have access to '{$shop->name}'.",
            ], 403);
        }

        $validated = $request->validate([
            'published' => ['required', 'boolean'],
        ]);

        $wasPublished = $product->platformShops()->where('sales_platform_shops.id', $shop->id)->exists();

        if ($validated['published'] && ! $wasPublished) {
            $product->platformShops()->attach($shop->id);
        } elseif (! $validated['published'] && $wasPublished) {
            $product->platformShops()->detach($shop->id);
        }

        if ($validated['published'] !== $wasPublished) {
            AuditLog::record('published_shops_updated', $product, ['shop_id' => $shop->id, 'published' => $wasPublished], ['shop_id' => $shop->id, 'published' => $validated['published']]);
            // sync()/attach()/detach() แตะแค่ pivot table เฉยๆ ไม่ทำให้
            // products.updated_at ขยับเอง — ดูเหตุผลเดียวกับ updateChannels()
            // ด้านบน (OCC check ของฟอร์มใหญ่ต้องรู้ว่ามีการเปลี่ยนแปลงเกิดขึ้น)
            $product->touch();
        }

        return response()->json(['published' => $validated['published']]);
    }

    /**
     * ปุ่ม "Publish" ใน toolbar ของหน้า Edit — ยุบขั้นตอนที่ปกติต้องทำแยกกัน
     * หลายคลิก (ติ๊ก Sales Channel → กด Save แผงนั้น (updateChannels() ด้านบน)
     * → ไล่กด Push ทีละร้าน) ให้เหลือคลิกเดียว: ตั้ง enabled=true, sync
     * published_shop_ids เต็มรูปแบบตามที่ติ๊กไว้ตอนนี้ในหน้า (เหมือน
     * updateChannels() ทุกอย่าง รวมถึง detach ร้านที่ไม่ได้ติ๊กด้วย — ต่างจาก
     * pushBulk() ของหน้า list ที่ syncWithoutDetaching เพราะที่นั่นไม่มี
     * checkbox ให้ untick ต่อสินค้าอยู่แล้ว) แล้ว queue push job ให้ทุกร้าน
     * ที่ติ๊กไว้ในคราวเดียว (เหมือน pushBulk() แต่ขอบเขตแค่สินค้าตัวเดียว)
     */
    public function publish(Request $request, Product $product): RedirectResponse
    {
        $validated = $request->validate([
            'published_shop_ids' => ['nullable', 'array'],
            'published_shop_ids.*' => ['integer', 'exists:sales_platform_shops,id'],
        ]);

        $shopIds = collect($validated['published_shop_ids'] ?? [])->map(fn ($id) => (int) $id)->sort()->values()->all();

        // เผยแพร่ได้เฉพาะสถานะ Active (อ่านจาก DB — "บันทึกและเผยแพร่" บันทึกฟอร์มก่อนเรียกตัวนี้)
        if (! Product::canPublishWithStatus($product->fresh()->status)) {
            return back()->with('error', __('Only products with status Active can be published.'));
        }

        DB::transaction(function () use ($request, $product, $shopIds) {
            $this->assertNotStale($request, Product::where('id', $product->id)->lockForUpdate()->firstOrFail());

            if (! $product->enabled) {
                $product->update(['enabled' => true, 'updated_by' => $request->user()?->id]);
            }

            $oldShopIds = $product->platformShops()->pluck('sales_platform_shops.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $product->platformShops()->sync($shopIds);

            if ($oldShopIds !== $shopIds) {
                AuditLog::record('published_shops_updated', $product, ['shop_ids' => $oldShopIds], ['shop_ids' => $shopIds]);
                $product->touch();
            }
        });

        if (empty($shopIds)) {
            return back()->with('success', 'เปิดการเผยแพร่แล้ว — ติ๊กช่องทางขายอย่างน้อย 1 ร้าน แล้ว Push ที่หน้า Map สินค้า');
        }

        // ไม่ push แล้ว — Push ทำได้จาก step "Push" ของหน้า Map สินค้าเท่านั้น (PlatformPushController)
        return back()->with('success', 'เปิดการเผยแพร่และบันทึกช่องทางขายแล้ว ('.count($shopIds).' ร้าน) — กด Push ได้ที่ step "Push" ในหน้า Map สินค้า');
    }

    /**
     * Per-panel save: หมวดหมู่/หมวดหมู่ย่อย/กลุ่มสินค้า (pcatname/psubcatname/
     * productgroupname — self::MASTER_CATEGORY_ATTRIBUTE_CODES) มีปุ่ม Save
     * แยกของตัวเอง (ตามที่ user ขอ) เหมือน updateChannels() ด้านบน — ตั้งหมวดใน
     * product_category ผ่าน ProductCategoryLinker::assignCategory() (code ทั้ง 4 ตัวคำนวณตาม)
     * แค่ scope เฉพาะ 3 ฟิลด์นี้เท่านั้น ไม่แตะ attribute อื่น
     */
    public function updateMasterCategories(Request $request, Product $product): RedirectResponse
    {
        $attributeIdsByCode = Attribute::whereIn('code', self::MASTER_CATEGORY_ATTRIBUTE_CODES)->pluck('id', 'code');

        $rules = [];
        foreach (self::MASTER_CATEGORY_ATTRIBUTE_CODES as $code) {
            $attributeId = $attributeIdsByCode->get($code);
            $rules[$code] = [
                'nullable', 'string', 'max:255',
                $attributeId ? Rule::exists('attribute_options', 'code')->where('attribute_id', $attributeId) : 'string',
            ];
        }
        $validated = $request->validate($rules);

        // product_category คือที่เก็บหมวดที่เดียว (DB cleanup Phase 3b) — หมวดลึกสุดที่เลือกชนะ ผูกทั้งสาย
        // แล้วคำนวณ pcatid/pcatname/psubcatname/productgroupname ตาม (ProductCategoryLinker::assignCategory)
        try {
            $categoryId = ProductCategoryLinker::categoryIdFromCodes($validated);
        } catch (\DomainException $e) {
            throw ValidationException::withMessages(['productgroupname' => $e->getMessage()]);
        }

        $lostPlatformMappings = [];

        DB::transaction(function () use ($categoryId, $request, $product, &$lostPlatformMappings) {
            $this->assertNotStale($request, Product::where('id', $product->id)->lockForUpdate()->firstOrFail());

            $oldCategoryIds = $product->categories()->pluck('categories.id')->map(fn ($id) => (int) $id)->sort()->values()->all();

            // ต้องอ่านค่า override เดิมไว้ก่อนเปลี่ยนหมวด — ฟอร์มนี้ไม่มีฟิลด์ override พวกนี้ให้กรอกเลย ค่า
            // "old" กับ "new" จึงเหมือนกันเสมอ ทำให้ reconcilePlatformCategoryOverrides() เคลียร์ override เก่าทิ้ง
            // แบบไม่มีเงื่อนไข ถูกต้องแล้วสำหรับ endpoint นี้โดยเฉพาะ
            $oldPlatformCategoryOverrides = $product->only([
                'shopee_category_id', 'lazada_category_id', 'tiktok_category_id', 'woocommerce_category_id',
            ]);

            $newCategoryIds = collect(ProductCategoryLinker::assignCategory($product, $categoryId))->sort()->values()->all();

            if ($newCategoryIds !== $oldCategoryIds) {
                $lostPlatformMappings = $this->reconcilePlatformCategoryOverrides($product, $oldCategoryIds, $newCategoryIds, $oldPlatformCategoryOverrides);
                ProductCategoryLinker::recordChange($product, $oldCategoryIds, $newCategoryIds, ProductCategoryLinker::SOURCE_MASTER_PANEL);
                // pivot ไม่ทำให้ products.updated_at ขยับเอง — touch() ให้ OCC check เห็นว่าแผงนี้เพิ่งเปลี่ยน
                $product->touch();
            }
        });

        if (! empty($lostPlatformMappings)) {
            $platforms = implode(', ', $lostPlatformMappings);
            $message = "Categories saved, but the category change left {$platforms} with no category mapped anymore — remap it under that platform's tab before pushing this product.";

            AppNotifier::notify(
                $request->user()?->id,
                "Category mapping needs attention — {$product->sku}",
                $message,
                'warning',
                route('catalog.products.edit', $product)
            );

            return back()->with('warning', $message);
        }

        return back()->with('success', 'Categories saved.');
    }

    /**
     * Lightweight first-time PIM-category assignment — lets each
     * {Platform}AttributeMappingController's product Object Page (Section 1,
     * "Category Mapping") unblock itself right there when the product has no
     * PIM category yet, instead of silently doing nothing (the "บันทึก
     * Category Mapping" button there needs `master_category` to already be
     * non-null — see resolveMasterCategory()/saveCategoryMapping() on each
     * of those pages) and forcing a trip to the full Edit Product form just
     * to pick one.
     *
     * Deliberately narrow, unlike update()'s category_ids handling above or
     * updateMasterCategories()'s legacy-code panel: only ever attaches (via
     * sync(), harmless here since there's nothing to lose), and only when
     * the product has zero categories already. A product that already has
     * one goes through those two instead, which know how to handle a
     * *change* (audit diff against a real old value, re-deriving legacy
     * codes, etc.) — this endpoint only ever handles the empty case.
     *
     * Called via plain fetch() (AssignPimCategoryPanel), not Inertia's
     * router.post — same convention as this page's other inline actions
     * (e.g. ShopeeAttributeMappingController-backed syncAttributes()) —
     * so it replies with real JSON on both paths instead of an Inertia
     * redirect+flash, which the caller has no direct way to inspect.
     */
    public function assignCategory(Request $request, Product $product): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')],
        ]);

        if ($product->categories()->exists()) {
            abort(422, "Product '{$product->sku}' already has a PIM category — change it from the Edit Product page instead.");
        }

        DB::transaction(function () use ($validated, $product) {
            $chain = ProductCategoryLinker::assignCategory($product, (int) $validated['category_id']);
            ProductCategoryLinker::recordChange($product, [], $chain, ProductCategoryLinker::SOURCE_ASSIGN);
        });

        return response()->json(['success' => true]);
    }

    public function destroy(Product $product): RedirectResponse
    {
        $productId = $product->id;

        // ลบ variant ลูกๆ ทีละตัว (ไม่พึ่ง parent_id cascadeOnDelete ของ FK)
        // เพื่อให้ Eloquent ยิง event `deleted` และ Auditable
        // บันทึกการลบไว้จริงๆ
        Product::where('parent_id', $product->id)->get()->each->delete();

        ProductValue::where('product_id', $product->id)->delete();
        $product->delete();

        event(new ProductDataChanged($productId, false));
        Product::bumpStorefrontVersion();

        return to_route('catalog.products.index')->with('success', 'Product deleted successfully.');
    }

    /**
     * ดึงค่าปัจจุบันของทุก attribute ที่ผูกกับ channel/locale
     * ตามคู่ channel/locale ที่ระบุ ใช้โดยหน้าแก้ไขสินค้าเพื่อดึงเฉพาะ
     * ฟิลด์ที่ผูกกับ scope นี้ใหม่ เวลาผู้ใช้เปลี่ยน channel หรือ locale
     */
    public function attributeValues(Request $request, Product $product): JsonResponse
    {
        $channelId = $request->query('channel_id');
        $localeId = $request->query('locale_id');

        $placements = $this->scopableAttributesFor($product, $request->user());

        // attributeId -> groupKey -> value — groupKey เดียวกับที่
        // buildProductFormProps() ใช้ (attribute_group_id เป็น string หรือ
        // 'ungrouped') ต้อง sync กันเป๊ะๆ ไม่งั้น edit.tsx จะ merge ค่าที่สลับ
        // channel/locale มาได้ผิด group panel
        $values = [];
        foreach ($placements as $placement) {
            $groupKey = $placement['group_id'] ? (string) $placement['group_id'] : 'ungrouped';
            $values[$placement['attribute']->id][$groupKey] = null;
        }

        // จัดกลุ่มตามรูปแบบ scope (channel/locale-based หรือไม่) เพื่อให้แต่ละกลุ่ม
        // ดึงข้อมูลได้ด้วย query เดียวรวดเดียว แทนที่จะยิง query แยกทีละ attribute
        // (ปัญหา N+1) — groupBy() ตรงนี้คือ "จัดกลุ่มตาม scope" ไม่เกี่ยวกับ
        // attribute_group_id เลย (ตั้งใจใช้ชื่อ $scopeGroup ให้ต่างจาก group ของ
        // attribute เพื่อไม่ให้สับสน)
        $placements->groupBy(fn ($p) => ($p['attribute']->is_channel_based ? '1' : '0').($p['attribute']->is_locale_based ? '1' : '0'))
            ->each(function ($scopeGroup) use (&$values, $product, $channelId, $localeId) {
                $first = $scopeGroup->first()['attribute'];
                $attributeIds = $scopeGroup->pluck('attribute.id')->unique();

                $query = ProductValue::where('product_id', $product->id)
                    ->whereIn('attribute_id', $attributeIds)
                    ->where('channel_id', $first->is_channel_based ? $channelId : null);

                if ($first->is_locale_based) {
                    // ถ้า locale นี้ยังไม่มีค่าของตัวเอง ให้ fallback ไปใช้ค่า global
                    // (locale_id เป็น NULL) แทน — ค่าที่ import เข้ามาจะตกอยู่ใน
                    // global scope เสมอ (ดูที่ ProductRowImporter) จนกว่าจะมีใครมา
                    // แปลแยกตาม locale ทีหลัง ถ้าไม่มี fallback นี้ ฟิลด์ที่ผูกกับ
                    // locale ซึ่งเพิ่ง import มาใหม่ๆ จะดูเหมือนว่างเปล่า
                    // ทั้งที่จริงๆ มันมีค่าอยู่
                    // ภาษาที่เลือก → th → แถว NULL (LocaleFallback)
                    $query->inLocale($localeId);
                } else {
                    $query->whereNull('locale_id');
                }

                $query->get(['attribute_id', 'attribute_group_id', 'value'])
                    ->each(function ($value) use (&$values) {
                        $attributeId = $value->attribute_id;
                        $groupKey = $value->attribute_group_id ? (string) $value->attribute_group_id : 'ungrouped';
                        // สำหรับ attribute ที่ผูกกับ locale แถวจะเรียงเอา locale ที่ใช้งานอยู่
                        // ขึ้นก่อนเสมอ ดังนั้นให้เอาแค่แถวแรกที่เจอของแต่ละ (attribute, group)
                        // เท่านั้น
                        if (($values[$attributeId][$groupKey] ?? null) === null) {
                            $values[$attributeId][$groupKey] = $value->value;
                        }
                    });
            });

        return response()->json(['values' => $values]);
    }

    /**
     * สินค้าที่เกี่ยวข้อง/Up-sell/Cross-sell สำหรับพาเนล Associations
     * ในหน้าแก้ไขสินค้า โดย key เป็น association type code แต่ละรายการเป็น {id, sku, name}
     */
    private function associationsFor(Product $product): array
    {
        $records = $product->associations()->with(['associatedProduct', 'associationType'])->get();

        $names = $this->resolveProductNamesInCurrentLocale($records->pluck('associated_product_id'));

        $grouped = ['related' => [], 'up_sell' => [], 'cross_sell' => []];

        foreach ($records as $record) {
            $code = $record->associationType?->code;
            if (! isset($grouped[$code]) || ! $record->associatedProduct) {
                continue;
            }

            $grouped[$code][] = [
                'id' => $record->associatedProduct->id,
                'sku' => $record->associatedProduct->sku,
                'name' => ($names[$record->associatedProduct->id] ?? null) ?: $record->associatedProduct->sku,
            ];
        }

        return $grouped;
    }

    /**
     * ซิงค์แบบ replace-all-on-save สำหรับ association ทั้ง 3 ประเภท
     * ใช้แพทเทิร์นลบแล้วสร้างใหม่ เหมือนกับที่ใช้กับ variant ด้านบน
     *
     * delete()+create() ตรงนี้ไม่ทำให้ event ของ Product เองทำงาน (แถวที่
     * เปลี่ยนคือ ProductAssociation ไม่ใช่ $product->save()) เลย diff เก็บ
     * ก่อน/หลังต่อประเภท แล้ว log เป็น 'associations_updated' เอง — เหตุผล
     * เดียวกับ categories_updated/published_shops_updated ใน update()
     */
    private function syncAssociations(Product $product, array $associations): void
    {
        $oldByType = [];
        $newByType = [];

        foreach (['related', 'up_sell', 'cross_sell'] as $code) {
            $typeId = AssociationType::where('code', $code)->value('id');
            if (! $typeId) {
                continue;
            }

            $oldByType[$code] = ProductAssociation::where('owner_product_id', $product->id)
                ->where('association_type_id', $typeId)
                ->orderBy('associated_product_id')
                ->pluck('associated_product_id')
                ->all();

            ProductAssociation::where('owner_product_id', $product->id)
                ->where('association_type_id', $typeId)
                ->delete();

            $ids = collect($associations[$code] ?? [])->map(fn ($id) => (int) $id)->unique()->sort()->values();
            $newByType[$code] = $ids->all();

            foreach ($ids as $associatedProductId) {
                ProductAssociation::create([
                    'owner_product_id' => $product->id,
                    'associated_product_id' => $associatedProductId,
                    'association_type_id' => $typeId,
                ]);
            }
        }

        if ($oldByType !== $newByType) {
            AuditLog::record('associations_updated', $product, $oldByType, $newByType);
        }
    }

    /**
     * ค่าปัจจุบันของ attribute ทั้งหมดของสินค้า จำกัดแค่ attribute id
     * ที่ระบุมา โดย key เป็น label ที่อ่านง่ายแบบ "code[group:g,channel:x,locale:y]"
     * เพื่อให้อ่านรู้เรื่องเวลาไปโชว์ในตาราง diff ของ audit log
     *
     * ต้องใส่ group ไว้ใน key ด้วย (ไม่ใช่แค่ channel/locale เหมือนเดิม) ตั้งแต่
     * attribute เดียวกันมีได้หลายแถวพร้อมกันแล้ว (คนละ attribute_group_id —
     * ดู migration 2026_09_23_000001_add_attribute_group_id_to_product_values_table)
     * ไม่งั้น mapWithKeys() ด้านล่างจะชนกันเอง ทำให้ 2 ตำแหน่งของ attribute
     * เดียวกันเหลือแค่แถวเดียวใน snapshot และการเปลี่ยนแปลงจริงของอีกตำแหน่ง
     * จะหายไปจาก audit diff แบบเงียบๆ
     */
    private function productValueSnapshot(int $productId, Collection $attributeIds): array
    {
        if ($attributeIds->isEmpty()) {
            return [];
        }

        $codes = Attribute::whereIn('id', $attributeIds)->pluck('code', 'id');

        return ProductValue::where('product_id', $productId)
            ->whereIn('attribute_id', $attributeIds)
            ->get()
            ->mapWithKeys(function (ProductValue $value) use ($codes) {
                $label = $codes->get($value->attribute_id, "attribute_{$value->attribute_id}");
                $suffix = array_filter([
                    $value->attribute_group_id ? "group:{$value->attribute_group_id}" : null,
                    $value->channel_id ? "channel:{$value->channel_id}" : null,
                    $value->locale_id ? "locale:{$value->locale_id}" : null,
                ]);
                $key = $suffix ? "{$label}[".implode(',', $suffix).']' : $label;

                return [$key => $value->value];
            })
            ->all();
    }

    /**
     * เทียบผลลัพธ์ของ productValueSnapshot() สองชุด ถ้ามีอะไรเปลี่ยนแปลง
     * ก็บันทึกลง audit trail ของสินค้า คืนค่ากลับว่ามีการเปลี่ยนแปลงจริงหรือไม่
     * เพื่อให้ผู้เรียกใช้ตัดสินใจได้ว่าต้องแจ้งเตือน storefront หรือเปล่า
     */
    private function recordProductValueChanges(Product $product, array $oldValues, array $newValues, string $event = 'attribute_values_updated'): bool
    {
        $changedOld = [];
        $changedNew = [];

        foreach (array_unique(array_merge(array_keys($oldValues), array_keys($newValues))) as $key) {
            $old = $oldValues[$key] ?? null;
            $new = $newValues[$key] ?? null;

            if ($old !== $new) {
                $changedOld[$key] = $old;
                $changedNew[$key] = $new;
            }
        }

        if (empty($changedOld) && empty($changedNew)) {
            return false;
        }

        AuditLog::record($event, $product, $changedOld, $changedNew);

        return true;
    }

    /**
     * สแนปช็อตของทุกแถว ProductValue (ราคา, จำนวน, attribute ของ combination)
     * ที่เป็นของ variant ลูกทั้งหมดของสินค้าหลักตอนนี้ โดย key เป็น
     * "{variant sku}.{attribute code}" เพื่อให้ diff อ่านเข้าใจง่ายเมื่อไปโชว์ใน
     * audit trail ของสินค้าหลัก — เพราะ variant ไม่มีหน้าแก้ไขของตัวเอง
     * นี่จึงเป็นที่เดียวที่จะเห็นการเปลี่ยนแปลงของมันได้
     */
    private function variantValueSnapshot(Product $product): array
    {
        $variants = Product::where('parent_id', $product->id)->get(['id', 'sku']);

        if ($variants->isEmpty()) {
            return [];
        }

        $codes = Attribute::pluck('code', 'id');

        return ProductValue::whereIn('product_id', $variants->pluck('id'))
            ->get()
            ->mapWithKeys(function (ProductValue $value) use ($variants, $codes) {
                $sku = $variants->firstWhere('id', $value->product_id)?->sku ?? "product#{$value->product_id}";
                $label = $codes->get($value->attribute_id, "attribute_{$value->attribute_id}");

                return ["{$sku}.{$label}" => $value->value];
            })
            ->all();
    }

    /**
     * Attribute ที่ผูกกับ family ของสินค้า (หรือถ้า family ยังไม่ได้ผูก
     * attribute ไว้เลยก็เอาทั้งหมด) ที่แปรผันตาม channel และ/หรือ locale
     */
    /**
     * Attribute ที่มีสิทธิ์ให้ดึงค่าใหม่ตอนเปลี่ยน channel/locale โดย scope
     * ตาม family ของสินค้าและ — ให้ตรงกับการกรอง group/attribute ของ edit() —
     * ตามสิทธิ์ที่ $user มองเห็นได้ เพื่อไม่ให้การสลับ channel/locale
     * รั่วไหลค่าของ attribute ที่หน้าเว็บเองก็ซ่อนไว้อยู่แล้ว
     */
    /**
     * @return Collection<int, array{attribute: Attribute, group_id: ?int}>
     */
    private function scopableAttributesFor(Product $product, $user = null)
    {
        // effectiveFamilyIds() ตัวเดียวกับ buildProductFormProps() — ต้อง sync
        // กันเสมอ ไม่งั้นการสลับ channel/locale จะดึงค่าของ attribute จากตระกูล
        // ที่หน้าแก้ไข (ซึ่งใช้ตัวนี้ตอน render) ไม่ได้แสดงไว้ด้วยซ้ำ —
        // resolveEffectiveFamilyAttributes() ตัวเดียวกับที่นั่นใช้ (คง "ทุกแถว"
        // ของ attribute ที่ family ผู้ชนะผูกไว้ ไม่ใช่แค่แถวแรกที่เจอ — จำเป็นตั้งแต่
        // 1 attribute อยู่ได้หลาย group ภายใน family เดียวกันแล้ว)
        $effectiveFamilyIds = $this->effectiveFamilyIds($product);
        $familyAttributes = $this->resolveEffectiveFamilyAttributes($effectiveFamilyIds, ['attribute', 'attributeGroup']);

        if ($familyAttributes->isNotEmpty()) {
            $placements = $familyAttributes
                ->filter(function ($fa) use ($user) {
                    $group = $fa->attributeGroup;
                    $attr = $fa->attribute;
                    if (! $group || ! $attr) {
                        return false;
                    }

                    // producttype มีแผงของตัวเองแล้ว (ดู buildProductFormProps()) —
                    // ข้ามให้ตรงกับที่ edit() ไม่โชว์มันใน assignedGroups เช่นกัน
                    if ($attr->code === self::PRODUCT_TYPE_ATTRIBUTE_CODE) {
                        return false;
                    }

                    if ($user && ! $this->canUserViewAttributeGroup($user, $group)) {
                        return false;
                    }

                    return ! $user || $this->canUserViewAttribute($user, $attr);
                })
                // คงเป็นคู่ (attribute, group_id) แยกกันตามตำแหน่งจริง — ไม่ .unique('id')
                // อีกต่อไป (ต่างจากเดิม) เพราะ attributeValues() ต้องดึงค่าของแต่ละ
                // group placement แยกกันตั้งแต่ product_values มี attribute_group_id
                // แล้ว (ดู migration 2026_09_23_000001_add_attribute_group_id_to_product_values_table)
                ->map(fn ($fa) => ['attribute' => $fa->attribute, 'group_id' => $fa->attribute_group_id]);
        } elseif (! empty($effectiveFamilyIds)) {
            // ยังไม่มี family attribute ให้ใช้เลย (แต่ resolve family ได้จริง) —
            // edit() จะ fallback ไปโชว์ system attribute ทั้งหมดใต้หมวด "General"
            // เลยทำแบบเดียวกันตรงนี้ด้วย (เงื่อนไข !empty($effectiveFamilyIds) กัน
            // เหมือนกับ buildProductFormProps() — สินค้าที่ไม่มีกลุ่มสินค้าที่ผูก
            // ตระกูลไว้เลย ไม่ควรได้ attribute ทั้งระบบมาด้วย) — ไม่มี group เลย
            // (group_id เป็น null/'ungrouped' เสมอ) เหมือน buildProductFormProps()
            $attributes = Attribute::whereNotIn('code', self::MASTER_CATEGORY_ATTRIBUTE_CODES)
                ->where('code', '!=', self::PRODUCT_TYPE_ATTRIBUTE_CODE)
                ->get();

            if ($user) {
                $attributes = $attributes->filter(fn ($attr) => $this->canUserViewAttribute($user, $attr));
            }

            $placements = $attributes->map(fn ($attr) => ['attribute' => $attr, 'group_id' => null]);
        } else {
            $placements = collect();
        }

        return $placements
            ->filter(fn ($p) => $p['attribute']->is_channel_based || $p['attribute']->is_locale_based)
            ->values();
    }

    /**
     * เช็คว่าผู้ใช้มีสิทธิ์ดู attribute group นี้ไหม เป็นแค่ wrapper บางๆ
     * ที่เก็บไว้เพื่อไม่ต้องแก้จุดเรียกใช้เดิมทุกจุดใน controller นี้ —
     * กฎจริงๆ ตอนนี้ย้ายไปอยู่ที่ AttributeAccessPolicy แล้ว
     * (ใช้ร่วมกับตัวกรองคอลัมน์ตอน import/export สินค้าแบบ bulk)
     */
    private function canUserViewAttributeGroup($user, $group): bool
    {
        return $this->attributeAccess->canViewGroup($user, $group);
    }

    /**
     * เช็คว่าผู้ใช้มีสิทธิ์ดู attribute ตัวนี้ไหม ดูรายละเอียดเพิ่มเติม
     * ที่ docblock ของ canUserViewAttributeGroup()
     */
    private function canUserViewAttribute($user, $attribute): bool
    {
        return $this->attributeAccess->canViewAttribute($user, $attribute);
    }

    /**
     * เช็คว่าผู้ใช้มีสิทธิ์ *แก้ไข* ค่าของ attribute group นี้ไหม ดูรายละเอียด
     * เพิ่มเติมที่ docblock ของ canUserViewAttributeGroup()
     */
    private function canUserEditAttributeGroup($user, $group): bool
    {
        return $this->attributeAccess->canEditGroup($user, $group);
    }

    /**
     * เช็คว่าผู้ใช้มีสิทธิ์ *แก้ไข* ค่าของ attribute ตัวนี้ไหม ดูรายละเอียด
     * เพิ่มเติมที่ docblock ของ canUserViewAttributeGroup()
     */
    private function canUserEditAttribute($user, $attribute): bool
    {
        if ($this->attributeAccess->canEditAttribute($user, $attribute)) {
            return true;
        }

        // "Can add" only (work grids custom role): while the product being edited has no value
        return $this->formProductId !== null
            && ! isset($this->filledAttributeIds[$attribute->id])
            && $this->attributeAccess->canAddAttribute($user, $attribute);
    }

    /**
     * เติมข้อมูลลงใน `options` ของ attribute แบบ select/multiselect ที่ eager-load
     * มาแล้ว ว่าแต่ละ option ถูก map ไว้กับ marketplace ไหนบ้าง — ใช้วิธีคำนวณ
     * แบบเดียวกับที่ BrandController::index() และ CategoryController::tree()
     * ใช้กับคอลัมน์ mapped_platforms ของตัวเอง ตอนนี้มีแค่ `pbrand` เท่านั้นที่มี
     * ข้อมูลจริงในสี่คอลัมน์นี้ (ดูที่ shopee_brand_id/lazada_brand_id/
     * tiktok_brand_id/woocommerce_brand_id ของ AttributeOption) แต่ฟังก์ชันนี้
     * รันให้กับทุก attribute เหมือนกันหมด แทนที่จะเช็คเจาะจงแค่ code นี้ —
     * เพราะทำแบบนี้ต้นทุนถูก (ไม่ต้อง query เพิ่ม `options` โหลดมาแล้ว)
     * และยังใช้ได้ถูกต้องถ้าวันหน้ามี select attribute ตัวอื่นเกิด map กับ
     * marketplace แบบนี้ขึ้นมาบ้าง ถ้า attribute ตัวไหนไม่ได้โหลด relation
     * `options` ไว้ (เช่นพวกที่ไม่ใช่ select type) ฟังก์ชันนี้จะไม่ทำอะไรเลย
     */
    private function decorateOptionsWithMappedPlatforms(Attribute $attr): void
    {
        if (! $attr->relationLoaded('options')) {
            return;
        }

        foreach ($attr->options as $option) {
            $option->mapped_platforms = collect([
                'lazada' => $option->lazada_brand_id,
                'shopee' => $option->shopee_brand_id,
                'tiktok' => $option->tiktok_brand_id,
                'woocommerce' => $option->woocommerce_brand_id,
            ])->filter()->keys()->values()->all();
        }
    }
}
