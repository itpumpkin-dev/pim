<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\WorkGridView;
use Illuminate\Support\Facades\DB;

/**
 * ตารางงานแผนก › "CompleteOn": when each product's status in a grid became done
 * (work_grid_completions). A worked-out status is only worked out when shown, so record()
 * compares the products done now with those recorded — run every few minutes
 * (work-grids:record-completions), and for a product whose status is set by hand at once:
 *
 *  - newly done: set by hand as done — when it was set; the grid's first record ever
 *    (completions_synced_at null) — the product's last edit, the moment not being known;
 *    else now
 *  - no longer done: its row goes (done again later, a new date)
 *
 * An E-Commerce grid's status of a product sums up its listings on every shop (the "ALL"
 * grid's column narrows them to the user's shops; the date is the same for everyone).
 */
class WorkGridCompletions
{
    public function __construct(
        private readonly WorkGridService $grids,
        private readonly WorkGridListings $listings,
    ) {}

    /** record() of every grid but "ALL" */
    public function recordAll(): int
    {
        return WorkGridView::orderBy('id')->get()
            ->reject(fn (WorkGridView $v) => $v->isAll())
            ->sum(fn (WorkGridView $v) => $this->record($v));
    }

    /**
     * Brings the grid's records in line with the products done now: all of them, or only
     * $productIds. The number of rows added and removed.
     *
     * @param  list<int>|null  $productIds
     */
    public function record(WorkGridView $view, ?array $productIds = null): int
    {
        $done = $this->doneProductIds($view, $productIds);
        $recorded = DB::table('work_grid_completions')->where('work_grid_view_id', $view->id)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds === [] ? [0] : $productIds))
            ->pluck('product_id')->map(fn ($id) => (int) $id)->all();

        $gone = array_values(array_diff($recorded, $done));
        $new = array_values(array_diff($done, $recorded));
        $firstTime = $view->completions_synced_at === null;

        DB::transaction(function () use ($view, $gone, $new, $firstTime, $productIds) {
            foreach (array_chunk($gone, 1000) as $chunk) {
                DB::table('work_grid_completions')->where('work_grid_view_id', $view->id)->whereIn('product_id', $chunk)->delete();
            }
            foreach (array_chunk($new, 1000) as $chunk) {
                $at = $this->completedAt($view, $chunk, $firstTime);
                DB::table('work_grid_completions')->insertOrIgnore(array_map(fn (int $id) => [
                    'work_grid_view_id' => $view->id,
                    'product_id' => $id,
                    'completed_at' => $at[$id] ?? now(),
                ], $chunk));
            }
            // only a whole-grid record ends its first time: a product's own one doesn't see the others
            if ($firstTime && $productIds === null) {
                $view->forceFill(['completions_synced_at' => now()])->saveQuietly();
            }
        });

        return count($gone) + count($new);
    }

    /**
     * The grid's products done now, of $productIds when given.
     *
     * @param  list<int>|null  $productIds
     * @return list<int>
     */
    private function doneProductIds(WorkGridView $view, ?array $productIds): array
    {
        if ($view->is_ecommerce) {
            $done = array_keys(array_filter(
                $this->grids->ecommerceStatuses($view, $this->listings->completeListingIds(null)),
                fn (string $status) => $status === 'done',
            ));

            return array_values($productIds === null ? $done : array_intersect($done, $productIds));
        }

        $narrow = $productIds === null ? null : fn ($q) => $q->whereIn('p.id', $productIds === [] ? [0] : $productIds);

        return DB::query()->fromSub($this->grids->rows($view, '', $narrow), 'r')
            ->where('r.work_status', 'done')
            ->pluck('r.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The date of each newly done product: set by hand as done — when it was set; the grid's
     * first time — the product's last edit (the newer of its row's timestamp and its last
     * logged change, as the grid's "แก้ไขล่าสุดเมื่อ" column); else none (now).
     *
     * @param  list<int>  $productIds
     * @return array<int, string> product id => timestamp
     */
    private function completedAt(WorkGridView $view, array $productIds, bool $firstTime): array
    {
        $byHand = $view->is_ecommerce
            ? DB::table('work_grid_listing_statuses as s')->join('marketplace_listings as l', 'l.id', '=', 's.marketplace_listing_id')
                ->where('s.work_grid_view_id', $view->id)->where('s.status', 'done')->whereIn('l.product_id', $productIds)
                ->groupBy('l.product_id')->selectRaw('l.product_id, max(s.updated_at) as at')->pluck('at', 'product_id')
            : DB::table('work_grid_statuses')->where('work_grid_view_id', $view->id)->where('status', 'done')
                ->whereIn('product_id', $productIds)->pluck('updated_at', 'product_id');

        $lastEdit = ! $firstTime ? collect() : DB::table('products as p')->whereIn('p.id', $productIds)
            ->selectRaw('p.id, greatest(p.updated_at, (select max(al.created_at) from audit_logs as al'
                .' where al.auditable_type = ? and al.auditable_id = p.id)) as at', [Product::class])
            ->pluck('at', 'id');

        $out = [];
        foreach ($productIds as $id) {
            $at = $byHand[$id] ?? $lastEdit[$id] ?? null;
            if ($at !== null) {
                $out[$id] = (string) $at;
            }
        }

        return $out;
    }

    /**
     * Each grid's date of some products, for the "ALL" grid: by grid id, then product id.
     *
     * @param  list<int>  $viewIds
     * @param  list<int>  $productIds
     * @return array<int, array<int, string>>
     */
    public function datesFor(array $viewIds, array $productIds): array
    {
        if ($viewIds === [] || $productIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('work_grid_completions')->whereIn('work_grid_view_id', $viewIds)->whereIn('product_id', $productIds)
            ->get(['work_grid_view_id', 'product_id', 'completed_at']) as $row) {
            $out[(int) $row->work_grid_view_id][(int) $row->product_id] = (string) $row->completed_at;
        }

        return $out;
    }

    /** a grid's date of the product in $productId, as SQL (null: not done). Ids only go in. */
    public static function dateSql(WorkGridView $view, string $productId): string
    {
        return '(select c.completed_at from work_grid_completions as c where c.work_grid_view_id = '.((int) $view->id)
            ." and c.product_id = {$productId})";
    }

    /**
     * The date every one of $viewIds was done by — the latest of theirs — as SQL; null while one
     * isn't. Ids only go in.
     *
     * @param  list<int>  $viewIds
     */
    public static function allDateSql(array $viewIds, string $productId): string
    {
        $ids = implode(',', array_map('intval', $viewIds ?: [0]));

        return '(select case when count(*) = '.count($viewIds).' then max(c.completed_at) end from work_grid_completions as c'
            ." where c.product_id = {$productId} and c.work_grid_view_id in ({$ids}))";
    }
}
