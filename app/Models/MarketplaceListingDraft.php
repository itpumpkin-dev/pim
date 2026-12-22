<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * มาสเตอร์สินค้าออนไลน์: a listing's edits not sent to its platform yet (OnlineProductFields).
 * `values` field key => new value; `base` field key => the store's value when it was changed.
 */
class MarketplaceListingDraft extends Model
{
    protected $fillable = ['marketplace_listing_id', 'values', 'base', 'updated_by'];

    protected function casts(): array
    {
        return ['values' => 'array', 'base' => 'array'];
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(MarketplaceListing::class, 'marketplace_listing_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
