<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Catalogue\Services\BundleStock;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Inventory\Support\StockStatus;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Sales\Models\Sale;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * When sales are removed straight from the database (e.g. emptying the sales table to clear test data) their lines,
 * payments, stock movements and journals stay behind, and the database can hand the same sale ids out again. New sales
 * then show the old lines and payments (on screen and on receipts), their stock is not taken off (the old movement is
 * taken for theirs), and voiding one puts the OLD lines' goods back on the shelf.
 *
 * This finds all of that. Run it without --fix to see what it would do; with --fix it:
 *  1. takes back stock that voiding a new sale wrongly put back for old lines,
 *  2. takes off the stock of new sales whose sale was mistaken for an old one,
 *  3. posts the journal of new sales whose journal was mistaken for an old one,
 *  4. removes the old lines and payments from under the new sales,
 *  5. moves the next sale id past every id still in use, so it cannot happen again.
 */
class RepairReusedSaleIds extends Command
{
    protected $signature = 'sales:repair-reused-ids {--fix : Make the changes (otherwise only report)} {--store= : Only this store id}';

    protected $description = 'Find and repair new sales that were given the ids of sales removed from the database';

    /** Rows saved this long before their sale was made belong to an older sale with the same id. */
    private const SLACK_SECONDS = 120;

