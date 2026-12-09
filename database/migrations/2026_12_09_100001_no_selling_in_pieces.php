<?php

use App\Support\Qty;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nothing is sold in pieces. A Regular product whose single item is a piece (Pcs) but which has a pack it was bought
 * in (e.g. Big of 24) is sold in that pack from now on: the pack is switched on, the pieces stay only as the hidden
 * count, and a price set on the pieces moves to the pack (it was always the pack's price). Stock is not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $products = DB::table('products')->where('is_bundle', false)->where('sells_variations', false)->where('sells_group', false)->get(['id']);
        foreach ($products as $p) {
            $units = DB::table('product_units')->leftJoin('units', 'units.id', '=', 'product_units.unit_id')
                ->where('product_units.product_id', $p->id)->where('product_units.is_group', false)
                ->get(['product_units.id', 'product_units.is_base', 'product_units.is_active', 'product_units.factor', 'units.name']);
            $base = $units->firstWhere('is_base', 1) ?? $units->firstWhere('is_base', true);
            if (! $base || ! Qty::isPiece($base->name)) {
                continue;
            }
            $packs = $units->filter(fn ($u) => ! $u->is_base && $u->factor > 1);
            $pack = $packs->filter(fn ($u) => $u->is_active)->sortByDesc('factor')->first() ?? $packs->sortByDesc('factor')->first();
            if (! $pack) {
                continue;
            }

            DB::transaction(function () use ($p, $base, $pack) {
                DB::table('product_units')->where('id', $pack->id)->update(['is_active' => true, 'updated_at' => now()]);
                DB::table('products')->where('id', $p->id)->update(['sells_single' => false, 'sells_variations' => true, 'updated_at' => now()]);
                foreach (DB::table('product_prices')->where('product_unit_id', $base->id)->get() as $price) {
                    $has = DB::table('product_prices')->where('price_list_id', $price->price_list_id)->where('product_unit_id', $pack->id)->exists();
                    if (! $has) {
                        DB::table('product_prices')->insert(['store_id' => $price->store_id, 'price_list_id' => $price->price_list_id, 'product_unit_id' => $pack->id,
                            'price' => $price->price, 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        // Nothing to undo safely: prices and variations stay as they are.
    }
};
