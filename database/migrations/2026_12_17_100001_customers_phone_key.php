<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One customer per phone number, however the number was typed.
 *
 * The number is still kept exactly as it was entered. Beside it goes the same number written the one way, which is
 * what the system matches on, so 08030001111, +2348030001111 and 0803 000 1111 are recognised as one person.
 *
 * Customers already on file who share a number are left alone: the index is not unique, because refusing to install
 * over existing data would be worse than the duplicates. They are counted at the end so they can be merged by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'phone_key')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->string('phone_key', 30)->nullable()->after('phone');
                $table->index(['store_id', 'phone_key']);
            });
        }

        DB::table('customers')->whereNotNull('phone')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('customers')->where('id', $row->id)
                    ->update(['phone_key' => \App\Support\Phone::key($row->phone)]);
            }
        });

        $clashes = DB::table('customers')->whereNull('deleted_at')->whereNotNull('phone_key')
            ->select('store_id', 'phone_key', DB::raw('COUNT(*) AS n'))
            ->groupBy('store_id', 'phone_key')->having('n', '>', 1)->get();

        foreach ($clashes as $c) {
            echo "  Already on file more than once: {$c->phone_key} ({$c->n} customers). Merge them by hand.\n";
        }
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'phone_key']);
            $table->dropColumn('phone_key');
        });
    }
};
