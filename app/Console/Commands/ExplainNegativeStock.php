<?php

namespace App\Console\Commands;

use App\Modules\Catalogue\Models\Product;
use App\Support\Qty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Says why a warehouse or van is showing below zero, and which documents put it there.
 *
 * A negative balance is never the figure itself going wrong: it is goods leaving that were never recorded as
 * arriving. "There is plenty of that product in stock" is about the main warehouse; the van is a separate place in
 * the books, and it can only be short of what was issued to it. This walks each negative balance back through its
 * own movements and names the sale, transfer or adjustment behind each one, so the discrepancy can be settled
 * against a document rather than argued about.
 *
 *   php artisan stock:why-negative
 *   php artisan stock:why-negative --warehouse=12
 */
class ExplainNegativeStock extends Command
{
    protected $signature = 'stock:why-negative
        {--warehouse= : Only this warehouse or van}
        {--moves=8 : How many recent movements to show for each}';

    protected $description = 'Explain every stock balance that is below zero';

    public function handle(): int
    {
        $negatives = DB::table('stock_balances')
            ->join('warehouses', 'warehouses.id', '=', 'stock_balances.warehouse_id')
            ->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->where('stock_balances.quantity', '<', 0)
            ->when($this->option('warehouse'), fn ($q, $id) => $q->where('warehouses.id', (int) $id))
            ->orderBy('warehouses.name')->orderBy('products.name')
            ->get([
                'stock_balances.warehouse_id', 'stock_balances.product_id', 'stock_balances.quantity',
                'stock_balances.status', 'warehouses.name as warehouse', 'warehouses.type', 'products.name as product',
            ]);

        if ($negatives->isEmpty()) {
            $this->info('Nothing is below zero.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line("<options=bold>{$negatives->count()} balance(s) below zero</>");
        $this->line('A van can only be short of what was issued to it, however much is in the main warehouse.');

        foreach ($negatives as $n) {
            $this->explain($n);
        }

        $this->newLine();
        $this->line('To settle one: either void the document that should not have gone through, or raise a stock');
        $this->line('adjustment on that van for the difference once you have established what really happened.');

        return self::SUCCESS;
    }

    private function explain(object $n): void
    {
        $product = Product::withoutGlobalScopes()->find($n->product_id);
        $short = $product ? Qty::variations($product, abs((int) $n->quantity)) : abs((int) $n->quantity);

        $this->newLine();
        $this->line("<options=bold>{$n->warehouse}</>".($n->type === 'van' ? '  (a van)' : ''));
        $this->line("  {$n->product} — short by {$short}".($n->status === 'saleable' ? '' : " ({$n->status})"));

        $moves = DB::table('stock_movements')
            ->where('warehouse_id', $n->warehouse_id)->where('product_id', $n->product_id)->where('status', $n->status)
            ->orderByDesc('id')->limit((int) $this->option('moves'))->get();

        if ($moves->isEmpty()) {
            $this->line('      no movements recorded at all — the balance was set some other way');

            return;
        }

        // Walked newest first, with the balance rolled back as we go, so it is plain where it crossed zero.
        $running = (int) $n->quantity;

        foreach ($moves as $m) {
            $qty = (int) $m->quantity;
            $text = $product ? Qty::variations($product, abs($qty)) : (string) abs($qty);
            $when = substr((string) ($m->occurred_at ?? $m->created_at), 0, 16);
            $who = $m->user_id ? DB::table('users')->where('id', $m->user_id)->value('name') : null;

            $this->line(sprintf('      %s  %s %-26s  %s  →  balance %s%s',
                $when,
                $qty < 0 ? '<fg=red>out</>' : '<fg=green>in </>',
                $text,
                str_pad((string) ($m->reference ?: $m->movement_type), 16),
                $this->asText($product, $running),
                $who ? "   ({$who})" : ''));

            $running -= $qty;
        }

        $this->line('      ...before these it stood at '.$this->asText($product, $running));
    }

    private function asText(?Product $product, int $qty): string
    {
        if ($qty === 0) {
            return '0';
        }

        $text = $product ? Qty::variations($product, abs($qty)) : (string) abs($qty);

        return ($qty < 0 ? '-' : '').$text;
    }
}
