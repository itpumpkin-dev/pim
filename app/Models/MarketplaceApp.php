<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A marketplace platform app's own credentials (Shopee: partner_id /
 * partner_key from Shopee Open Platform Console), one per environment
 * (test = sandbox, live). partner_key is stored encrypted and never sent to
 * the browser.
 */
class MarketplaceApp extends Model
{
    public const ENVIRONMENTS = ['test', 'live'];

    protected $fillable = ['platform', 'environment', 'partner_id', 'partner_key', 'meta', 'updated_by'];

    protected $hidden = ['partner_key'];

    protected function casts(): array
    {
        return ['partner_key' => 'encrypted', 'meta' => 'array'];
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(MarketplaceToken::class);
    }
}
