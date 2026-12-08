<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A product is now one of Regular, Variation or Group (it could briefly be several at once). Each product keeps the one
 * that fits what it has: its variations if it has any, else its group if it has one, else Regular.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'sells_group')) {
            return;
        }

        $packs = DB::table('product_units')->where('is_base', false)->where('is_active', true)
            ->when(Schema::hasColumn('product_units', 'is_group'), fn ($q) => $q->where('is_group', false))
            ->distinct()->pluck('product_id')->all();

        DB::table('products')->where('is_bundle', false)->orderBy('id')->select('id', 'sells_single', 'sells_variations', 'sells_group')
            ->chunkById(500, function ($rows) use ($packs) {
                foreach ($rows as $p) {
                    $kind = $p->sells_variations && in_array($p->id, $packs, false) ? 'variation' : ($p->sells_group ? 'group' : 'regular');
                    DB::table('products')->where('id', $p->id)->update(match ($kind) {
                        // A variation product keeps whether its smallest one sells on its own (off when it only counts stock).
                        'variation' => ['sells_variations' => true, 'sells_group' => false],
                        'group' => ['sells_single' => false, 'sells_variations' => false, 'sells_group' => true],
                        'regular' => ['sells_single' => true, 'sells_variations' => false, 'sells_group' => false],
                    });
                }
            });
    }

    public function down(): void
    {
    }
};
