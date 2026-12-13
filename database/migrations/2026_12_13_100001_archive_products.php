<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Products with sales or stock history cannot be deleted; they are archived instead: off the Products page, kept for the record. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            if (! Schema::hasColumn('products', 'archived_at')) {
                $t->timestamp('archived_at')->nullable()->after('is_active');
                $t->foreignId('archived_by')->nullable()->after('archived_at')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            if (Schema::hasColumn('products', 'archived_at')) {
                $t->dropConstrainedForeignId('archived_by');
                $t->dropColumn('archived_at');
            }
        });
    }
};
