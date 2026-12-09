<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cost price of each way a product is sold (naira, like selling prices): what the depot pays for one Large, one Small,
 * one crate. Set on the product form; used to fill in costs on purchase orders and goods receipts.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('product_units', 'cost_price')) {
            Schema::table('product_units', function (Blueprint $t) {
                $t->decimal('cost_price', 15, 2)->nullable()->after('barcode');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_units', 'cost_price')) {
            Schema::table('product_units', function (Blueprint $t) {
                $t->dropColumn('cost_price');
            });
        }
    }
};
