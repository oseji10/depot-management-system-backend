<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit notes that are settled later: the customer comes back for their money, or uses the credit on a sale they owe
 * on. Each settlement is kept; sale_returns.settled is their running total.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sale_returns', 'settled')) {
            Schema::table('sale_returns', fn (Blueprint $t) => $t->unsignedBigInteger('settled')->default(0)->after('exchange_credit'));
        }

        if (! Schema::hasTable('credit_note_settlements')) {
            Schema::create('credit_note_settlements', function (Blueprint $t) {
                $t->id();
                $t->foreignId('store_id')->constrained()->cascadeOnDelete();
                $t->foreignId('sale_return_id')->constrained('sale_returns')->cascadeOnDelete();
                $t->string('method', 10);                                    // cash | transfer | sale
                $t->unsignedBigInteger('amount');                            // kobo
                $t->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();   // the bank account a transfer left from
                $t->foreignId('sale_id')->nullable()->constrained('sales')->nullOnDelete();         // the sale the credit was used on
                $t->string('note', 255)->nullable();
                $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $t->timestamp('settled_at');
                $t->timestamps();
                $t->index(['store_id', 'settled_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_settlements');
        if (Schema::hasColumn('sale_returns', 'settled')) {
            Schema::table('sale_returns', fn (Blueprint $t) => $t->dropColumn('settled'));
        }
    }
};
