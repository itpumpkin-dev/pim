<?php

namespace App\Services\Marketplace\Listings;

use App\Models\AuditLog;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingComponent;
use Illuminate\Support\Facades\DB;

/**
 * Links a marketplace listing to PIM — one product (optionally a pack of N) or a bundle of
 * several — or unlinks it. DB only, one AuditLog row per change (MarketplaceListing itself
 * isn't Auditable: the sync touches thousands of rows). Used by the "จับคู่สินค้า" page
 * (ProductMatchingActionsController) and the "จัดการ" dialog of ค้นหารายการสินค้ามาร์เกตเพลส
 * (MarketplaceListingMappingController).
 *
 * Unlink resets match_method to NULL, so the next sync may auto-match the listing again by
 * exact SKU; to keep a listing out of matching, ignore it.
 */
class ListingLinker
{
    public function linkSingle(MarketplaceListing $listing, int $productId, ?int $packQuantity, string $method, ?int $userId, ?string $suggestionType = null, array $auditExtra = []): void
    {
        $before = $this->snapshot($listing);

        DB::transaction(function () use ($listing, $productId, $packQuantity, $method, $userId) {
            $listing->components()->delete();
            $listing->forceFill([
                'product_id' => $productId,
                'pack_quantity' => $packQuantity,
                'match_method' => $method,
                'matched_at' => now(),
                'matched_by' => $userId,
                'ignored_at' => null,
                'ignored_by' => null,
                'ignore_reason' => null,
            ])->save();
        });

        AuditLog::record('marketplace_listing_linked', $listing, $before, $this->snapshot($listing->fresh()) + array_filter(['suggestion_type' => $suggestionType]) + $auditExtra);
    }

    /**
     * A bundle = component rows + product_id NULL; match_method is 'bundle'
     * (by hand) or 'suggested' (accepted suggestion).
     *
     * @param  list<array{product_id: int, quantity: int}>  $components
     */
    public function linkBundle(MarketplaceListing $listing, array $components, string $method, ?int $userId, ?string $suggestionType = null): void
    {
        $before = $this->snapshot($listing);

        DB::transaction(function () use ($listing, $components, $method, $userId) {
            $listing->components()->delete();
            foreach ($components as $component) {
                MarketplaceListingComponent::create([
                    'marketplace_listing_id' => $listing->id,
                    'product_id' => $component['product_id'],
                    'quantity' => $component['quantity'],
                ]);
            }
            $listing->forceFill([
                'product_id' => null,
                'pack_quantity' => null,
                'match_method' => $method,
                'matched_at' => now(),
                'matched_by' => $userId,
                'ignored_at' => null,
                'ignored_by' => null,
                'ignore_reason' => null,
            ])->save();
        });

        AuditLog::record('marketplace_listing_linked', $listing, $before, $this->snapshot($listing->fresh()) + array_filter(['suggestion_type' => $suggestionType]));
    }

    public function unlink(MarketplaceListing $listing): void
    {
        $before = $this->snapshot($listing);

        DB::transaction(function () use ($listing) {
            $listing->components()->delete();
            $listing->forceFill([
                'product_id' => null,
                'pack_quantity' => null,
                'match_method' => null,
                'matched_at' => null,
                'matched_by' => null,
            ])->save();
        });

        AuditLog::record('marketplace_listing_unlinked', $listing, $before, $this->snapshot($listing->fresh()));
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(MarketplaceListing $listing): array
    {
        return [
            'seller_sku' => $listing->seller_sku,
            'product_id' => $listing->product_id,
            'pack_quantity' => $listing->pack_quantity,
            'match_method' => $listing->match_method,
            'components' => $listing->components()->orderBy('product_id')->get(['product_id', 'quantity'])
                ->map(fn ($c) => ['product_id' => $c->product_id, 'quantity' => $c->quantity])->all(),
        ];
    }
}
