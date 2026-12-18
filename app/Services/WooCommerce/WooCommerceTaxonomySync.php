<?php

namespace App\Services\WooCommerce;

use App\Models\WooCommerceAttribute;
use App\Models\WooCommerceBrand;
use App\Models\WooCommerceCategory;
use App\Models\WooCommerceSite;

/**
 * Refreshes one site's cached WooCommerce product categories / brands / global attributes
 * (read-only on WooCommerce). Rows are matched by (site, term id); our own `id` stays stable, so
 * mappings survive a re-sync. Terms deleted on the store are kept, as before.
 */
class WooCommerceTaxonomySync
{
    /** @return int categories synced */
    public function categories(WooCommerceSite $site): int
    {
        $client = WooCommerceClient::forSite($site);

        $raw = [];
        $page = 1;
        do {
            $fetched = $client->getCategories($page);
            foreach ($fetched as $node) {
                $parent = (int) ($node['parent'] ?? 0);
                $raw[] = [
                    'term_id' => (int) $node['id'],
                    'parent_term' => $parent > 0 ? $parent : null,
                    'name' => $node['name'],
                    'slug' => $node['slug'] ?? null,
                    'description' => $node['description'] ?? null,
                    'thumbnail_url' => $node['image']['src'] ?? null,
                ];
            }
            $page++;
        } while (count($fetched) === 100);

        $parentTerms = collect($raw)->pluck('parent_term')->filter()->unique()->flip();
        $now = now();
        $rows = array_map(fn ($row) => [
            'woocommerce_site_id' => $site->id,
            'term_id' => $row['term_id'],
            'name' => $row['name'],
            'slug' => $row['slug'],
            'description' => $row['description'],
            'thumbnail_url' => $row['thumbnail_url'],
            'is_leaf' => ! $parentTerms->has($row['term_id']),
            'created_at' => $now,
            'updated_at' => $now,
        ], $raw);

        foreach (array_chunk($rows, 500) as $chunk) {
            WooCommerceCategory::upsert($chunk, ['woocommerce_site_id', 'term_id'], ['name', 'slug', 'description', 'thumbnail_url', 'is_leaf', 'updated_at']);
        }

        // parent_id points at our own id, known only now
        $idByTerm = WooCommerceCategory::forSite($site->id)->pluck('id', 'term_id');
        foreach ($raw as $row) {
            WooCommerceCategory::forSite($site->id)->where('term_id', $row['term_id'])
                ->update(['parent_id' => $row['parent_term'] ? ($idByTerm[$row['parent_term']] ?? null) : null]);
        }

        return count($rows);
    }

    /** @return int brands synced */
    public function brands(WooCommerceSite $site): int
    {
        $client = WooCommerceClient::forSite($site);

        $rows = [];
        $now = now();
        $page = 1;
        do {
            $fetched = $client->getBrands($page);
            foreach ($fetched as $node) {
                $rows[] = ['woocommerce_site_id' => $site->id, 'term_id' => (int) $node['id'], 'name' => $node['name'], 'slug' => $node['slug'] ?? null, 'created_at' => $now, 'updated_at' => $now];
            }
            $page++;
        } while (count($fetched) === 100);

        foreach (array_chunk($rows, 500) as $chunk) {
            WooCommerceBrand::upsert($chunk, ['woocommerce_site_id', 'term_id'], ['name', 'slug', 'updated_at']);
        }

        return count($rows);
    }

    /** @return int attributes synced */
    public function attributes(WooCommerceSite $site): int
    {
        $client = WooCommerceClient::forSite($site);

        $rows = [];
        $now = now();
        $page = 1;
        do {
            $fetched = $client->getAttributes($page);
            foreach ($fetched as $node) {
                $rows[] = ['woocommerce_site_id' => $site->id, 'term_id' => (int) $node['id'], 'name' => $node['name'], 'slug' => $node['slug'] ?? null, 'type' => $node['type'] ?? null, 'created_at' => $now, 'updated_at' => $now];
            }
            $page++;
        } while (count($fetched) === 100);

        foreach (array_chunk($rows, 500) as $chunk) {
            WooCommerceAttribute::upsert($chunk, ['woocommerce_site_id', 'term_id'], ['name', 'slug', 'type', 'updated_at']);
        }
        WooCommerceAttribute::bumpListVersion();

        return count($rows);
    }
}
