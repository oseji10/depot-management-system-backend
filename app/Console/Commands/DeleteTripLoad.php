<?php

namespace App\Console\Commands;

use App\Modules\Catalogue\Models\Product;
use App\Modules\FieldSales\Models\TripLoad;
use App\Support\Qty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a van load that was only a test, as if it never happened: the load and its lines, its stock movements (out of
 * the warehouse, onto the van), the stock it put on the van, and what it added to the trip's "Loaded" figures.
 *
 * The warehouse it came from is NOT given the stock back by default: after testing, the warehouse stock was cleared, so
 * that stock is already gone from it. Add --restore-warehouse only if the warehouse still misses it.
 *
 * If the trip started with this load and nothing was sold before the next load, the trip's start time moves to that next
 * load, so "cash to hand in" (counted from the start of the trip) is not muddled by the test period.
 *
 *   php artisan trips:delete-load                 lists the loads of open trips (find the id)
 *   php artisan trips:delete-load 12              shows what would change
 *   php artisan trips:delete-load 12 --fix        does it
 */
class DeleteTripLoad extends Command
{
    protected $signature = 'trips:delete-load {load? : The load id (leave out to list loads)} {--fix : Make the changes (otherwise only report)} {--restore-warehouse : Also give the stock back to the warehouse it came from}';

    protected $description = 'Delete a test van load as if it never happened';

