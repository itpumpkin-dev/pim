<?php

use App\Services\Marketplace\Listings\Details\MarketplaceListingDetailsSchedule;
use App\Services\Marketplace\Listings\MarketplaceListingSyncSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nightly marketplace listing sync (Product Matching) — time / on-off via
// config('services.marketplace_listing_sync'); see MarketplaceListingSyncSchedule.
MarketplaceListingSyncSchedule::register(Schedule::getFacadeRoot());

// Nightly listing DETAIL sync (category / brand / images / attributes), after the listing sync —
// config('services.marketplace_listing_details'); see MarketplaceListingDetailsSchedule.
MarketplaceListingDetailsSchedule::register(Schedule::getFacadeRoot());

// This app's own marketplace tokens (Shopee Access Token page) — refresh the
// ones about to expire; see RefreshMarketplaceTokensCommand.
Schedule::command('marketplace:refresh-tokens')->everyThirtyMinutes()->withoutOverlapping()->onOneServer();

// ตารางงานแผนก "CompleteOn": when each product's status in a grid became done — a worked-out
// status is only worked out when shown, so its moment is caught here; see WorkGridCompletions.
Schedule::command('work-grids:record-completions')->everyTenMinutes()->withoutOverlapping()->onOneServer();
