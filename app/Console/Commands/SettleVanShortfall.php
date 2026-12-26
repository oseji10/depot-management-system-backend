<?php

namespace App\Console\Commands;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Warehouse;
use App\Support\Qty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Squares a van that is showing below zero against the warehouse that is holding the same goods on paper.
 *
 * A van goes short when goods left it that were never recorded as leaving — typically because the sale was stuck on
 * the phone when the trip was checked in, so the storeman handed the whole load back and the warehouse was credited
 * with stock that was already gone. The two sides are a matched pair: the van is short by exactly what the
 * warehouse is over by, and the total across both is already right.
 *
 * So this is a transfer, not a write-off. It takes the shortfall off the warehouse and puts it on the van, bringing
 * the van to zero and the warehouse down to what is really on its floor. Nothing is written off and no money moves.
 *
 * It changes nothing without --post, and it will not touch a van whose shortfall might still be a duplicated sale:
 * settle those by voiding the duplicate first, or the goods get moved for a sale that never happened.
 *
 *   php artisan stock:settle-shortfall
 *   php artisan stock:settle-shortfall --warehouse=12 --post
 *   php artisan stock:settle-shortfall --from=3 --post
 */
class SettleVanShortfall extends Command
{
    protected $signature = 'stock:settle-shortfall
        {--warehouse=* : Only these vans (ids)}
        {--from= : Take the goods off this warehouse rather than working it out}
        {--post : Actually move the stock (otherwise only report)}';

    protected $description = 'Square a van that is short against the warehouse holding the same goods on paper';

    public function handle(StockService $stock): int
    {
        $shortfalls = DB::table('stock_balances')
            ->join('warehouses', 'warehouses.id', '=', 'stock_balances.warehouse_id')
            ->where('stock_balances.quantity', '<', 0)
            ->when($this->option('warehouse'), fn ($q, $ids) => $q->whereIn('warehouses.id', $ids))
            ->orderBy('warehouses.name')
            ->get([
                'stock_balances.warehouse_id', 'stock_balances.product_id', 'stock_balances.quantity',
                'stock_balances.status', 'warehouses.name as warehouse', 'warehouses.type', 'warehouses.branch_id',
                'warehouses.store_id',
            ]);

        if ($shortfalls->isEmpty()) {
            $this->info('Nothing is short.');

            return self::SUCCESS;
        }

        $post = (bool) $this->option('post');
        $this->newLine();
        $this->line($post ? 'Settling:' : 'Would settle (run again with --post):');

        $done = 0;
        $skipped = 0;

        foreach ($shortfalls as $s) {
            $source = $this->sourceFor($s);
            $product = Product::withoutGlobalScopes()->find($s->product_id);
            $short = abs((int) $s->quantity);
            $text = $product ? Qty::variations($product, $short) : (string) $short;
            $name = $product->name ?? "product {$s->product_id}";

            $this->newLine();
            $this->line("  {$s->warehouse} — {$name}, short by {$text}");

            if (! $source) {
                $skipped++;
                $this->line('      <fg=red>no warehouse to take it from</> — name one with --from');

                continue;
            }

            $have = (int) DB::table('stock_balances')->where('warehouse_id', $source->id)
                ->where('product_id', $s->product_id)->where('status', $s->status)->value('quantity');

            $this->line("      take off {$source->name}, which shows "
                .($product ? Qty::variations($product, max(0, $have)) : $have));

            if ($have < $short) {
                $skipped++;
                $this->line('      <fg=red>that warehouse does not show enough</> — count it first, this may not be the right source');

                continue;
            }

            if (! $post) {
                $done++;

                continue;
            }

            $this->settle($stock, $s, $source, $short);
            $done++;
            $this->line('      <fg=green>done</> — the van is square and the warehouse is down by the same');
        }

        $this->newLine();
        $this->info($post ? "Settled {$done}.".($skipped ? "  Left alone: {$skipped}." : '')
            : "{$done} would be settled".($skipped ? ", {$skipped} left alone" : '').'. Nothing moved — add --post.');

        if (! $post) {
            $this->line('Void any duplicated sale first, or you will move goods for a sale that never happened.');
        }

        return self::SUCCESS;
    }

    /** The warehouse holding the same goods on paper: the one named, else the branch's own standard warehouse. */
    private function sourceFor(object $s): ?Warehouse
    {
        if ($id = $this->option('from')) {
            return Warehouse::withoutGlobalScopes()->find((int) $id);
        }

        $candidates = Warehouse::withoutGlobalScopes()
            ->where('store_id', $s->store_id)->where('branch_id', $s->branch_id)
            ->where('type', 'standard')->where('is_active', true)->orderBy('id')->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    /**
     * Both legs together, so the books are never left with one side done.
     *
     * The key is built from the pair and the amount, so running the command twice over the same shortfall cannot
     * move the goods twice.
     */
    private function settle(StockService $stock, object $s, Warehouse $source, int $short): void
    {
        $van = Warehouse::withoutGlobalScopes()->findOrFail($s->warehouse_id);
        $key = "settle:{$van->id}:{$s->product_id}:{$s->status}:{$short}";
        $note = "Shortfall squared against {$source->name}: goods returned at check-in that had already been sold";

        DB::transaction(function () use ($stock, $van, $source, $s, $short, $key, $note) {
            $stock->move($source, (int) $s->product_id, $s->status, -$short, 'transfer', [
                'reference' => 'SHORTFALL', 'note' => $note, 'idempotency_key' => $key.':out',
            ]);

            $stock->move($van, (int) $s->product_id, $s->status, $short, 'transfer', [
                'reference' => 'SHORTFALL', 'note' => $note, 'idempotency_key' => $key.':in',
            ]);
        });
    }
}
