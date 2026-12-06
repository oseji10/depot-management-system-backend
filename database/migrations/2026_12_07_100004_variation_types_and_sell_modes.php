<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Variation types: a named set of sub-variations shared by several products, e.g. "Coke-Fanta-Sprite" with Small,
 *    Medium and Large, each with a usual quantity that a product can change.
 * 2. One product can be sold three ways at once, each switched on or off at any time:
 *    Regular (the single item), Variation (its bigger packs/sizes) and Group (a mix of products sold as one item,
 *    which takes stock from each product inside it). The group is its own "sold as" option on the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('variation_types')) {
            Schema::create('variation_types', function (Blueprint $t) {
                $t->id();
                $t->foreignId('store_id')->constrained()->cascadeOnDelete();
                $t->string('name', 120);
                $t->boolean('is_active')->default(true);
                $t->timestamps();
                $t->unique(['store_id', 'name']);
            });
        }

        if (! Schema::hasTable('variation_type_items')) {
            Schema::create('variation_type_items', function (Blueprint $t) {
                $t->id();
                $t->foreignId('store_id')->constrained()->cascadeOnDelete();
                $t->foreignId('variation_type_id')->constrained()->cascadeOnDelete();
                $t->foreignId('unit_id')->constrained('units')->restrictOnDelete();
                $t->unsignedInteger('quantity')->nullable(); // usual quantity of the smallest item in it, e.g. Large = 24
                $t->string('value', 60)->nullable();
                $t->unsignedSmallInteger('sort_order')->default(0);
                $t->timestamps();
                $t->unique(['variation_type_id', 'unit_id']);
            });
        }

        Schema::table('products', function (Blueprint $t) {
            if (! Schema::hasColumn('products', 'variation_type_id')) {
                $t->foreignId('variation_type_id')->nullable()->after('base_unit_id')->constrained('variation_types')->nullOnDelete();
            }
            if (! Schema::hasColumn('products', 'sells_single')) {
                $t->boolean('sells_single')->default(true)->after('is_bundle');
                $t->boolean('sells_variations')->default(true)->after('sells_single');
                $t->boolean('sells_group')->default(false)->after('sells_variations');
            }
        });

        if (! Schema::hasColumn('product_units', 'is_group')) {
            Schema::table('product_units', fn (Blueprint $t) => $t->boolean('is_group')->default(false)->after('is_base'));
        }

        // What each existing product already does.
        DB::table('products')->where('is_bundle', true)->update(['sells_single' => false, 'sells_variations' => false, 'sells_group' => true]);
        $withPacks = DB::table('product_units')->where('is_base', false)->where('is_active', true)->distinct()->pluck('product_id');
        DB::table('products')->where('is_bundle', false)->whereNotIn('id', $withPacks)->update(['sells_variations' => false]);
    }

    public function down(): void
    {
        Schema::table('product_units', fn (Blueprint $t) => $t->dropColumn('is_group'));
        Schema::table('products', function (Blueprint $t) {
            $t->dropConstrainedForeignId('variation_type_id');
            $t->dropColumn(['sells_single', 'sells_variations', 'sells_group']);
        });
        Schema::dropIfExists('variation_type_items');
        Schema::dropIfExists('variation_types');
    }
};
