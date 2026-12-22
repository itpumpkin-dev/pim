<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * สร้างสินค้าใหม่บนหน้าร้าน: a product not on the shop yet, as a draft (NewOnlineProduct). `values`
 * field key => value, as the online product edit page keys them.
 */
class MarketplaceNewListingDraft extends Model
{
    protected $fillable = [
        'sales_platform_shop_id', 'platform', 'product_id', 'category_id', 'brand_id',
        'platform_category_id', 'platform_brand_id', 'values', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['values' => 'array'];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(SalesPlatformShop::class, 'sales_platform_shop_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
