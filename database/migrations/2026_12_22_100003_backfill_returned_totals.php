<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Put right the sales whose returns were never counted.
 *
 * A return closed with no credit note never updated the sale's returned_total, so those sales claim nothing came
 * back while the returns beneath them say otherwise. The code no longer does that, but the records already on the
 * books still carry the old figure, and the depot reads them every day. This recomputes it from the returns
 * themselves, so each sale agrees with its own returns.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A correlated subquery rather than a join, so it runs the same on MySQL and on SQLite.
        $sum = '(SELECT COALESCE(SUM(sr.total), 0) FROM sale_returns sr WHERE sr.sale_id = sales.id)';

        DB::table('sales')
            ->whereRaw("COALESCE(sales.returned_total, 0) <> {$sum}")
            ->update(['returned_total' => DB::raw($sum)]);
    }

    public function down(): void
    {
        // Recomputed from the returns, so there is nothing meaningful to put back.
    }
};
