<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A return (goods back on the shelf, RET-…) is now separate from its credit note (CN-…), which is issued afterwards:
 * off what the customer owes, money paid back, kept for an exchange, or no credit at all. Returns made before this were
 * both at once, so they keep their CN- number and count as credited when they were returned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_returns', function (Blueprint $t) {
            $t->string('credit_status', 10)->default('pending'); // pending | issued | none
            $t->string('credit_number', 40)->nullable();
            $t->timestamp('credited_at')->nullable();
            $t->foreignId('credited_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('credit_note', 255)->nullable();
        });

        DB::table('sale_returns')->update([
            'credit_status' => 'issued', 'credit_number' => DB::raw('number'), 'credited_at' => DB::raw('returned_at'), 'credited_by' => DB::raw('created_by'),
        ]);
    }

    public function down(): void
    {
        Schema::table('sale_returns', function (Blueprint $t) {
            $t->dropConstrainedForeignId('credited_by');
            $t->dropColumn(['credit_status', 'credit_number', 'credited_at', 'credit_note']);
        });
    }
};
