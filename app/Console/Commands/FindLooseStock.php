<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Products whose stock is not a whole number of the smallest way they are sold (e.g. 146.5 crates of a product sold only
 * in crates), and the documents that caused it: stock that came in or went out in single items while the product is
 * sold in crates or packs. Usually a receipt or an opening stock line typed in crates while the product had no
 * variations yet, so it was counted as single bottles.
 *
 *   php artisan stock:loose                       every product
 *   php artisan stock:loose --product="RGB Fanta 50cl"
 */
class FindLooseStock extends Command
{
    protected $signature = 'stock:loose {--product= : Only this product (name or product code)} {--store= : Only this store id}';

    protected $description = 'Find stock that is not a whole number of crates/packs, and the documents that caused it';

    public function handle(): int
    {
        $products = DB::table('products')
            ->when($this->option('store'), fn ($q, $s) => $q->where('store_id', $s))
            ->when($this->option('product'), fn ($q, $v) => $q->where(fn ($w) => $w->where('name', $v)->orWhere('sku', $v)))
            ->get(['id', 'store_id', 'name', 'sku', 'sells_single']);
        $found = 0;

        foreach ($products as $p) {
            $units = DB::table('product_units as pu')->join('units as u', 'u.id', '=', 'pu.unit_id')->where('pu.product_id', $p->id)
                ->where('pu.is_active', true)->where('pu.is_group', false)->get(['pu.factor', 'pu.is_base', 'u.name']);
            // The smallest way it is sold: its single item when that is sold, else its smallest pack.
            $sold = $units->filter(fn ($u) => ! $u->is_base || $p->sells_single)->sortBy('factor')->first();
            $step = (int) ($sold->factor ?? 1);
            if ($step <= 1) {
                continue; // sold one at a time: any whole number is fine
            }

            $balances = DB::table('stock_balances as b')->join('warehouses as w', 'w.id', '=', 'b.warehouse_id')->where('b.product_id', $p->id)
                ->where('b.quantity', '!=', 0)->get(['b.warehouse_id', 'w.name as warehouse', 'b.status', 'b.quantity'])
                ->filter(fn ($b) => (int) $b->quantity % $step !== 0);
            if ($balances->isEmpty()) {
                continue;
            }
            $found++;

            $this->newLine();
            $this->info("{$p->name} ({$p->sku}) is sold in {$sold->name} of {$step}.");
            foreach ($balances as $b) {
                $this->line(sprintf('   %s, %s: %s %s + %d single item(s) left over', $b->warehouse, $b->status, number_format(intdiv((int) $b->quantity, $step)), $sold->name, (int) $b->quantity % $step));
            }

            $moves = DB::table('stock_movements')->where('product_id', $p->id)->whereIn('warehouse_id', $balances->pluck('warehouse_id'))
                ->orderBy('occurred_at')->get(['occurred_at', 'movement_type', 'reference', 'quantity', 'status'])
                ->filter(fn ($m) => (int) $m->quantity % $step !== 0);
            if ($moves->isEmpty()) {
                $this->line('   No single movement explains it; several together do. Check the product\'s History page.');
                continue;
            }
            $this->table(['When', 'What', 'Document', 'Condition', 'Single items', "= {$sold->name}s"], $moves->map(fn ($m) => [
                substr((string) $m->occurred_at, 0, 16), $m->movement_type, $m->reference ?? '–', $m->status, number_format((int) $m->quantity),
                rtrim(rtrim(number_format((int) $m->quantity / $step, 2), '0'), '.'),
            ])->all());
            foreach ($moves->pluck('reference')->filter()->unique() as $ref) {
                if (str_starts_with($ref, 'GRN-') || str_starts_with($ref, 'ADJ-')) {
                    $this->line("   If {$ref} was typed in {$sold->name}s: php artisan receipts:recount {$ref} --product=\"{$p->name}\" --unit=\"{$sold->name}\"");
                }
            }
        }

        $this->newLine();
        $this->info($found ? "{$found} product(s) have stock that is not a whole number of how they are sold." : 'Every product\'s stock is a whole number of how it is sold.');

        return self::SUCCESS;
    }
}
