<?php

namespace App\Jobs;

use App\Models\SalesPlatformShop;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaBulkEditFiller;
use App\Services\Lazada\LazadaClient;
use App\Services\Lazada\LazadaProductSyncService;
use RuntimeException;

/** Lazada Seller Center's bulk-edit files the user uploaded, filled by LazadaBulkEditFiller. */
class FillLazadaBulkEditJob extends FillBulkEditFilesJob
{
    protected function fill(SalesPlatformShop $shop, array $paths, callable $progress): array
    {
        $credentials = LazadaAccountResolver::forShop($shop) ?? throw new RuntimeException("Shop '{$shop->name}' has no usable Lazada token.");
        $client = new LazadaClient($credentials);

        return (new LazadaBulkEditFiller($client, new LazadaProductSyncService($client), $shop))->fill($paths, $this->groups, $progress);
    }

    protected function platformName(): string
    {
        return 'Lazada';
    }

    protected function platformCode(): string
    {
        return 'lazada';
    }

    protected function bundleName(SalesPlatformShop $shop): string
    {
        $seller = preg_replace('/\D/', '', (string) $shop->code) ?: 'shop';

        return "lazada_bulk_edit_{$seller}_".now('Asia/Bangkok')->format('YmdHis').'.zip';
    }
}
