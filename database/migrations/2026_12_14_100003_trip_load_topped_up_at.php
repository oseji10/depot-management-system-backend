<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A top-up joins the trip's existing load (one gate pass); this records when it was last topped up. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_loads', fn (Blueprint $t) => $t->timestamp('topped_up_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('trip_loads', fn (Blueprint $t) => $t->dropColumn('topped_up_at'));
    }
};
