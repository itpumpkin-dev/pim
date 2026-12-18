<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaCredentials;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\Shopee\ShopeeCredentials;
use App\Services\TikTok\TikTokAccountResolver;
use App\Services\TikTok\TikTokCredentials;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class SalesPlatformShop extends Model
{
    use Auditable;

    protected $fillable = [
        'sales_platform_id',
        'channel_id',
        'code',
        'name',
        'lazada_seller_account_id',
        'shopee_seller_account_id',
        'tiktok_seller_account_id',
        'marketplace_token_id',
        'marketplace_shop_id',
        'woocommerce_site_id',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function platform(): BelongsTo
    {
        return $this->belongsTo(SalesPlatform::class, 'sales_platform_id');
    }

    /**
     * The Channel used to scope this shop's product values (price,
     * description, ...) — see syncLazadaShops(), which keeps this in sync.
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * Every listing actually on this shop (Product Matching — see
     * MarketplaceListingSyncService).
     */
    public function marketplaceListings(): HasMany
    {
        return $this->hasMany(MarketplaceListing::class);
    }

    /**
     * Cached full product details of this shop's listing items, one row per
     * item (see MarketplaceListingDetailService).
     */
    public function marketplaceListingDetails(): HasMany
    {
        return $this->hasMany(MarketplaceListingDetail::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Every shop with a linked Channel (the ones a product can actually be
     * pushed to — see ProductController::edit()'s channelGroups, which
     * queries this same shape), grouped by platform name — used by the
     * product list's bulk "Share" dialog to build its channel picker
     * without re-running this join on every grid search/filter keystroke.
     * Short TTL rather than the app's usual versioned-cache convention:
     * shops change rarely and there's no single CRUD entry point worth
     * wiring invalidation through, same trade-off as
     * BrandController::brandProductCounts().
     *
     * @return array<int, array{platform: string, shops: array<int, array{id: int, name: string}>}>
     */
    public static function cachedGroupedByPlatform(): array
    {
        return Cache::remember(
            'sales_platform_shops.grouped_by_platform',
            now()->addMinutes(10),
            fn () => static::with('platform:id,code,name')
                ->whereNotNull('channel_id')
                ->get(['id', 'name', 'sales_platform_id'])
                ->groupBy(fn (self $shop) => $shop->platform->name ?? 'Other')
                ->map(fn ($shops, $platform) => [
                    'platform' => $platform,
                    'shops' => $shops->map(fn (self $shop) => ['id' => $shop->id, 'name' => $shop->name])->values()->all(),
                ])
                ->values()
                ->all()
        );
    }

    /** This app's own API token for the shop (Access Token pages). */
    /** WooCommerce shops: the site this shop calls (several WooCommerce sites can be connected). */
    public function woocommerceSite(): BelongsTo
    {
        return $this->belongsTo(WooCommerceSite::class, 'woocommerce_site_id');
    }

    public function marketplaceToken(): BelongsTo
    {
        return $this->belongsTo(MarketplaceToken::class);
    }

    /**
     * Lazada credentials for this shop — own token first, n8n account as
     * the fallback (LazadaAccountResolver).
     */
    public function lazadaCredentials(): ?LazadaCredentials
    {
        return LazadaAccountResolver::forShop($this);
    }

    /**
     * TikTok credentials for this shop — own token (+ the chosen TikTok
     * shop's cipher) first, n8n account as the fallback (TikTokAccountResolver).
     */
    public function tiktokCredentials(): ?TikTokCredentials
    {
        return TikTokAccountResolver::forShop($this);
    }

    /** Shops that can call TikTok: linked to an own token or an n8n account. */
    public function scopeLinkedToTikTok($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('tiktok_seller_account_id')
            ->orWhereHas('marketplaceToken', fn ($t) => $t->where('platform', 'tiktok')));
    }

    /** Shopee credentials for this shop — own token first, n8n account as the fallback (ShopeeAccountResolver). */
    public function shopeeCredentials(): ?ShopeeCredentials
    {
        return ShopeeAccountResolver::forShop($this);
    }

    /** Shops that can call Shopee: linked to an own token or an n8n account. */
    public function scopeLinkedToShopee($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('shopee_seller_account_id')
            ->orWhereHas('marketplaceToken', fn ($t) => $t->where('platform', 'shopee')));
    }

    /** Shops that can call Lazada: linked to an own token or an n8n account. */
    public function scopeLinkedToLazada($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('lazada_seller_account_id')
            ->orWhereHas('marketplaceToken', fn ($t) => $t->where('platform', 'lazada')));
    }

    /**
     * lazada_seller_account_id points at a row in n8n's separate database
     * (see LazadaSellerAccount), so it can't be a real Eloquent relation —
     * resolved with a lookup instead.
     */
    public function lazadaAccount(): ?LazadaSellerAccount
    {
        if (! $this->lazada_seller_account_id) {
            return null;
        }

        return LazadaSellerAccount::find($this->lazada_seller_account_id);
    }

    /**
     * shopee_seller_account_id points at a row in n8n's separate database
     * (see ShopeeSellerAccount), same cross-database situation as
     * lazadaAccount() above — resolved with a lookup instead of a relation.
     */
    public function shopeeAccount(): ?ShopeeSellerAccount
    {
        if (! $this->shopee_seller_account_id) {
            return null;
        }

        return ShopeeSellerAccount::find($this->shopee_seller_account_id);
    }

    /**
     * tiktok_seller_account_id points at a row in n8n's separate database
     * (see TikTokSellerAccount), same cross-database situation as
     * lazadaAccount()/shopeeAccount() above — resolved with a lookup instead
     * of a relation.
     */
    public function tiktokAccount(): ?TikTokSellerAccount
    {
        if (! $this->tiktok_seller_account_id) {
            return null;
        }

        return TikTokSellerAccount::find($this->tiktok_seller_account_id);
    }
}
