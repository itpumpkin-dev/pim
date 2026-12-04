<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One authorised shop's API tokens (see MarketplaceApp). Shopee: the access
 * token lives 4 hours, the refresh token 30 days and rotates on every
 * refresh, the seller's authorisation 365 days. `marketplace:refresh-tokens`
 * keeps the access token fresh. Tokens are stored encrypted and never sent
 * to the browser.
 */
class MarketplaceToken extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_REFRESH_FAILED = 'refresh_failed';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'marketplace_app_id', 'platform', 'shop_id', 'shop_name', 'region',
        'access_token', 'refresh_token', 'access_token_expires_at', 'refresh_token_expires_at',
        'authorization_expires_at', 'status', 'last_refreshed_at', 'last_error', 'meta', 'expiry_notified_at', 'connected_by',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'authorization_expires_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(MarketplaceApp::class, 'marketplace_app_id');
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }
}
