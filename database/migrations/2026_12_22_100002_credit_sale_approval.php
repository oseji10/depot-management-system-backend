<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sale that leaves money owing waits for someone to approve it.
 *
 * The goods still go out and the books are still posted — this is a review after the fact, not a gate at the
 * counter — so the depot can see at a glance which credit it has agreed to and which it has not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            if (! Schema::hasColumn('sales', 'approval_status')) {
                // approved | pending | rejected. A sale paid in full needs nobody's approval, so it is born approved.
                $t->string('approval_status', 10)->default('approved')->after('payment_status');
            }
            if (! Schema::hasColumn('sales', 'approved_by')) {
                $t->unsignedBigInteger('approved_by')->nullable()->after('approval_status');
            }
            if (! Schema::hasColumn('sales', 'approved_at')) {
                $t->timestamp('approved_at')->nullable()->after('approved_by');
            }
            if (! Schema::hasColumn('sales', 'approval_note')) {
                $t->string('approval_note', 255)->nullable()->after('approved_at');
            }
        });

        // Credit already on the books predates the rule, so it is left as approved rather than landing on
        // somebody's desk as a backlog of sales they cannot remember.
        DB::table('sales')->whereNull('approval_status')->update(['approval_status' => 'approved']);
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            foreach (['approval_status', 'approved_by', 'approved_at', 'approval_note'] as $c) {
                if (Schema::hasColumn('sales', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
