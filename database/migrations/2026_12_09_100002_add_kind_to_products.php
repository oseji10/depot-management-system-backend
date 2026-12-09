<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers what the product was saved as: Regular, Variation or Group. A Regular product counted in pieces is sold
 * in its pack behind the scenes, so the kind can no longer be worked out from how it is sold alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('kind', 12)->nullable()->after('sells_group');
        });
        DB::table('products')->where(fn ($q) => $q->where('is_bundle', true)->orWhere(fn ($q) => $q->where('sells_group', true)->where('sells_variations', false)))->update(['kind' => 'group']);
        DB::table('products')->whereNull('kind')->where('sells_variations', true)->update(['kind' => 'variation']);
        DB::table('products')->whereNull('kind')->update(['kind' => 'regular']);

        // A Regular product counted in pieces with a pack (e.g. Big of 24) is sold in that pack, still shown as Regular.
        $regular = DB::table('products')->where('kind', 'regular')->where('is_bundle', false)->get(['id']);
        foreach ($regular as $p) {
            $units = DB::table('product_units')->leftJoin('units', 'units.id', '=', 'product_units.unit_id')
                ->where('product_units.product_id', $p->id)->where('product_units.is_group', false)
                ->get(['product_units.id', 'product_units.is_base', 'product_units.is_active', 'product_units.factor', 'units.name']);
            $base = $units->first(fn ($u) => (bool) $u->is_base);
            if (! $base || ! \App\Support\Qty::isPiece($base->name)) {
                continue;
            }
            $packs = $units->filter(fn ($u) => ! $u->is_base && $u->factor > 1);
            $pack = $packs->filter(fn ($u) => (bool) $u->is_active)->sortByDesc('factor')->first() ?? $packs->sortByDesc('factor')->first();
            if (! $pack) {
                continue;
            }
            DB::table('product_units')->whereIn('id', $packs->pluck('id'))->where('id', '!=', $pack->id)->update(['is_active' => false]);
            DB::table('product_units')->where('id', $pack->id)->update(['is_active' => true]);
            DB::table('products')->where('id', $p->id)->update(['sells_single' => false, 'sells_variations' => true, 'sells_group' => false]);
            foreach (DB::table('product_prices')->where('product_unit_id', $base->id)->get() as $price) {
                $on = DB::table('product_prices')->where('price_list_id', $price->price_list_id)->where('product_unit_id', $pack->id);
                $on->exists()
                    ? $on->update(['price' => $price->price, 'updated_at' => now()])
                    : DB::table('product_prices')->insert(['store_id' => $price->store_id, 'price_list_id' => $price->price_list_id, 'product_unit_id' => $pack->id, 'price' => $price->price, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('kind'));
    }
};
