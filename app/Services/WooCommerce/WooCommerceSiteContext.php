<?php

namespace App\Services\WooCommerce;

use App\Models\WooCommerceSite;

/**
 * Which WooCommerce site the per-site WooCommerce data (synced categories / brands / attributes and
 * attribute mappings — see BelongsToWooCommerceSite) is read and written for. Defaults to the primary
 * site; a request picks another with `?woo_site=` (SetWooCommerceSiteContext), a push runs inside
 * using() for its shop's site. Scoped binding: reset per request / queued job.
 */
class WooCommerceSiteContext
{
    private ?int $siteId = null;

    private ?int $primaryId = null;

    private bool $primaryResolved = false;

    public static function current(): self
    {
        return app(self::class);
    }

    /** The current site id (0 when no site exists, which matches no row). */
    public static function id(): int
    {
        return self::current()->siteId();
    }

    public static function site(): ?WooCommerceSite
    {
        $id = self::id();

        return $id ? WooCommerceSite::find($id) : null;
    }

    /** The current site, or an error a sync / mapping action can show as is. */
    public static function requireSite(): WooCommerceSite
    {
        return self::site() ?? throw new \RuntimeException('No WooCommerce site yet — add one on the WooCommerce Connection page.');
    }

    /**
     * For the site selector of the WooCommerce mapping pages.
     *
     * @return array{current: int, sites: list<array{id: int, name: string, url: string, is_primary: bool}>}
     */
    public static function selectorProps(): array
    {
        $primaryId = self::current()->primaryId();

        return [
            'current' => self::id(),
            'sites' => WooCommerceSite::orderByDesc('is_primary')->orderBy('name')->get(['id', 'name', 'url'])
                ->map(fn (WooCommerceSite $site) => ['id' => $site->id, 'name' => $site->name, 'url' => $site->url, 'is_primary' => $site->id === $primaryId])
                ->values()->all(),
        ];
    }

    public static function isPrimary(): bool
    {
        $context = self::current();

        return $context->siteId() === ($context->primaryId() ?? 0);
    }

    /** @template T @param callable(): T $callback @return T */
    public static function using(int $siteId, callable $callback): mixed
    {
        $context = self::current();
        $previous = $context->siteId;
        $context->siteId = $siteId;

        try {
            return $callback();
        } finally {
            $context->siteId = $previous;
        }
    }

    public function set(?int $siteId): void
    {
        $this->siteId = $siteId;
    }

    public function siteId(): int
    {
        return $this->siteId ?? $this->primaryId() ?? 0;
    }

    public function primaryId(): ?int
    {
        if (! $this->primaryResolved) {
            $this->primaryId = WooCommerceSite::primary()?->id;
            $this->primaryResolved = true;
        }

        return $this->primaryId;
    }

    /** Called when sites change (WooCommerceSite saved / deleted). */
    public function forgetPrimary(): void
    {
        $this->primaryResolved = false;
        $this->primaryId = null;
    }
}
