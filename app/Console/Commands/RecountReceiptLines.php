<?php

namespace App\Console\Commands;

use App\Modules\Accounting\Services\InventoryCosting;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Inventory\Support\StockStatus;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Procurement\Models\GoodsReceipt;
use App\Support\Qty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Corrects a posted goods receipt whose lines were counted in single items (e.g. bottles) when the numbers typed were
 * crates or packs. This happens when a product had no variations yet at the time of receiving: 377 crates went in as
 * 377 bottles at ₦6,000 a bottle.
 *
 * For each such line it adds the missing stock (accepted and damaged) so the numbers mean the variation instead, records
 * the line in that variation, and spreads the same cost over the real quantity. The money does not change (the receipt's
 * total and its journal stay as they are); only the quantity behind it is corrected.
 *
 *   php artisan receipts:recount GRN-000004                      (report: which lines, what would change)
 *   php artisan receipts:recount GRN-000004 --fix                (correct them, in each product's biggest variation)
 *   php artisan receipts:recount GRN-000004 --product="RGB Coke 50cl" --unit="Full crate" --fix
 */
class RecountReceiptLines extends Command
{
    protected $signature = 'receipts:recount {receipt : The receipt number, e.g. GRN-000004 (or a stock adjustment such as the opening stock, ADJ-000001)}
        {--product= : Only this product (name or product code)}
        {--unit= : The variation the numbers were really in (default: the product\'s biggest)}
        {--store= : The store id, when several stores use the same receipt number}
        {--fix : Make the changes (otherwise only report)}';

    protected $description = 'Correct a posted goods receipt that was counted in single items instead of crates or packs';

    public function handle(StockService $stock, InventoryCosting $costing): int
    {
        if (str_starts_with(strtoupper((string) $this->argument('receipt')), 'ADJ-')) {
            return $this->adjustment($stock, $costing);
        }
        $receipt = GoodsReceipt::withoutGlobalScopes()->where('number', $this->argument('receipt'))
            ->when($this->option('store'), fn ($q, $s) => $q->where('store_id', $s))->get();
        if ($receipt->count() !== 1) {
            $this->error($receipt->isEmpty() ? 'No receipt with that number.' : 'Several stores have a receipt with that number. Add --store=ID.');

            return self::FAILURE;
        }
        $receipt = $receipt->first();
        if ($receipt->status !== 'posted') {
            $this->error("{$receipt->number} is {$receipt->status}, not posted. Only posted receipts need this; a draft can simply be edited.");

            return self::FAILURE;
        }

        $lines = DB::table('goods_receipt_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->leftJoin('units as u', 'u.id', '=', 'l.unit_id')
            ->where('l.goods_receipt_id', $receipt->id)
            ->when($this->option('product'), fn ($q, $v) => $q->where(fn ($w) => $w->where('p.name', $v)->orWhere('p.sku', $v)))
            ->get(['l.*', 'p.name as product_name', 'p.tracks_expiry', 'u.name as unit_name']);
        if ($lines->isEmpty()) {
            $this->error('No lines on that receipt'.($this->option('product') ? ' for that product.' : '.'));

            return self::FAILURE;
        }

        $plan = [];
        foreach ($lines as $l) {
            $units = DB::table('product_units as pu')->join('units as u', 'u.id', '=', 'pu.unit_id')
                ->where('pu.product_id', $l->product_id)->where('pu.is_active', true)->where('pu.is_group', false)->where('pu.is_base', false)
                ->orderByDesc('pu.factor')->get(['pu.unit_id', 'pu.factor', 'u.name']);
            $to = $this->option('unit') ? $units->first(fn ($u) => mb_strtolower($u->name) === mb_strtolower($this->option('unit'))) : $units->first();

            if (! $this->option('product') && ! Qty::isPiece($l->unit_name)) {
                continue; // counted in a named variation or item; only name a product to change one of those
            }
            if (! $to) {
                $this->warn("{$l->product_name}: has no variation".($this->option('unit') ? " called \"{$this->option('unit')}\"" : '')." to count it in. Add its variations on the Products page first, then run this again.");
                continue;
            }
            if ((int) $to->factor <= (int) $l->factor) {
                $this->line("{$l->product_name}: already counted in {$to->name} or bigger. Nothing to do.");
                continue;
            }
            $plan[] = ['line' => $l, 'to' => $to, 'extra_ok' => (int) $l->accepted * ((int) $to->factor - (int) $l->factor), 'extra_dmg' => (int) $l->damaged * ((int) $to->factor - (int) $l->factor)];
        }

        if ($plan === []) {
            $this->info('Nothing to correct on '.$receipt->number.'.');

            return self::SUCCESS;
        }

        $this->table(['Product', 'Was counted in', 'Will be', 'Accepted', 'Damaged', 'Cost per unit', 'Stock added (single items)'], array_map(fn ($p) => [
            $p['line']->product_name, Qty::isPiece($p['line']->unit_name) ? 'single items' : $p['line']->unit_name, "{$p['to']->name} ({$p['to']->factor})",
            $p['line']->accepted, $p['line']->damaged, '₦'.number_format((float) $p['line']->unit_cost, 2), number_format($p['extra_ok'] + $p['extra_dmg']),
        ], $plan));

        foreach ($plan as $p) {
            $sold = (int) DB::table('stock_movements')->where('product_id', $p['line']->product_id)->where('warehouse_id', $receipt->warehouse_id)
                ->where('movement_type', 'sale')->where('occurred_at', '>=', $receipt->posted_at ?? $receipt->created_at)->sum('quantity');
            if ($sold !== 0) {
                $this->warn("{$p['line']->product_name} has been sold since this receipt; those sales were costed at the old (too high) cost per item. Stock is corrected either way.");
            }
        }

        if (! $this->option('fix')) {
            $this->warn('Nothing changed. Run again with --fix to correct these lines.');

            return self::SUCCESS;
        }

        $warehouse = Warehouse::withoutGlobalScopes()->findOrFail($receipt->warehouse_id);
        foreach ($plan as $p) {
            $l = $p['line'];
            $to = $p['to'];
            DB::transaction(function () use ($stock, $costing, $receipt, $warehouse, $l, $to, $p) {
                $perItem = round((float) $l->unit_cost / (int) $to->factor, 4);
                $meta = fn (string $part) => [
                    'source' => $receipt, 'reference' => $receipt->number, 'unit_cost' => $perItem,
                    'note' => "Correction: counted in single items, really {$to->name}s", 'idempotency_key' => "grn:{$receipt->id}:{$l->id}:{$part}:recount",
                ];
                if ($p['extra_ok'] > 0) {
                    $batch = $l->tracks_expiry && ! empty($l->expiry_date) ? [['batch_no' => $l->batch_no ?? null, 'expiry_date' => (string) $l->expiry_date, 'quantity' => $p['extra_ok']]] : [];
                    $stock->move($warehouse, (int) $l->product_id, StockStatus::SALEABLE, $p['extra_ok'], 'receipt', [...$meta('ok'), 'batches' => $batch]);
                }
                if ($p['extra_dmg'] > 0) {
                    $stock->move($warehouse, (int) $l->product_id, StockStatus::DAMAGED, $p['extra_dmg'], 'receipt', $meta('dmg'));
                }
                // The same money now covers the real quantity, so the cost per item falls to what it really was.
                $costing->add($receipt->store_id, (int) $l->product_id, $p['extra_ok'], 0);
                DB::table('stock_movements')->where('store_id', $receipt->store_id)
                    ->whereIn('idempotency_key', ["grn:{$receipt->id}:{$l->id}:ok", "grn:{$receipt->id}:{$l->id}:dmg"])->update(['unit_cost' => $perItem]);
                DB::table('goods_receipt_lines')->where('id', $l->id)->update(['unit_id' => $to->unit_id, 'factor' => $to->factor]);
            });
            $this->info("{$l->product_name}: now {$l->accepted} {$to->name} accepted".($l->damaged ? " and {$l->damaged} damaged" : '').'.');
        }

        $this->info('Done. The receipt total and its journal are unchanged.');

        return self::SUCCESS;
    }

    /**
     * The same for an approved stock adjustment (e.g. opening stock imported from Bumpa): lines that added stock in single
     * items when the numbers were crates or packs. The value stays; the quantity behind it is corrected.
     */
    private function adjustment(StockService $stock, InventoryCosting $costing): int
    {
        $adj = \App\Modules\Inventory\Models\StockAdjustment::withoutGlobalScopes()->where('number', $this->argument('receipt'))
            ->when($this->option('store'), fn ($q, $s) => $q->where('store_id', $s))->get();
        if ($adj->count() !== 1) {
            $this->error($adj->isEmpty() ? 'No adjustment with that number.' : 'Several stores have an adjustment with that number. Add --store=ID.');

            return self::FAILURE;
        }
        $adj = $adj->first();
        if ($adj->status !== 'approved' || $adj->kind === 'reclassify') {
            $this->error("{$adj->number} is {$adj->status}".($adj->kind === 'reclassify' ? ' (a move between conditions)' : '').'. Only approved adjustments that added stock can be recounted; a pending one can be edited instead.');

            return self::FAILURE;
        }
        if (! $this->option('product')) {
            $this->error('Name the product with --product="…": an adjustment can hold many products, and only you know which were typed in crates or packs.');

            return self::FAILURE;
        }

        $lines = DB::table('stock_adjustment_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('l.adjustment_id', $adj->id)->where('l.quantity', '>', 0)
            ->where(fn ($w) => $w->where('p.name', $this->option('product'))->orWhere('p.sku', $this->option('product')))
            ->get(['l.*', 'p.name as product_name']);
        if ($lines->isEmpty()) {
            $this->error('That product has no line on '.$adj->number.' that added stock.');

            return self::FAILURE;
        }

        $plan = [];
        foreach ($lines as $l) {
            $units = DB::table('product_units as pu')->join('units as u', 'u.id', '=', 'pu.unit_id')
                ->where('pu.product_id', $l->product_id)->where('pu.is_active', true)->where('pu.is_group', false)->where('pu.is_base', false)
                ->orderByDesc('pu.factor')->get(['pu.unit_id', 'pu.factor', 'u.name']);
            $to = $this->option('unit') ? $units->first(fn ($u) => mb_strtolower($u->name) === mb_strtolower($this->option('unit'))) : $units->first();
            if (! $to) {
                $this->warn("{$l->product_name}: has no variation".($this->option('unit') ? " called \"{$this->option('unit')}\"" : '').' to count it in. Add its variations first.');
                continue;
            }
            if (DB::table('stock_movements')->where('store_id', $adj->store_id)->where('idempotency_key', "adj:{$adj->id}:{$l->id}:move:recount")->exists()) {
                $this->line("{$l->product_name}: already corrected.");
                continue;
            }
            $plan[] = ['line' => $l, 'to' => $to, 'extra' => (int) $l->quantity * ((int) $to->factor - 1)];
        }
        if ($plan === []) {
            return self::SUCCESS;
        }

        $this->table(['Product', 'Line', 'Will be', 'Stock added (single items)'], array_map(fn ($p) => [
            $p['line']->product_name, number_format((int) $p['line']->quantity).' single items ('.$p['line']->status.')', number_format((int) $p['line']->quantity)." {$p['to']->name}", number_format($p['extra']),
        ], $plan));

        if (! $this->option('fix')) {
            $this->warn('Nothing changed. Run again with --fix to correct these lines.');

            return self::SUCCESS;
        }

        $warehouse = Warehouse::withoutGlobalScopes()->findOrFail($adj->warehouse_id);
        $type = $adj->reason === 'opening_balance' ? 'opening' : $adj->kind;
        foreach ($plan as $p) {
            $l = $p['line'];
            $f = (int) $p['to']->factor;
            DB::transaction(function () use ($stock, $costing, $adj, $warehouse, $type, $l, $f, $p) {
                $stock->move($warehouse, (int) $l->product_id, $l->status, $p['extra'], $type, [
                    'source' => $adj, 'reference' => $adj->number, 'note' => "Correction: counted in single items, really {$p['to']->name}s",
                    'idempotency_key' => "adj:{$adj->id}:{$l->id}:move:recount",
                ]);
                if ($l->status === StockStatus::SALEABLE) {
                    $costing->add($adj->store_id, (int) $l->product_id, $p['extra'], 0);
                }
                DB::table('stock_adjustment_lines')->where('id', $l->id)->update([
                    'quantity' => (int) $l->quantity * $f, 'unit_cost' => $l->unit_cost !== null ? round((float) $l->unit_cost / $f, 4) : null,
                ]);
            });
            $this->info("{$l->product_name}: now {$l->quantity} {$p['to']->name} on {$adj->number}.");
        }
        $this->info('Done. The value of the adjustment and its journal are unchanged.');

        return self::SUCCESS;
    }
}
