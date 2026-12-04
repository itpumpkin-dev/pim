<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ChannelTranslation;
use App\Models\Currency;
use App\Models\LazadaSellerAccount;
use App\Models\Locale;
use App\Models\MarketplaceToken;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeSellerAccount;
use App\Models\TikTokSellerAccount;
use App\Services\Catalog\MarketplaceApiCatalog;
use App\Services\CodeGenerator;
use App\Services\CodeRenameGuard;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaProductSyncService;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\TikTok\TikTokAccountResolver;
use App\Services\TikTok\TikTokCredentials;
use App\Services\WooCommerce\WooCommerceCredentials;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SalesPlatformController extends Controller
{
    /** แพลตฟอร์มในหน้า "ตั้งค่าการเชื่อมต่อ" (code ใน sales_platforms => ชื่อที่แสดง) */
    private const MARKETPLACE_PLATFORMS = [
        'shopee' => 'Shopee',
        'lazada' => 'Lazada',
        'tiktok' => 'TikTok',
        'woocommerce' => 'WooCommerce',
    ];

    /**
     * The built-in marketplace integrations are identified by their platform
     * code everywhere — firstOrCreate() in the sync actions below, the
     * `match` in SyncProductToMarketplaceJob, `{code}_category_id` columns in
     * MarketplaceSyncGate, routes/permissions like `marketplace_{code}` — so
     * these can't be renamed.
     */
    private const LOCKED_PLATFORM_CODES = ['lazada', 'shopee', 'tiktok', 'woocommerce'];

    public function index(): Response
    {
        $platforms = SalesPlatform::with(['shops' => fn ($q) => $q->orderBy('name')])
            ->orderBy('name')
            ->get();

        // the page checks `sales_platforms.edit_code` itself; this only says
        // which built-in rows stay locked regardless
        $platforms->each(fn (SalesPlatform $platform) => $platform->setAttribute(
            'code_locked',
            CodeRenameGuard::isLocked($platform->code, self::LOCKED_PLATFORM_CODES),
        ));

        // which credentials each shop's API calls use (own token / n8n) —
        // computed here, never by calling the n8n database
        $tokens = MarketplaceToken::with('app')->get()->keyBy('id');
        $platforms->each(fn (SalesPlatform $platform) => $platform->shops->each(
            fn (SalesPlatformShop $shop) => $shop->setAttribute('token_source', $this->tokenSource($shop, $tokens)),
        ));

        return Inertia::render('catalog/salesPlatforms/index', [
            'platforms' => $platforms,
            // own tokens to pick from in the shop dialog, per platform code
            'tokenOptions' => $this->tokenOptions($tokens),
        ]);
    }

    /** platforms whose shops can use an own token so far */
    private const OWN_TOKEN_PLATFORMS = ['lazada', 'shopee', 'tiktok'];

    /**
     * Shop dialog choices: Lazada / Shopee "{tokenId}" (one token = one
     * shop), TikTok "{tokenId}:{tiktokShopId}" (one seller token, several shops).
     *
     * @param  \Illuminate\Support\Collection<int, MarketplaceToken>  $tokens
     * @return array<string, list<array{value: string, label: string, linked_shop_id: ?int}>>
     */
    private function tokenOptions($tokens): array
    {
        $linkedTo = [];
        foreach (SalesPlatformShop::whereNotNull('marketplace_token_id')->get(['id', 'marketplace_token_id', 'marketplace_shop_id']) as $s) {
            $linkedTo[$this->tokenChoiceValue($s->marketplace_token_id, $s->marketplace_shop_id)] = $s->id;
        }

        $options = ['lazada' => [], 'shopee' => [], 'tiktok' => []];
        foreach ($tokens->sortBy('shop_name') as $t) {
            if ($t->platform === 'shopee') {
                $value = (string) $t->id;
                $env = $t->app?->environment;
                $options['shopee'][] = [
                    'value' => $value,
                    'label' => ($t->shop_name ?: '—').' · Shop ID '.$t->shop_id.($t->region ? ' · '.$t->region : '').($env && $env !== ShopeeAccountResolver::LIVE ? ' · '.strtoupper($env) : ''),
                    'linked_shop_id' => $linkedTo[$value] ?? null,
                ];
            } elseif ($t->platform === 'lazada') {
                $value = (string) $t->id;
                $options['lazada'][] = [
                    'value' => $value,
                    'label' => ($t->shop_name ?: '—').' · Seller ID '.$t->shop_id.($t->region ? ' · '.$t->region : ''),
                    'linked_shop_id' => $linkedTo[$value] ?? null,
                ];
            } elseif ($t->platform === 'tiktok') {
                foreach ((array) ($t->meta['shops'] ?? []) as $shop) {
                    if (! is_array($shop) || (string) ($shop['id'] ?? '') === '') {
                        continue;
                    }
                    $value = $this->tokenChoiceValue($t->id, (string) $shop['id']);
                    $options['tiktok'][] = [
                        'value' => $value,
                        'label' => ($shop['name'] ?? '—').($shop['code'] ?? null ? ' ('.$shop['code'].')' : '').' · '.($t->shop_name ?: 'seller').($shop['region'] ?? null ? ' · '.$shop['region'] : ''),
                        'linked_shop_id' => $linkedTo[$value] ?? null,
                    ];
                }
            }
        }

        return $options;
    }

    private function tokenChoiceValue(int|string $tokenId, ?string $shopId): string
    {
        return $shopId !== null && $shopId !== '' ? $tokenId.':'.$shopId : (string) $tokenId;
    }

    /**
     * What a shop calls its marketplace with: 'pim' (own token, usable),
     * 'n8n' (n8n seller account — also when the own token can't be used,
     * see LazadaAccountResolver / TikTokAccountResolver) or null. `problem`
     * says why a linked own token isn't used.
     *
     * @param  \Illuminate\Support\Collection<int, MarketplaceToken>  $tokens
     * @return array{source: ?string, n8n_id: int|string|null, token: ?array, problem: ?string}
     */
    private function tokenSource(SalesPlatformShop $shop, $tokens): array
    {
        $n8nId = $shop->lazada_seller_account_id ?: ($shop->shopee_seller_account_id ?: $shop->tiktok_seller_account_id);
        $token = $shop->marketplace_token_id ? $tokens->get($shop->marketplace_token_id) : null;

        $usable = false;
        $problem = null;
        $label = null;
        if ($token?->platform === 'tiktok') {
            $tiktokShop = TikTokCredentials::shopOf($token, $shop->marketplace_shop_id);
            $usable = TikTokAccountResolver::usable($token) && ! empty($tiktokShop['cipher']);
            $problem = $usable ? null : TikTokAccountResolver::problem($token, $shop->marketplace_shop_id);
            $label = $tiktokShop ? ($tiktokShop['name'] ?? null).($tiktokShop['code'] ?? null ? ' ('.$tiktokShop['code'].')' : '') : null;
        } elseif ($token) {
            $usable = $token->platform === 'shopee' ? ShopeeAccountResolver::usable($token) : LazadaAccountResolver::usable($token);
            if (! $usable) {
                $problem = $token->status !== MarketplaceToken::STATUS_ACTIVE
                    ? $token->status
                    : ($token->access_token_expires_at?->isPast() ? MarketplaceToken::STATUS_EXPIRED : 'unusable');
            }
        }

        return [
            'source' => $usable ? 'pim' : ($n8nId ? 'n8n' : null),
            'n8n_id' => $n8nId ?: null,
            'token' => $token ? [
                'id' => $token->id,
                'shop_name' => $label ?: $token->shop_name,
                // TikTok's seller open_id is long and meaningless to people
                'shop_id' => $token->platform === 'tiktok' ? null : $token->shop_id,
                'region' => $token->region,
            ] : null,
            'problem' => $problem,
        ];
    }

    /**
     * The shop dialog's "marketplace_token" ("{tokenId}" / "{tokenId}:{shopId}",
     * '' / null = none) → [marketplace_token_id, marketplace_shop_id]; null when
     * the field wasn't sent (keep what is stored). One shop per token (shop).
     *
     * @return array{marketplace_token_id: ?int, marketplace_shop_id: ?string}|null
     */
    private function tokenChoice(Request $request, SalesPlatform $platform, ?SalesPlatformShop $shop = null): ?array
    {
        if (! $request->has('marketplace_token')) {
            return null;
        }
        $value = trim((string) $request->input('marketplace_token', ''));
        if ($value === '') {
            return ['marketplace_token_id' => null, 'marketplace_shop_id' => null];
        }

        $fail = fn (string $message) => throw ValidationException::withMessages(['marketplace_token' => $message]);
        if (! in_array($platform->code, self::OWN_TOKEN_PLATFORMS, true)) {
            $fail(__('This platform cannot use a token from this system yet.'));
        }

        [$tokenId, $shopId] = array_pad(explode(':', $value, 2), 2, null);
        $token = ctype_digit((string) $tokenId) ? MarketplaceToken::where('platform', $platform->code)->find((int) $tokenId) : null;
        if (! $token) {
            $fail(__('The selected token does not exist.'));
        }
        if ($platform->code === 'tiktok') {
            if (! $shopId || ! TikTokCredentials::shopOf($token, $shopId)) {
                $fail(__('Choose one of the TikTok shops of that token.'));
            }
        } else {
            $shopId = null;
        }

        $taken = SalesPlatformShop::where('marketplace_token_id', $token->id)
            ->when($shopId !== null, fn ($q) => $q->where('marketplace_shop_id', $shopId))
            ->when($shop, fn ($q) => $q->whereKeyNot($shop->id))
            ->exists();
        if ($taken) {
            $fail(__('That token is already used by another shop.'));
        }

        return ['marketplace_token_id' => $token->id, 'marketplace_shop_id' => $shopId];
    }

    /**
     * "ตั้งค่าการเชื่อมต่อ" (มาสเตอร์ > มาร์เก็ตเพลส > ตั้งค่าการเชื่อมต่อ — การ์ดในหน้า
     * marketplace-hub พามาที่นี่) หน้าเดียวรวมทุกแพลตฟอร์ม (เดิมแยกหน้าต่อแพลตฟอร์ม
     * /marketplace/connect/{platform} — ตอนนี้ redirect มาที่นี่พร้อม ?platform=) แสดงตาราง
     * ร้านค้า (SalesPlatformShop) กรองด้วย ?platform= ได้ — ยังไม่มี action เพิ่ม/แก้ไข/ลบ
     * ในหน้านี้ (ใช้หน้า sales-platforms ที่มีอยู่แล้วไปก่อนสำหรับ CRUD)
     *
     * เห็นเฉพาะแพลตฟอร์มที่มีสิทธิ์ marketplace_{platform}.list_marketplace_{platform}
     * (ไม่มีเลยสักตัว → 403) — ?platform= ที่ไม่มีสิทธิ์/ไม่รู้จักถือเป็น "ทุก platform"
     * SalesPlatform อาจยังไม่มีแถวของแพลตฟอร์มไหนเลยก็ได้ → แค่ไม่มีร้านของแพลตฟอร์มนั้น
     */
    public function connectionSettings(Request $request): Response
    {
        $user = $request->user();
        $allowed = array_values(array_filter(
            array_keys(self::MARKETPLACE_PLATFORMS),
            fn (string $p) => $user?->hasPermission("marketplace_{$p}", "list_marketplace_{$p}"),
        ));
        abort_if($allowed === [], 403, 'You do not have permission to perform this action.');

        $platform = in_array($request->query('platform'), $allowed, true) ? $request->query('platform') : null;

        $shops = SalesPlatformShop::query()
            ->join('sales_platforms', 'sales_platforms.id', '=', 'sales_platform_shops.sales_platform_id')
            ->whereIn('sales_platforms.code', $platform ? [$platform] : $allowed)
            ->orderBy('sales_platforms.code')
            ->orderBy('sales_platform_shops.name')
            ->get([
                'sales_platform_shops.id', 'sales_platform_shops.code', 'sales_platform_shops.name',
                'sales_platform_shops.lazada_seller_account_id', 'sales_platform_shops.shopee_seller_account_id',
                'sales_platform_shops.tiktok_seller_account_id', 'sales_platform_shops.marketplace_token_id', 'sales_platform_shops.marketplace_shop_id', 'sales_platform_shops.is_active',
                'sales_platforms.code as platform',
            ]);

        $tokens = MarketplaceToken::with('app')->get()->keyBy('id');
        $shops->each(fn (SalesPlatformShop $shop) => $shop->setAttribute('token_source', $this->tokenSource($shop, $tokens)));

        return Inertia::render('catalog/marketplace/connection-settings', [
            'platforms' => array_map(fn (string $p) => ['value' => $p, 'label' => self::MARKETPLACE_PLATFORMS[$p]], $allowed),
            'platform' => $platform,
            'shops' => $shops,
        ]);
    }

    /**
     * แท็บ "API Usage" — หน้าดูอ้างอิงว่าแอปนี้เรียก API อะไรของ marketplace บ้าง
     * (MarketplaceApiCatalog) พร้อมบอกด้วยว่าแต่ละแพลตฟอร์มมี credentials
     * ที่ใช้งานได้อยู่หรือเปล่า ตัวมันเองไม่เคยเรียก API ที่อยู่ในรายการนี้เลย
     * (ดู docblock ของคลาสนั้น) — "configured" เช็คแค่ว่า *มี* credentials อยู่
     * เท่านั้น ไม่ได้เช็คว่ามันยังใช้งานได้จริงหรือเปล่า
     */
    public function apiUsage(): Response
    {
        $platforms = MarketplaceApiCatalog::platforms();

        foreach (['lazada' => LazadaSellerAccount::class, 'shopee' => ShopeeSellerAccount::class, 'tiktok' => TikTokSellerAccount::class] as $key => $model) {
            $platforms[$key]['configured'] = $this->tokenTableHasRows($model);
        }

        // own tokens count too (the resolvers use them first)
        if (LazadaAccountResolver::usableTokens()->exists()) {
            $platforms['lazada']['configured'] = true;
        }
        if (TikTokAccountResolver::usableTokens()->exists()) {
            $platforms['tiktok']['configured'] = true;
        }
        if (ShopeeAccountResolver::usableTokens()->whereHas('app', fn ($q) => $q->where('environment', ShopeeAccountResolver::LIVE))->exists()) {
            $platforms['shopee']['configured'] = true;
        }

        $platforms['woocommerce']['configured'] = WooCommerceCredentials::configured();

        return Inertia::render('catalog/salesPlatforms/api-usage', [
            'platforms' => $platforms,
        ]);
    }

    /**
     * เช็คว่าตาราง token ของ n8n สำหรับแพลตฟอร์มนี้มีข้อมูลอยู่อย่างน้อย 1 แถวไหม —
     * คืนค่า `null` (ไม่ใช่ `false`) ถ้าเชื่อมต่อฐานข้อมูล n8n เองไม่ได้เลย เพื่อให้
     * หน้าจอแสดง "เช็คไม่ได้" แทนที่จะขึ้น "ยังไม่ได้ตั้งค่า" ซึ่งจะทำให้เข้าใจผิด
     * ทั้งที่จริงๆ แล้วเป็นปัญหาที่ infra
     *
     * @param  class-string<LazadaSellerAccount|ShopeeSellerAccount|TikTokSellerAccount>  $model
     */
    private function tokenTableHasRows(string $model): ?bool
    {
        try {
            return $model::query()->exists();
        } catch (\Throwable $e) {
            Log::warning('Could not reach n8n token table while building API usage view.', ['model' => $model, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function storePlatform(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        CodeGenerator::createWithRetry('sales_platforms', 'platform', fn ($code) => SalesPlatform::create([
            ...$validated,
            'code' => $code,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]), maxLength: 50);

        return back()->with('success', 'Platform created successfully.');
    }

    public function updatePlatform(Request $request, SalesPlatform $salesPlatform): RedirectResponse
    {
        $newCode = CodeRenameGuard::resolve($request, $salesPlatform, 'sales_platforms', self::LOCKED_PLATFORM_CODES, maxLength: 50);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($salesPlatform, $validated, $newCode, $request) {
            // attribute_groups.platform is a foreign key onto this code with no
            // ON UPDATE CASCADE — detach those groups, rename, re-attach
            $groupIds = $newCode !== null
                ? DB::table('attribute_groups')->where('platform', $salesPlatform->code)->pluck('id')
                : collect();
            if ($groupIds->isNotEmpty()) {
                DB::table('attribute_groups')->whereIn('id', $groupIds)->update(['platform' => null]);
            }

            $salesPlatform->update([
                ...$validated,
                'code' => $newCode ?? $salesPlatform->code,
                'updated_by' => $request->user()?->id,
            ]);

            if ($groupIds->isNotEmpty()) {
                DB::table('attribute_groups')->whereIn('id', $groupIds)->update(['platform' => $newCode]);
            }
        });

        return back()->with('success', 'Platform updated successfully.');
    }

    public function destroyPlatform(SalesPlatform $salesPlatform): RedirectResponse
    {
        $salesPlatform->delete();

        return back()->with('success', 'Platform deleted successfully.');
    }

    public function storeShop(Request $request, SalesPlatform $salesPlatform): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'lazada_seller_account_id' => ['nullable', 'integer'],
            'is_active' => ['boolean'],
        ]);
        $validated = [...$validated, ...($this->tokenChoice($request, $salesPlatform) ?? [])];

        $shop = CodeGenerator::createWithRetry(
            'sales_platform_shops',
            'shop',
            fn ($code) => $salesPlatform->shops()->create([
                ...$validated,
                'code' => $code,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]),
            scope: ['sales_platform_id' => $salesPlatform->id],
        );

        // เมธอด sync*Shops() ทั้งสามตัวด้านล่างทำแบบนี้ให้กับ shop ของ
        // Lazada/Shopee/TikTok อยู่แล้ว ส่วน shop ที่สร้างเองด้วยมือ (ซึ่งเป็นวิธีเดียว
        // ที่จะเพิ่ม shop ให้แพลตฟอร์มที่ไม่มีแหล่งบัญชีจากภายนอก เช่น WooCommerce)
        // ก็ต้องมี channel แบบเดียวกันนี้เหมือนกัน เพื่อให้ค่าของ product แยกตาม
        // ร้านได้ด้วย
        $this->ensureChannelFor($shop, $salesPlatform, $request);

        return back()->with('success', 'Shop created successfully.');
    }

    public function updateShop(Request $request, SalesPlatformShop $shop): RedirectResponse
    {
        // shop codes are unique per platform and never looked up by value
        // (marketplace syncs match shops by seller account id)
        $newCode = CodeRenameGuard::resolve(
            $request,
            $shop,
            'sales_platforms',
            uniqueScope: fn ($rule) => $rule->where('sales_platform_id', $shop->sales_platform_id),
        );

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'lazada_seller_account_id' => ['nullable', 'integer'],
            'is_active' => ['boolean'],
        ]);
        $validated = [...$validated, ...($this->tokenChoice($request, $shop->platform, $shop) ?? [])];

        $shop->update([
            ...$validated,
            'code' => $newCode ?? $shop->code,
            'updated_by' => $request->user()?->id,
        ]);

        // เติม channel ย้อนหลังให้ shop ที่ถูกสร้างไว้ก่อนที่จะแก้ storeShop() ด้านบน
        // — ensureChannelFor() จะไม่ทำอะไรเลยถ้า $shop->channel_id ถูกตั้งค่าไว้แล้ว
        $this->ensureChannelFor($shop, $shop->platform, $request);

        return back()->with('success', 'Shop updated successfully.');
    }

    public function destroyShop(SalesPlatformShop $shop): RedirectResponse
    {
        $shop->delete();

        return back()->with('success', 'Shop deleted successfully.');
    }

    /**
     * ตัว bootstrap ที่รันครั้งเดียวหรือรันซ้ำก็ได้: ดึง Lazada shop ที่เชื่อมต่อ
     * ไว้แล้วใน n8n (lazada_tokens) และในหน้า Lazada Access Token ของแอปนี้เอง
     * (marketplace_tokens) เข้ามาใส่ใน sales_platform_shops ภายใต้แพลตฟอร์ม
     * 'lazada' โดย match กันด้วย seller_id ทำให้รันซ้ำแค่อัปเดตชื่อ — ร้านที่มี
     * token ของแอปนี้แล้วจะถูกผูก marketplace_token_id ไว้ (ใช้ก่อน n8n) ถ้าต่อ
     * ฐานข้อมูล n8n ไม่ได้ก็ยังผูก/สร้างจาก token ของแอปนี้ได้
     */
    public function syncLazadaShops(Request $request): RedirectResponse
    {
        $platform = SalesPlatform::firstOrCreate(
            ['code' => 'lazada'],
            ['name' => 'Lazada', 'created_by' => $request->user()?->id, 'updated_by' => $request->user()?->id]
        );

        $synced = 0;
        $n8nError = null;
        try {
            $n8nAccounts = LazadaSellerAccount::active()->get();
        } catch (\Throwable $e) {
            Log::warning('Lazada shop sync: n8n unreachable, syncing own tokens only', ['error' => $e->getMessage()]);
            $n8nAccounts = collect();
            $n8nError = $e->getMessage();
        }

        foreach ($n8nAccounts as $account) {
            $shop = SalesPlatformShop::firstOrNew([
                'sales_platform_id' => $platform->id,
                'lazada_seller_account_id' => $account->id,
            ]);

            if (! $shop->exists) {
                $shop->code = 'seller_'.($account->seller_id ?: $account->id);
                $shop->created_by = $request->user()?->id;
            }

            $shop->name = trim($account->shop_name);
            $shop->is_active = true;
            $shop->updated_by = $request->user()?->id;
            $shop->save();

            $this->ensureChannelFor($shop, $platform, $request);

            $synced++;
        }

        // own tokens: link existing shops (seller_id, then shop name), create a
        // shop for the rest — but only while every Lazada shop already has a
        // token: a token nothing matched may well belong to one of those shops
        // (pick it in the shop dialog), and a second shop would duplicate it
        $linked = count(LazadaAccountResolver::linkShops());
        $created = 0;
        $unmatched = 0;
        $unlinkedShops = LazadaAccountResolver::lazadaShops()->whereNull('marketplace_token_id')->exists();
        $linkedTokenIds = SalesPlatformShop::whereNotNull('marketplace_token_id')->pluck('marketplace_token_id')->flip()->all();
        foreach (MarketplaceToken::where('platform', 'lazada')->orderBy('id')->get() as $token) {
            if (isset($linkedTokenIds[$token->id])) {
                continue;
            }
            $code = 'seller_'.$token->shop_id;
            if ($unlinkedShops || SalesPlatformShop::where('code', $code)->exists()) {
                $unmatched++;

                continue;
            }
            $shop = SalesPlatformShop::create([
                'sales_platform_id' => $platform->id,
                'code' => $code,
                'name' => trim((string) ($token->shop_name ?: $token->shop_id)),
                'marketplace_token_id' => $token->id,
                'is_active' => true,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);
            $this->ensureChannelFor($shop, $platform, $request);
            $created++;
        }

        $message = "Synced {$synced} Lazada shop(s) from n8n; linked {$linked} and created {$created} from this app's Lazada tokens.";
        if ($unmatched > 0) {
            $message .= " {$unmatched} Lazada token(s) matched no shop — choose the token in the shop's Edit dialog.";
        }
        if ($n8nError !== null) {
            return back()->with('error', $message.' n8n could not be reached: '.$n8nError);
        }
        if ($unmatched > 0) {
            return back()->with('warning', $message);
        }

        return back()->with('success', $message);
    }

    /**
     * bootstrap แบบเดียวกับ syncLazadaShops() ด้านบน แต่ดึงจาก shopee_tokens
     * ของ n8n เข้ามาใส่ใน sales_platform_shops ภายใต้แพลตฟอร์ม 'shopee' แทน
     * โดย match กันด้วย shop_id ดูที่ ShopeeSellerAccount ว่าทำไมตรงนี้ถึงใช้
     * ::all() แทน scope ::active() — เพราะ shopee_tokens ไม่มีคอลัมน์
     * is_active ให้กรอง
     */
    public function syncShopeeShops(Request $request): RedirectResponse
    {
        $platform = SalesPlatform::firstOrCreate(
            ['code' => 'shopee'],
            ['name' => 'Shopee', 'created_by' => $request->user()?->id, 'updated_by' => $request->user()?->id]
        );

        $synced = 0;
        $n8nError = null;
        try {
            $n8nAccounts = ShopeeSellerAccount::all();
        } catch (\Throwable $e) {
            Log::warning('Shopee shop sync: n8n unreachable, syncing own tokens only', ['error' => $e->getMessage()]);
            $n8nAccounts = collect();
            $n8nError = $e->getMessage();
        }

        foreach ($n8nAccounts as $account) {
            $shop = SalesPlatformShop::firstOrNew([
                'sales_platform_id' => $platform->id,
                'shopee_seller_account_id' => $account->shop_id,
            ]);

            if (! $shop->exists) {
                $shop->code = 'shop_'.$account->shop_id;
                $shop->created_by = $request->user()?->id;
            }

            $shop->name = trim($account->shop_name ?: $account->shop_id);
            $shop->is_active = true;
            $shop->updated_by = $request->user()?->id;
            $shop->save();

            $this->ensureChannelFor($shop, $platform, $request);

            $synced++;
        }

        // own live tokens: link existing shops (shop_id, then shop name), create a
        // shop for the rest — only while every Shopee shop already has a token
        // (see syncLazadaShops() for why)
        $linked = count(ShopeeAccountResolver::linkShops());
        $created = 0;
        $unmatched = 0;
        $unlinkedShops = ShopeeAccountResolver::shopeeShops()->whereNull('marketplace_token_id')->exists();
        $linkedTokenIds = SalesPlatformShop::whereNotNull('marketplace_token_id')->pluck('marketplace_token_id')->flip()->all();
        foreach (ShopeeAccountResolver::liveTokens() as $token) {
            if (isset($linkedTokenIds[$token->id])) {
                continue;
            }
            $code = 'shop_'.$token->shop_id;
            if ($unlinkedShops || SalesPlatformShop::where('code', $code)->exists()) {
                $unmatched++;

                continue;
            }
            $shop = SalesPlatformShop::create([
                'sales_platform_id' => $platform->id,
                'code' => $code,
                'name' => trim((string) ($token->shop_name ?: $token->shop_id)),
                'marketplace_token_id' => $token->id,
                'is_active' => true,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);
            $this->ensureChannelFor($shop, $platform, $request);
            $created++;
        }

        $message = "Synced {$synced} Shopee shop(s) from n8n; linked {$linked} and created {$created} from this app's Shopee tokens.";
        if ($unmatched > 0) {
            $message .= " {$unmatched} Shopee token(s) matched no shop — choose the token in the shop's Edit dialog.";
        }
        if ($n8nError !== null) {
            return back()->with('error', $message.' n8n could not be reached: '.$n8nError);
        }
        if ($unmatched > 0) {
            return back()->with('warning', $message);
        }

        return back()->with('success', $message);
    }

    /**
     * bootstrap แบบเดียวกับ syncLazadaShops()/syncShopeeShops() ด้านบน แต่ดึงจาก
     * tiktok_tokens ของ n8n เข้ามาใส่ใน sales_platform_shops ภายใต้แพลตฟอร์ม
     * 'tiktok' แทน โดย match กันด้วย id (tiktok_tokens.id ซึ่งเป็น int auto-increment
     * เหมือน lazada_tokens.id — ต่างจาก shopee_tokens ที่ shop_id เป็น string)
     * ดูที่ TikTokSellerAccount ว่าทำไมตรงนี้ถึงใช้ ::all() แทน scope ::active()
     * — เพราะ tiktok_tokens ไม่มีคอลัมน์ is_active ให้กรอง เหมือนกับ shopee_tokens
     * เลย ใช้ shops_code (โค้ดร้านสั้นๆ ของ TikTok เอง เช่น "THLCVRLWA7") เป็น
     * shop code ในระบบเรา แทนที่จะใช้ seller_id ซึ่งเป็น string ยาวๆ คล้าย token
     * ที่ไม่เหมาะจะใช้เป็น identifier ที่คนอ่านเข้าใจได้หรือใช้ใน URL
     */
    public function syncTikTokShops(Request $request): RedirectResponse
    {
        $platform = SalesPlatform::firstOrCreate(
            ['code' => 'tiktok'],
            ['name' => 'TikTok', 'created_by' => $request->user()?->id, 'updated_by' => $request->user()?->id]
        );

        $synced = 0;
        $n8nError = null;
        try {
            $n8nAccounts = TikTokSellerAccount::all();
        } catch (\Throwable $e) {
            Log::warning('TikTok shop sync: n8n unreachable, syncing own tokens only', ['error' => $e->getMessage()]);
            $n8nAccounts = collect();
            $n8nError = $e->getMessage();
        }

        foreach ($n8nAccounts as $account) {
            $shop = SalesPlatformShop::firstOrNew([
                'sales_platform_id' => $platform->id,
                'tiktok_seller_account_id' => $account->id,
            ]);

            if (! $shop->exists) {
                $shop->code = 'shop_'.($account->shops_code ?: $account->id);
                $shop->created_by = $request->user()?->id;
            }

            $shop->name = trim($account->seller_name ?: $account->shops_code ?: (string) $account->id);
            $shop->is_active = true;
            $shop->updated_by = $request->user()?->id;
            $shop->save();

            $this->ensureChannelFor($shop, $platform, $request);

            $synced++;
        }

        // own tokens: link existing shops (shop code, then shop name), create a
        // shop for the rest — only while every TikTok shop already has a token
        // (see syncLazadaShops() for why)
        $linked = count(TikTokAccountResolver::linkShops());
        $created = 0;
        $unmatched = 0;
        $unlinkedShops = TikTokAccountResolver::tiktokShops()->whereNull('marketplace_token_id')->exists();
        $taken = [];
        foreach (SalesPlatformShop::whereNotNull('marketplace_token_id')->get(['marketplace_token_id', 'marketplace_shop_id']) as $s) {
            $taken[$s->marketplace_token_id.':'.$s->marketplace_shop_id] = true;
        }
        foreach (TikTokAccountResolver::tokenShops() as ['token' => $token, 'shop' => $tiktokShop]) {
            if (isset($taken[$token->id.':'.$tiktokShop['id']])) {
                continue;
            }
            $code = 'shop_'.($tiktokShop['code'] ?? null ?: $tiktokShop['id']);
            if ($unlinkedShops || SalesPlatformShop::where('code', $code)->exists()) {
                $unmatched++;

                continue;
            }
            $shop = SalesPlatformShop::create([
                'sales_platform_id' => $platform->id,
                'code' => $code,
                'name' => trim((string) (($tiktokShop['name'] ?? null) ?: ($token->shop_name ?: $code))),
                'marketplace_token_id' => $token->id,
                'marketplace_shop_id' => (string) $tiktokShop['id'],
                'is_active' => true,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);
            $this->ensureChannelFor($shop, $platform, $request);
            $created++;
        }

        $message = "Synced {$synced} TikTok shop(s) from n8n; linked {$linked} and created {$created} from this app's TikTok tokens.";
        if ($unmatched > 0) {
            $message .= " {$unmatched} TikTok shop(s) of the tokens matched no shop — choose the token in the shop's Edit dialog.";
        }
        if ($n8nError !== null) {
            return back()->with('error', $message.' n8n could not be reached: '.$n8nError);
        }
        if ($unmatched > 0) {
            return back()->with('warning', $message);
        }

        return back()->with('success', $message);
    }

    /**
     * รีเฟรชสถานะ live-listing ตัวจริง (product_platform_shops.status/
     * platform_item_id/last_synced_at) ให้ทุก shop ของ Lazada ที่ active อยู่ —
     * เป็นตัวขับข้อมูลคอลัมน์ "Sales Channels" ในหน้ารายการ Products อ่านข้อมูล
     * จาก Lazada (LazadaProductSyncService::syncLiveStatus()) แล้วเขียนกลับ
     * เข้า DB ของเราเองเท่านั้น — เสี่ยงพอๆ กับ syncLazadaShops()/
     * CategoryController::syncLazadaCategories() ด้านบน รันซ้ำเมื่อไหร่ก็ได้
     * ปลอดภัย
     *
     * รันแบบ synchronous แทนที่จะเป็น queued job — เช็คจากของจริงแล้วเมื่อ
     * 2026-08-13: environment นี้มี job ค้างอยู่ในตาราง `jobs` ถึง 225 job
     * จากเมื่อ 5 วันก่อน (กระจุกอยู่ในช่วง ~20 นาทีเดียวกัน หลังจากนั้นไม่มีอีกเลย)
     * แปลว่า queue worker ไม่ได้รันอยู่แบบเสถียรในนี้ ถ้าเอาไปทำเป็น queue จะกลาย
     * เป็นแลก timeout ที่เห็นได้ชัด มาเป็น no-op แบบเงียบๆ แทน (dispatch ไปแล้ว
     * ขึ้น "success" แต่ไม่มีอะไรรันจริงเลย) ซึ่งแย่กว่าเดิม เลยใช้วิธีนี้แทน:
     * set_time_limit() ครอบคลุมทั้ง 8 shop × การเรียก Lazada แบบแบ่งหน้าหลาย
     * ครั้งต่อ shop (เช็คแล้วว่าเกินเพดาน 60 วินาทีเริ่มต้นของ PHP จริงๆ) และการ
     * พักสั้นๆ ระหว่าง shop ก็ช่วยกระจายการยิง request ลดโอกาส (ไม่ได้การันตี —
     * limit ของ Lazada เองก็ไม่เปิดเผยชัดเจน) โดนลิมิต "901: too frequent" ของ
     * Lazada ซึ่งเคยเกิดขึ้นกับ shop หนึ่งระหว่างรันก่อนจะแก้ตรงนี้
     */
    public function syncLiveStatus(): RedirectResponse
    {
        set_time_limit(300);

        $shops = SalesPlatformShop::linkedToLazada()->get();

        $totalMatched = 0;
        $failed = 0;
        foreach ($shops as $shop) {
            try {
                $result = LazadaProductSyncService::forShop($shop)->syncLiveStatus($shop);
                $totalMatched += $result['matched'];
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Lazada live-status sync failed for shop', [
                    'shop_id' => $shop->id,
                    'shop_name' => $shop->name,
                    'error' => $e->getMessage(),
                ]);
            }

            usleep(300_000);
        }

        $message = 'Synced live status for '.($shops->count() - $failed)." of {$shops->count()} shop(s), {$totalMatched} product(s) matched live.";
        if ($failed > 0) {
            $message .= " {$failed} shop(s) failed — check storage/logs/laravel.log.";
        }

        return back()->with('success', $message);
    }

    /**
     * sync แบบเดียวกับ syncLiveStatus() ด้านบน แต่ทำแค่ shop เดียว — เสร็จได้
     * สบายๆ ภายใน time limit เริ่มต้นของ PHP (วน pagination แค่ของ shop เดียว
     * ไม่ใช่ต่อกัน 8 shop) และใช้ rate limit ของ Lazada แค่ส่วนของ shop นี้เท่านั้น
     * ทำให้ shop ที่ sync แบบ bulk แล้วพัง (หรือแค่อยากเช็คไวๆ) รีทรายเฉพาะตัว
     * เองได้ โดยไม่ต้องรอ — หรือไปโดนลิมิตซ้ำผ่าน — shop ตัวอื่นๆ
     */
    public function syncShopLiveStatus(SalesPlatformShop $shop): RedirectResponse
    {
        if (! $shop->lazada_seller_account_id && ! $shop->marketplace_token_id) {
            return back()->with('error', "'{$shop->name}' has no linked Lazada account to sync from.");
        }

        try {
            $result = LazadaProductSyncService::forShop($shop)->syncLiveStatus($shop);

            return back()->with('success', "Synced '{$shop->name}': {$result['matched']} product(s) matched live (of {$result['total_live']} live on Lazada).");
        } catch (\Throwable $e) {
            Log::error('Lazada live-status sync failed for shop', [
                'shop_id' => $shop->id,
                'shop_name' => $shop->name,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', "Failed to sync '{$shop->name}': ".$e->getMessage());
        }
    }

    /**
     * ทุก shop ต้องมี Channel เพื่อให้กลไก scoping ค่าตาม channel ที่มีอยู่แล้วใน
     * หน้า Edit Product (price, description, ...) เก็บค่าเฉพาะของ shop นั้นได้
     * ด้วย — ดูที่บทสนทนาเรื่องดีไซน์ "sales platforms vs channels"
     * จะสร้างให้แค่ครั้งเดียวต่อ shop เท่านั้น ถ้ามี channel ผูกอยู่แล้วจะไม่แตะต้องเลย
     */
    private function ensureChannelFor(SalesPlatformShop $shop, SalesPlatform $platform, Request $request): void
    {
        if ($shop->channel_id) {
            return;
        }

        $defaultLocale = Locale::where('code', 'th')->first();
        $defaultCurrency = Currency::where('code', 'THB')->first();

        if (! $defaultLocale || ! $defaultCurrency) {
            return;
        }

        $channel = Channel::create([
            'code' => $platform->code.'_'.$shop->code,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]);

        $channel->locales()->sync([$defaultLocale->id]);
        $channel->currencies()->sync([$defaultCurrency->id]);

        foreach (Locale::where('enabled', true)->get() as $locale) {
            ChannelTranslation::create([
                'channel_id' => $channel->id,
                'locale_id' => $locale->id,
                'name' => $shop->name,
            ]);
        }

        $shop->channel_id = $channel->id;
        $shop->save();

        // Channel::cachedAll() (ใช้โดยแผง Sales Channels ใน ProductController::edit()
        // และที่อื่นๆ) จะ key ด้วยเลขเวอร์ชันตัวนี้ ถ้าไม่ทำแบบนี้มันจะไม่มีทางรู้เลยว่ามี
        // channel ที่ถูกสร้างนอก ChannelController::store() — เช็คจากของจริงแล้วเมื่อ
        // 2026-08-20: channel ใหม่ของ shop มีอยู่ในฐานข้อมูลจริง แต่ไม่เคยโผล่ในลิสต์
        // Sales Channels ของหน้า edit product เลยจนกว่าจะเพิ่มบรรทัดนี้เข้าไป เพราะ
        // cache ของลิสต์ channel ไม่เคยถูก invalidate
        Channel::bumpListVersion();
    }
}
