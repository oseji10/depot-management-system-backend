<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A top-up put on the wrong station has to be taken back off it, and the original marked as undone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fuel_station_entries', function (Blueprint $t) {
            if (! Schema::hasColumn('fuel_station_entries', 'reversed_at')) {
                $t->timestamp('reversed_at')->nullable()->after('created_by');
            }
            if (! Schema::hasColumn('fuel_station_entries', 'reverse_reason')) {
                $t->string('reverse_reason', 255)->nullable()->after('reversed_at');
            }
            if (! Schema::hasColumn('fuel_station_entries', 'reverses_entry_id')) {
                // On the reversing entry: which top-up it undoes.
                $t->unsignedBigInteger('reverses_entry_id')->nullable()->after('fuel_voucher_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('fuel_station_entries', function (Blueprint $t) {
            foreach (['reversed_at', 'reverse_reason', 'reverses_entry_id'] as $c) {
                if (Schema::hasColumn('fuel_station_entries', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
