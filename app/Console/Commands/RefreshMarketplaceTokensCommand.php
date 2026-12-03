<?php

namespace App\Console\Commands;

use App\Models\MarketplaceToken;
use App\Services\AppNotifier;
use App\Services\Shopee\ShopeeAuthService;
use Illuminate\Console\Command;

/**
 * Keeps this app's own marketplace tokens alive (scheduled every 30 min):
 *  - access token expiring within the next hour → refresh (Shopee: 4 h life;
 *    the refresh token rotates and gets a fresh 30 days each time)
 *  - refresh token already past its 30 days → expired, needs re-connecting
 *  - seller authorisation ending within 14 days → one bell reminder
 * Failures mark the row refresh_failed and notify whoever connected it
 * (once per failure streak, not every run).
 */
class RefreshMarketplaceTokensCommand extends Command
{
    protected $signature = 'marketplace:refresh-tokens {--force : refresh every active token now}';

    protected $description = 'Refresh marketplace access tokens that are about to expire';

    public function handle(ShopeeAuthService $shopee): int
    {
        $tokens = MarketplaceToken::with('app')
            ->where('platform', 'shopee')
            ->where('status', '!=', MarketplaceToken::STATUS_EXPIRED)
            ->get();

        $refreshed = 0;
        $failed = 0;
        foreach ($tokens as $token) {
            if ($token->refresh_token_expires_at && $token->refresh_token_expires_at->isPast()) {
                $token->update(['status' => MarketplaceToken::STATUS_EXPIRED, 'last_error' => 'Refresh token expired — connect the shop again.']);
                $this->notify($token, __('Shopee connection expired'), __('Shop :shop must be connected again.', ['shop' => $this->label($token)]), 'failed');

                continue;
            }

            $due = $this->option('force')
                || $token->status === MarketplaceToken::STATUS_REFRESH_FAILED
                || ! $token->access_token_expires_at
                || $token->access_token_expires_at->lt(now()->addHour());

            if ($due) {
                $wasFailing = $token->status === MarketplaceToken::STATUS_REFRESH_FAILED;
                try {
                    $shopee->refresh($token);
                    $refreshed++;
                } catch (\Throwable $e) {
                    $failed++;
                    $token->update(['status' => MarketplaceToken::STATUS_REFRESH_FAILED, 'last_error' => $e->getMessage()]);
                    if (! $wasFailing) {
                        $this->notify($token, __('Shopee token refresh failed'), $this->label($token).': '.$e->getMessage(), 'failed');
                    }
                    $this->warn("{$token->shop_id}: {$e->getMessage()}");
                }
            }

            if ($token->authorization_expires_at && $token->authorization_expires_at->lt(now()->addDays(14)) && ! $token->expiry_notified_at) {
                $this->notify($token, __('Shopee authorisation ending soon'), __('Shop :shop: authorisation ends :date — connect the shop again before then.', [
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
        AppNotifier::notify($token->connected_by, $title, $body, $status, '/catalog/marketplace-connections/shopee');
    }
}
