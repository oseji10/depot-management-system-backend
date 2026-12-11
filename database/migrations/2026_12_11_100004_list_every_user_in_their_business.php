<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * People added after a business could have several (14 Nov) were never listed in user_stores, so the daily report
 * only reached the owner and anyone added before then. List every person in the business they work in.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('store_id')->where('is_super_admin', false)->orderBy('id')->get(['id', 'store_id', 'branch_id'])
            ->each(fn ($u) => DB::table('user_stores')->insertOrIgnore([
                'user_id' => $u->id, 'store_id' => $u->store_id, 'branch_id' => $u->branch_id,
                'is_owner' => false, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    public function down(): void
    {
        // Nothing to undo: the rows are correct either way.
    }
};
