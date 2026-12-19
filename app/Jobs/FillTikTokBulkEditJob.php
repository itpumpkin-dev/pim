<?php

namespace App\Jobs;

use App\Models\SalesPlatformShop;
use App\Services\TikTok\TikTokBulkEditFiller;
use App\Services\TikTok\TikTokClient;
use App\Services\TikTok\TikTokProductSyncService;
use RuntimeException;

/** TikTok Shop Seller Center's batch-edit files the user uploaded, filled by TikTokBulkEditFiller. */
class FillTikTokBulkEditJob extends FillBulkEditFilesJob
{
    protected function fill(SalesPlatformShop $shop, array $paths, callable $progress): array
    {
        $credentials = $shop->tiktokCredentials() ?? throw new RuntimeException("Shop '{$shop->name}' has no usable TikTok token.");
        $client = new TikTokClient($credentials);

        return (new TikTokBulkEditFiller($client, new TikTokProductSyncService($client), $shop))->fill($paths, $this->groups, $progress);
    }

    protected function platformName(): string
    {
        return 'TikTok';
    }

    protected function platformCode(): string
    {
        return 'tiktok';
    }

    protected function bundleName(SalesPlatformShop $shop): string
    {
        $code = preg_replace('/[^\w]+/', '', (string) $shop->code) ?: 'shop';

        return "tiktok_batch_edit_{$code}_".now('Asia/Bangkok')->format('YmdHis').'.zip';
    }
}
