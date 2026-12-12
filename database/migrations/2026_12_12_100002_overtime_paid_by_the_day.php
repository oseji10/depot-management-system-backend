<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Overtime is paid by the day: every staff grade's overtime rate is a day rate. Entries already recorded keep how they were worked out. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('staff_grades', 'overtime_basis')) {
            DB::table('staff_grades')->where('overtime_basis', '!=', 'day')->update(['overtime_basis' => 'day', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Nothing to undo.
    }
};
