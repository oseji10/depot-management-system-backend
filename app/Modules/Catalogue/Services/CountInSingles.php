<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves a product to counting its stock in single items (e.g. bottles), so its variations can be any size: Four bottles
 * (4), Six bottles (6), Half crate (12), Full crate (24). Until now it was counted in its smallest variation (e.g. Four
 * bottles), which only allows variations that are whole numbers of it.
 *
 * Every quantity the system keeps for the product in that old counting unit is multiplied by its size (`$size`, e.g. 4),
 * and every cost per counting unit is divided by it, so nothing changes in value: 10 Four-bottles in stock become 40
 * bottles. The old smallest variation stays a variation (now of 4 bottles) with its prices and history. The single item
 * is the new hidden counting unit and is not sold on its own.
 */
class CountInSingles
{
    /** Base-unit quantities, by table: the columns to multiply, and those (costs per base unit) to divide. */
    private const QUANTITIES = [
        'stock_balances' => [['quantity'], []],
        'stock_movements' => [['quantity'], ['unit_cost']],
        'stock_batches' => [['quantity'], []],
        'product_costs' => [['quantity'], []],
        'stock_count_lines' => [['expected_quantity', 'counted_quantity', 'posted_variance'], []],
        'stock_adjustment_lines' => [['quantity'], ['unit_cost']],
        'stock_transfer_lines' => [['quantity'], []],
        'trip_lines' => [['issued', 'returned', 'damaged', 'shortage'], []],
        'trip_load_lines' => [['quantity'], []],
        'reorder_levels' => [['min_quantity'], []],
        // Documents keep what was bought or sold in its own variation, with how many counting units that was.
        'goods_receipt_lines' => [['factor'], []],
        'purchase_order_lines' => [['factor'], []],
        'sale_lines' => [['factor'], []],
        'sale_return_lines' => [['factor'], []],
        'proforma_lines' => [['factor'], []],
        'sales_targets' => [['factor', 'target_base'], []],
        'product_bundle_items' => [['base_quantity'], []],
        'product_units' => [['factor'], []],
    ];

    public function apply(Product $product, int $size, int $singleUnitId): void
    {
        DB::transaction(function () use ($product, $size, $singleUnitId) {
            $product = Product::withoutGlobalScopes()->lockForUpdate()->findOrFail($product->id);
            if ((int) $product->base_unit_id === $singleUnitId) {
                return; // already counted in single items
            }

            if ($size > 1) {
                foreach (self::QUANTITIES as $table => [$multiply, $divide]) {
                    if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'product_id')) {
                        continue;
                    }
                    $set = [];
                    foreach ($multiply as $col) {
                        if (Schema::hasColumn($table, $col)) {
                            $set[$col] = DB::raw("{$col} * {$size}");
                        }
                    }
                    foreach ($divide as $col) {
                        if (Schema::hasColumn($table, $col)) {
                            $set[$col] = DB::raw("{$col} / {$size}");
                        }
                    }
                    if ($set) {
                        DB::table($table)->where('product_id', $product->id)->update($set);
                    }
                }
                // Batches are linked to movements by batch, not product.
                if (Schema::hasTable('stock_movement_batches')) {
                    DB::table('stock_movement_batches')->whereIn('stock_batch_id', DB::table('stock_batches')->where('product_id', $product->id)->select('id'))
                        ->update(['quantity' => DB::raw("quantity * {$size}")]);
                }
                if ($product->units_per_case) {
                    $product->units_per_case = (int) $product->units_per_case * $size;
                }
            }

            // The old smallest variation becomes an ordinary variation; the single item becomes the hidden counting unit.
            ProductUnit::where('product_id', $product->id)->where('is_base', true)->update(['is_base' => false]);
            ProductUnit::updateOrCreate(
                ['product_id' => $product->id, 'unit_id' => $singleUnitId],
                ['store_id' => $product->store_id, 'factor' => 1, 'is_base' => true, 'is_active' => true, 'barcode' => null,
                    ...(Schema::hasColumn('product_units', 'quantity') ? ['quantity' => 1] : [])],
            );
            $product->base_unit_id = $singleUnitId;
            $product->sells_single = false;
            $product->save();
        });
    }
}
