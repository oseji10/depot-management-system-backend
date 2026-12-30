<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money a driver hands back before the trip closes.
 *
 * Until now the only moment leftover running money could be taken off a driver was at check-in, so a driver who came
 * back to the depot at midday and handed over what he had not spent had nowhere for it to go: the office either held
 * the cash off the books or waited for the trip to close. Each hand-back is recorded here, and a trip can have
 * several.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imprest_returns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('store_id')->constrained()->restrictOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('trip_id')->constrained()->restrictOnDelete();
            $t->foreignId('driver_id')->constrained('users')->restrictOnDelete();
            $t->string('number', 30);
            $t->unsignedBigInteger('amount');                 // kobo
            $t->string('method', 12)->default('cash');        // where the money went back to: cash | bank
            $t->string('note')->nullable();
            $t->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['store_id', 'number']);
            $t->index('trip_id');
            $t->index('driver_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imprest_returns');
    }
};