    public function handle(StockService $stock, BundleStock $bundles, SalesPosting $posting): int
    {
        $fix = (bool) $this->option('fix');
        $store = $this->option('store') ? (int) $this->option('store') : null;
        $saleType = (new Sale)->getMorphClass();

        $sales = DB::table('sales')->when($store, fn ($q) => $q->where('store_id', $store))
            ->get(['id', 'store_id', 'branch_id', 'warehouse_id', 'number', 'status', 'created_at', 'created_by'])->keyBy('id');
        $madeAt = fn ($saleId) => isset($sales[$saleId]) && $sales[$saleId]->created_at ? strtotime($sales[$saleId]->created_at) - self::SLACK_SECONDS : null;
        $isOld = function ($saleId, $at) use ($madeAt, $sales) {
            if (! isset($sales[$saleId])) {
                return true; // its sale is gone altogether
            }
            $from = $madeAt($saleId);

            return $from !== null && $at !== null && strtotime($at) < $from;
        };

        // 1. Lines and payments filed under a sale that were saved before the sale was made.
        $oldLines = DB::table('sale_lines')->when($store, fn ($q) => $q->where('store_id', $store))->get(['id', 'sale_id', 'product_id', 'quantity', 'factor', 'line_total', 'created_at'])
            ->filter(fn ($l) => $isOld($l->sale_id, $l->created_at))->keyBy('id');
        $oldPayments = DB::table('sale_payments')->when($store, fn ($q) => $q->where('store_id', $store))->get(['id', 'sale_id', 'method', 'amount', 'created_at'])
            ->filter(fn ($p) => $isOld($p->sale_id, $p->created_at));
        $oldReturns = DB::table('sale_returns')->when($store, fn ($q) => $q->where('store_id', $store))->get(['id', 'sale_id', 'number', 'created_at'])
            ->filter(fn ($r) => $isOld($r->sale_id, $r->created_at));
        $affected = $oldLines->pluck('sale_id')->merge($oldPayments->pluck('sale_id'))->unique()->filter(fn ($id) => isset($sales[$id]))->values();

        // Only the old rows sitting under a sale that exists now show anywhere; the rest (whose sale is gone and whose id
        // has not been given out again) are left alone: moving the next sale id past them (step 5) keeps them out of the way.
        $shownLines = $oldLines->filter(fn ($l) => isset($sales[$l->sale_id]));
        $shownPayments = $oldPayments->filter(fn ($p) => isset($sales[$p->sale_id]));
        $this->info(sprintf('%d sale(s) carry lines or payments of a removed sale: %d line(s), %d payment(s). (%d line(s) and %d payment(s) of removed sales are left over in all; only these show.)%s',
            $affected->count(), $shownLines->count(), $shownPayments->count(), $oldLines->count(), $oldPayments->count(),
            $oldReturns->count() ? " Also {$oldReturns->count()} return(s) filed under reused ids (left as they are)." : ''));
        if ($affected->isNotEmpty()) {
            $this->table(['Sale', 'Status', 'Old lines', 'Old payments'], $affected->map(fn ($id) => [
                $sales[$id]->number, $sales[$id]->status, $oldLines->where('sale_id', $id)->count(), $oldPayments->where('sale_id', $id)->count(),
            ])->all());
        }

        // 2. Voids of new sales that put back the goods of old lines.
        $wrongVoids = DB::table('stock_movements')->when($store, fn ($q) => $q->where('store_id', $store))
            ->where('movement_type', 'sale_void')->where('idempotency_key', 'like', 'sale:%:line:%:void%')->get()
            ->filter(function ($m) use ($oldLines) {
                return preg_match('/^sale:(\d+):line:(\d+):void/', (string) $m->idempotency_key, $x) && isset($oldLines[(int) $x[2]])
                    && (int) $oldLines[(int) $x[2]]->sale_id === (int) $x[1];
            })
            ->filter(fn ($m) => ! $this->isOldMovement($m, $madeAt)); // only voids done after the new sale was made
        $this->info($wrongVoids->count().' stock movement(s) put goods back for old lines when a new sale was voided.');
        foreach ($wrongVoids->groupBy('product_id') as $productId => $rows) {
            $this->line(sprintf('   %s: %s put back wrongly', DB::table('products')->where('id', $productId)->value('name'), number_format($rows->sum('quantity'))));
        }

        // 3. New sales whose stock was never taken off: the old sale's movement (same key) was taken for theirs.
        $skipped = [];
        foreach ($sales as $sale) {
            if (str_starts_with((string) DB::table('sales')->where('id', $sale->id)->value('client_ref'), \App\Support\Imports\OrderImporter::REF)) {
                continue; // imported history never moved stock
            }
            $lines = DB::table('sale_lines')->where('sale_id', $sale->id)->orderBy('id')->get(['id', 'product_id', 'unit_id', 'quantity', 'factor'])
                ->reject(fn ($l) => isset($oldLines[$l->id]))->values();
            foreach ($lines as $i => $l) {
                $key = "sale:{$sale->id}:{$l->product_id}:{$l->unit_id}:{$i}";
                $found = DB::table('stock_movements')->where('store_id', $sale->store_id)->where(fn ($q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', "{$key}:c%"))->get();
                if ($found->isNotEmpty() && $found->every(fn ($m) => $this->isOldMovement($m, $madeAt, $sale->id))) {
                    $skipped[] = ['sale' => $sale, 'line' => $l, 'index' => $i];
                }
            }
        }
        $this->info(count($skipped).' line(s) of new sales never had their stock taken off.');

        // 4. New sales whose journal was never posted: the old sale's journal (same key) was taken for theirs.
        $unposted = $sales->filter(function ($sale) use ($madeAt) {
            if (DB::table('journal_entries')->where('store_id', $sale->store_id)->where('posting_key', "sale:{$sale->id}:{$sale->number}")->exists()) {
                return false;
            }
            $legacy = DB::table('journal_entries')->where('store_id', $sale->store_id)->where('posting_key', "sale:{$sale->id}")->first(['created_at']);

            return $legacy && $legacy->created_at && $madeAt($sale->id) !== null && strtotime($legacy->created_at) < $madeAt($sale->id);
        });
        $this->info($unposted->count().' new sale(s) never had their journal posted.');

        // 5. The next sale id must be past every id still referred to.
        $highest = max(
            (int) DB::table('sales')->max('id'), (int) DB::table('sale_lines')->max('sale_id'), (int) DB::table('sale_payments')->max('sale_id'),
            (int) DB::table('sale_returns')->max('sale_id'),
            (int) DB::table('stock_movements')->where('source_type', $saleType)->max('source_id'),
            (int) DB::table('journal_entries')->where('source_type', $saleType)->max('source_id'),
        );
        $this->info("Highest sale id in use anywhere: {$highest}.");

        if (! $fix) {
            $this->warn('Nothing changed. Run again with --fix to repair.');

            return self::SUCCESS;
        }

        $problems = [];

        // First of all, so the problem cannot grow while the rest runs.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE sales AUTO_INCREMENT = '.($highest + 1));
            $this->info('The next sale will get id '.($highest + 1).' or higher.');
        }

        foreach ($wrongVoids as $m) {
            if (DB::table('stock_movements')->where('store_id', $m->store_id)->where('idempotency_key', "repair:void:{$m->id}")->exists()) {
                continue; // taken back on an earlier run
            }
            $warehouse = Warehouse::withoutGlobalScopes()->find($m->warehouse_id);
            $have = (int) DB::table('stock_balances')->where(['warehouse_id' => $m->warehouse_id, 'product_id' => $m->product_id, 'status' => $m->status])->value('quantity');
            $take = min((int) $m->quantity, max(0, $have));
            if ($take < (int) $m->quantity) {
                $problems[] = sprintf('%s in %s: only %s of the %s wrongly put back is still there; count it.', DB::table('products')->where('id', $m->product_id)->value('name'), $warehouse?->name, $take, $m->quantity);
            }
            if ($take > 0) {
                $this->attempt($problems, fn () => $stock->move($warehouse, (int) $m->product_id, $m->status, -$take, 'adjustment', [
                    'reference' => $m->reference, 'note' => 'Repair: a void put back goods of an older sale with the same id',
                    'idempotency_key' => "repair:void:{$m->id}", 'allow_negative' => false,
                ]), "taking back void movement #{$m->id}");
            }
        }

        foreach ($skipped as $s) {
            $sale = Sale::withoutGlobalScopes()->find($s['sale']->id);
            $warehouse = Warehouse::withoutGlobalScopes()->find($sale->warehouse_id);
            $this->attempt($problems, fn () => $bundles->move($warehouse, (int) $s['line']->product_id, StockStatus::SALEABLE, -((int) $s['line']->quantity * (int) $s['line']->factor), 'sale', [
                'source' => $sale, 'reference' => $sale->number, 'note' => 'Repair: stock of this sale was never taken off', 'user_id' => $sale->created_by,
                'idempotency_key' => "sale:{$sale->id}:{$sale->number}:{$s['line']->product_id}:{$s['line']->unit_id}:{$s['index']}", 'allow_negative' => true,
            ], (int) $s['line']->unit_id), "taking off stock for {$sale->number}");
        }

        foreach ($unposted as $row) {
            $sale = Sale::withoutGlobalScopes()->find($row->id);
            $actor = User::find($sale->created_by) ?? User::where('store_id', $sale->store_id)->first();
            $this->attempt($problems, fn () => $posting->sale($sale, $actor), "posting the journal of {$sale->number}");
        }

        // Some old lines are named by returns of the removed sales (test returns), which would block removing them. Those
        // returns belong to sales that no longer exist, so the check is set aside for this one removal.
        $referenced = DB::table('sale_return_lines')->whereIn('sale_line_id', $shownLines->keys())->count();
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        try {
            if ($referenced && $mysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0');
            }
            DB::transaction(function () use ($shownLines, $shownPayments) {
                foreach ($shownLines->keys()->chunk(500) as $ids) {
                    DB::table('sale_lines')->whereIn('id', $ids)->delete();
                }
                foreach ($shownPayments->pluck('id')->chunk(500) as $ids) {
                    DB::table('sale_payments')->whereIn('id', $ids)->delete();
                }
            });
            $this->info("Removed {$shownLines->count()} old line(s) and {$shownPayments->count()} old payment(s) from under new sales.".($referenced ? " ({$referenced} of them were named by returns of removed sales.)" : ''));
        } catch (\Throwable $e) {
            $problems[] = 'Could not remove the old lines and payments: '.$e->getMessage();
        } finally {
            if ($referenced && $mysql) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        foreach ($problems as $p) {
            $this->warn($p);
        }
        $this->info('Done.'.($problems ? ' See the warnings above.' : ''));

        return self::SUCCESS;
    }

    /** A movement made before its sale (or, given a sale id, before that sale) belongs to an older sale with the same id. */
    private function isOldMovement(object $m, callable $madeAt, ?int $saleId = null): bool
    {
        $saleId ??= preg_match('/^sale:(\d+):/', (string) $m->idempotency_key, $x) ? (int) $x[1] : null;
        $from = $saleId ? $madeAt($saleId) : null;

        return $from !== null && $m->occurred_at && strtotime($m->occurred_at) < $from;
    }

    private function attempt(array &$problems, callable $fn, string $what): void
    {
        try {
            DB::transaction($fn);
        } catch (\Throwable $e) {
            $problems[] = "Could not finish {$what}: {$e->getMessage()}";
        }
    }
}
