<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Alerts are now worked out per branch too, so the bell shows the branch being looked at (whole-business ones stay without a branch). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_notifications', function (Blueprint $t) {
            $t->foreignId('branch_id')->nullable()->after('store_id')->constrained()->cascadeOnDelete();
            $t->index(['store_id', 'branch_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('app_notifications', function (Blueprint $t) {
            $t->dropIndex(['store_id', 'branch_id', 'id']);
            $t->dropConstrainedForeignId('branch_id');
        });
    }
};
