<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A transfer that arrives and goes straight onto a van salesman records which trip it went onto. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $t) {
            if (! Schema::hasColumn('stock_transfers', 'van_trip_id')) {
                $t->unsignedBigInteger('van_trip_id')->nullable()->after('posted_at');
            }
            if (! Schema::hasColumn('stock_transfers', 'van_loaded_at')) {
                $t->timestamp('van_loaded_at')->nullable()->after('van_trip_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $t) {
            foreach (['van_trip_id', 'van_loaded_at'] as $c) {
                if (Schema::hasColumn('stock_transfers', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
