<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where each card machine is used: at the depot counter, or out on the vans. The till lists only depot machines; the
 * van salesmen use theirs. Machines already carried by a van salesman, or taken out on a trip, start as van machines.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pos_terminals', 'used_at')) {
            Schema::table('pos_terminals', fn (Blueprint $t) => $t->string('used_at', 8)->default('depot')->after('assigned_user_id'));
        }

        DB::table('pos_terminals')->whereNotNull('assigned_user_id')->update(['used_at' => 'van']);
        DB::table('pos_terminals')->whereIn('id', DB::table('trips')->whereNotNull('pos_terminal_id')->select('pos_terminal_id'))->update(['used_at' => 'van']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('pos_terminals', 'used_at')) {
            Schema::table('pos_terminals', fn (Blueprint $t) => $t->dropColumn('used_at'));
        }
    }
};