    public function handle(): int
    {
        if (! $this->argument('load')) {
            $rows = DB::table('trip_loads')->join('trips', 'trips.id', '=', 'trip_loads.trip_id')->leftJoin('users', 'users.id', '=', 'trips.rep_id')
                ->where('trips.status', 'open')->orderBy('trip_loads.id')
                ->get(['trip_loads.id', 'trips.number', 'users.name', 'trip_loads.kind', 'trip_loads.created_at']);
            $this->table(['Load id', 'Trip', 'Van salesman', 'Kind', 'When'], $rows->map(fn ($r) => [$r->id, $r->number, $r->name, $r->kind, $r->created_at])->all());
            $this->line('Run again with the load id, e.g. php artisan trips:delete-load '.($rows->first()->id ?? 12));

            return self::SUCCESS;
        }

        $load = TripLoad::withoutGlobalScopes()->with('lines')->find((int) $this->argument('load'));
        if (! $load) {
            $this->error('No load with that id.');

            return self::FAILURE;
        }
        if ($load->kind !== 'issue') {
            $this->error("Load {$load->id} is a \"{$load->kind}\", not stock loaded onto a van. Only loads onto a van can be deleted with this.");

            return self::FAILURE;
        }

        $trip = DB::table('trips')->find($load->trip_id);
        $fix = (bool) $this->option('fix');
        $restore = (bool) $this->option('restore-warehouse');
        $morph = $load->getMorphClass();
        $movements = DB::table('stock_movements')->where('source_type', $morph)->where('source_id', $load->id)->get();

        $this->info(sprintf('Load %d on trip %s (%s), %s, from warehouse %d:', $load->id, $trip->number, $trip->status, $load->created_at, $load->warehouse_id));
        if ($trip->status !== 'open') {
            $this->warn('This trip is already checked in. Deleting a load from a closed trip would leave its shortage and cash figures wrong; not done.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($load->lines as $line) {
            $p = Product::withoutGlobalScopes()->with('units.unit')->find($line->product_id);
            $onVan = (int) DB::table('stock_balances')->where('warehouse_id', $trip->van_warehouse_id)->where('product_id', $line->product_id)->where('status', 'saleable')->value('quantity');
            $tl = DB::table('trip_lines')->where('trip_id', $trip->id)->where('product_id', $line->product_id)->first();
            $rows[] = [$p?->name ?? "#{$line->product_id}", $p ? Qty::text($p, $line->quantity) : $line->quantity,
                $p ? Qty::text($p, (int) ($tl->issued ?? 0)).' → '.Qty::text($p, max(0, (int) ($tl->issued ?? 0) - $line->quantity)) : '',
                $p ? Qty::text($p, $onVan).' → '.Qty::text($p, max(0, $onVan - $line->quantity)) : $onVan];
        }
        $this->table(['Product', 'Loaded by this load', 'Trip "Loaded"', 'Stock on the van'], $rows);
        $this->line(count($movements).' stock movement(s) of this load will be removed. The warehouse '.($restore ? 'WILL' : 'will NOT').' get the stock back.');

        // Does the trip's start move to the next load?
        $next = DB::table('trip_loads')->where('trip_id', $trip->id)->where('kind', 'issue')->where('id', '!=', $load->id)->orderBy('created_at')->first();
        $firstLoad = DB::table('trip_loads')->where('trip_id', $trip->id)->where('kind', 'issue')->orderBy('created_at')->value('id') === $load->id;
        $before = $next ? DB::table('sales')->where('trip_id', $trip->id)->where('sold_at', '<', $next->created_at)->count() : 0;
        $moveStart = $firstLoad && $next && $before === 0;
        if ($moveStart) {
            $this->line("The trip's start moves from {$trip->opened_at} to {$next->created_at} (the first real load).");
        } elseif ($firstLoad && $before > 0) {
            $this->warn("{$before} sale(s) on this trip were made before the next load. The trip's start is left as it is; void those if they were tests too.");
        }

        if (! $fix) {
            $this->line('Nothing changed. Add --fix to do it.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($load, $trip, $movements, $restore, $moveStart, $next) {
            foreach ($load->lines as $line) {
                $qty = (int) $line->quantity;
                $p = Product::withoutGlobalScopes()->find($line->product_id);

                // Off the van, but never below what the rest of the trip still has on it: if the test stock was already
                // cleared away, only the real loads' stock is left there and it must stay.
                $tlNow = DB::table('trip_lines')->where('trip_id', $trip->id)->where('product_id', $line->product_id)->first();
                $soldNow = (int) DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.trip_id', $trip->id)
                    ->where('sales.status', 'completed')->where('sale_lines.product_id', $line->product_id)->sum(DB::raw('sale_lines.quantity * sale_lines.factor'));
                $keep = $tlNow ? max(0, (int) $tlNow->issued - $qty - $soldNow - (int) $tlNow->returned - (int) $tlNow->damaged - (int) $tlNow->shortage) : 0;
                $onVan = (int) DB::table('stock_balances')->where('warehouse_id', $trip->van_warehouse_id)->where('product_id', $line->product_id)->where('status', 'saleable')->value('quantity');
                $target = max($onVan - $qty, min($onVan, $keep));
                $this->add($trip->van_warehouse_id, $line->product_id, $target - $onVan);
                if ($restore) {
                    $this->add($load->warehouse_id, $line->product_id, $qty);
                }

                // Expiry-tracked products: take the quantity off the van's batches this load filled.
                if ($p?->tracks_expiry) {
                    $in = $movements->where('warehouse_id', $trip->van_warehouse_id)->where('product_id', $line->product_id)->pluck('id');
                    foreach (DB::table('stock_movement_batches')->whereIn('stock_movement_id', $in)->get() as $b) {
                        $have = (int) DB::table('stock_batches')->where('id', $b->stock_batch_id)->value('quantity');
                        DB::table('stock_batches')->where('id', $b->stock_batch_id)->update(['quantity' => max(0, $have - abs((int) $b->quantity))]);
                    }
                }

                // The trip's "Loaded" figure. A product with nothing else on the trip (no other load, no sale) drops off it.
                $tl = DB::table('trip_lines')->where('trip_id', $trip->id)->where('product_id', $line->product_id)->first();
                if ($tl) {
                    $issued = max(0, (int) $tl->issued - $qty);
                    $sold = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.trip_id', $trip->id)->where('sale_lines.product_id', $line->product_id)->exists();
                    if ($issued === 0 && ! $sold && ! $tl->returned && ! $tl->damaged && ! $tl->shortage) {
                        DB::table('trip_lines')->where('id', $tl->id)->delete();
                    } else {
                        DB::table('trip_lines')->where('id', $tl->id)->update(['issued' => $issued, 'updated_at' => now()]);
                    }
                }
            }

            DB::table('stock_movements')->whereIn('id', $movements->pluck('id'))->delete(); // their batch links go with them
            DB::table('trip_load_lines')->where('trip_load_id', $load->id)->delete();
            DB::table('trip_loads')->where('id', $load->id)->delete();

            if ($moveStart) {
                DB::table('trips')->where('id', $trip->id)->update(['opened_at' => $next->created_at, 'updated_at' => now()]);
            }
        });

        $this->info("Load {$load->id} deleted. Open the trip again to check the figures.");

        return self::SUCCESS;
    }

    /** Changes a warehouse's saleable stock of a product by $by. */
    private function add(int $warehouseId, int $productId, int $by, bool $floorAtZero = false): void
    {
        $row = DB::table('stock_balances')->where('warehouse_id', $warehouseId)->where('product_id', $productId)->where('status', 'saleable')->first();
        if (! $row) {
            return;
        }
        $new = (int) $row->quantity + $by;
        DB::table('stock_balances')->where('id', $row->id)->update(['quantity' => $floorAtZero ? max(0, $new) : $new, 'updated_at' => now()]);
    }
}
