<?php

namespace App\Console\Commands;

use App\Models\MarketplaceToken;
use App\Services\AppNotifier;
use App\Services\Lazada\LazadaAuthService;
use App\Services\Shopee\ShopeeAuthService;
use App\Services\TikTok\TikTokAuthService;
use Illuminate\Console\Command;

/**
 * Keeps this app's own marketplace tokens alive (scheduled every 30 min):
 *  - access token about to expire → refresh (Shopee: 4 h life, refreshed
 *    within the last hour, the refresh token rotates and gets a fresh 30
 *    days; Lazada / TikTok: days-long life, refreshed within the last day)
 *  - refresh token already past its 30 days → expired, needs re-connecting
 *  - seller authorisation ending within 14 days → one bell reminder
 * Failures mark the row refresh_failed and notify whoever connected it
 * (once per failure streak, not every run).
 */
class RefreshMarketplaceTokensCommand extends Command
{
    protected $signature = 'marketplace:refresh-tokens {--force : refresh every active token now}';

    protected $description = 'Refresh marketplace access tokens that are about to expire';

    /** platform → how long before access-token expiry to refresh */
    private const REFRESH_WINDOW_MINUTES = ['shopee' => 60, 'lazada' => 24 * 60, 'tiktok' => 24 * 60];

    private const LABELS = ['shopee' => 'Shopee', 'lazada' => 'Lazada', 'tiktok' => 'TikTok'];

    public function handle(ShopeeAuthService $shopee, LazadaAuthService $lazada, TikTokAuthService $tiktok): int
    {
        $services = ['shopee' => $shopee, 'lazada' => $lazada, 'tiktok' => $tiktok];
        $tokens = MarketplaceToken::with('app')
            ->whereIn('platform', array_keys($services))
            ->where('status', '!=', MarketplaceToken::STATUS_EXPIRED)
            ->get();

        $refreshed = 0;
        $failed = 0;
        foreach ($tokens as $token) {
            if ($token->refresh_token_expires_at && $token->refresh_token_expires_at->isPast()) {
                $token->update(['status' => MarketplaceToken::STATUS_EXPIRED, 'last_error' => 'Refresh token expired — connect the shop again.']);
                $this->notify($token, __(':platform connection expired', ['platform' => self::LABELS[$token->platform]]), __('Shop :shop must be connected again.', ['shop' => $this->label($token)]), 'failed');

                continue;
            }

            $due = $this->option('force')
                || $token->status === MarketplaceToken::STATUS_REFRESH_FAILED
                || ! $token->access_token_expires_at
                || $token->access_token_expires_at->lt(now()->addMinutes(self::REFRESH_WINDOW_MINUTES[$token->platform]));

            if ($due) {
                $wasFailing = $token->status === MarketplaceToken::STATUS_REFRESH_FAILED;
                try {
                    $services[$token->platform]->refresh($token);
                    $refreshed++;
                } catch (\Throwable $e) {
                    $failed++;
                    $token->update(['status' => MarketplaceToken::STATUS_REFRESH_FAILED, 'last_error' => $e->getMessage()]);
                    if (! $wasFailing) {
                        $this->notify($token, __(':platform token refresh failed', ['platform' => self::LABELS[$token->platform]]), $this->label($token).': '.$e->getMessage(), 'failed');
                    }
                    $this->warn("{$token->shop_id}: {$e->getMessage()}");
                }
            }

            if ($token->authorization_expires_at && $token->authorization_expires_at->lt(now()->addDays(14)) && ! $token->expiry_notified_at) {
                $this->notify($token, __(':platform authorisation ending soon', ['platform' => self::LABELS[$token->platform]]), __('Shop :shop: authorisation ends :date — connect the shop again before then.', [
                    'shop' => $this->label($token),
                    'date' => $token->authorization_expires_at->toDateString(),
                ]), 'warning');
                $token->update(['expiry_notified_at' => now()]);
            }
        }

        $this->info("Refreshed {$refreshed}, failed {$failed}.");

        return self::SUCCESS;
    }

    private function label(MarketplaceToken $token): string
    {
        return $token->shop_name ? "{$token->shop_name} ({$token->shop_id})" : $token->shop_id;
    }

    private function notify(MarketplaceToken $token, string $title, string $body, string $status): void
    {
        AppNotifier::notify($token->connected_by, $title, $body, $status, '/catalog/marketplace-connections/'.$token->platform);
    }
}
