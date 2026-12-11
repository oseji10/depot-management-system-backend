<?php

namespace App\Console\Commands;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Warehouse;
use App\Support\Qty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lines a van's stock up with its open trip: where the van holds less than the trip says is still on it (loaded, less
 * sold, returned, damaged), the missing stock is put back on the van with a correction movement, so the van salesman can
 * sell it and check in. It never takes stock away.
 *
 *   php artisan trips:fix-van-stock 5          shows what is out of line on trip 5 (the id in the trip's web address)
 *   php artisan trips:fix-van-stock 5 --fix    puts it right
 */
class FixVanStock extends Command
{
    protected $signature = 'trips:fix-van-stock {trip : The trip id (trips/view/?id=…)} {--fix : Make the changes (otherwise only report)}';

    protected $description = "Put back van stock that an open trip says is still on the van";

    public function handle(StockService $stock): int
    {
        $trip = DB::table('trips')->find((int) $this->argument('trip'));
        if (! $trip || $trip->status !== 'open') {
            $this->error('No open trip with that id.');

            return self::FAILURE;
        }

        $sold = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.trip_id', $trip->id)->where('sales.status', 'completed')
            ->groupBy('sale_lines.product_id')->selectRaw('sale_lines.product_id, SUM(sale_lines.quantity * sale_lines.factor) AS units')->pluck('units', 'product_id');
        $rows = [];
        $short = [];
        foreach (DB::table('trip_lines')->where('trip_id', $trip->id)->get() as $l) {
            $withRep = max(0, (int) $l->issued - (int) ($sold[$l->product_id] ?? 0) - (int) $l->returned - (int) $l->damaged - (int) $l->shortage);
            $onVan = (int) DB::table('stock_balances')->where('warehouse_id', $trip->van_warehouse_id)->where('product_id', $l->product_id)->where('status', 'saleable')->value('quantity');
            if ($onVan >= $withRep) {
                continue;
            }
            $p = Product::withoutGlobalScopes()->with('units.unit')->find($l->product_id);
            $rows[] = [$p?->name, Qty::text($p, $withRep), Qty::text($p, $onVan), Qty::text($p, $withRep - $onVan)];
            $short[$l->product_id] = $withRep - $onVan;
        }

        if (! $rows) {
            $this->info("Trip {$trip->number}: the van holds everything the trip says is on it. Nothing to do.");

            return self::SUCCESS;
        }
        $this->table(['Product', 'Trip says on the van', 'Van holds', 'To put back'], $rows);
        if (! $this->option('fix')) {
            $this->line('Nothing changed. Add --fix to put it back.');

            return self::SUCCESS;
        }

        $van = Warehouse::withoutGlobalScopes()->findOrFail($trip->van_warehouse_id);
        DB::transaction(function () use ($short, $van, $trip, $stock) {
            foreach ($short as $productId => $qty) {
                $stock->move($van, $productId, 'saleable', $qty, 'adjustment', [
                    'reference' => $trip->number, 'note' => 'Correction: van stock lined up with the trip (after deleting a test load)',
                    'idempotency_key' => "vanfix:{$trip->id}:{$productId}:".now()->format('YmdHis'),
                ]);
            }
        });
        $this->info('Done. The van now holds what the trip says; check in again.');

        return self::SUCCESS;
    }
}
