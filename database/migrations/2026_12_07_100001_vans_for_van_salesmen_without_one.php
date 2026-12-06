<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * People given the Van Salesman role on the Users page (instead of the Van Salesmen page) got no van, so they did not show
 * on the Van Salesmen page. This gives each of them a van: the one they had before if it was only unlinked, else a new one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'system_key')) {
            return;
        }

        $users = DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')->join('users as u', 'u.id', '=', 'm.model_id')
            ->where('r.system_key', 'van_salesman')->where('m.model_type', 'like', '%User')
            ->select('u.id', 'u.name', 'u.store_id', 'u.branch_id')->distinct()->get();

        foreach ($users as $u) {
            if (DB::table('warehouses')->where('type', 'van')->where('assigned_user_id', $u->id)->exists()) {
                continue;
            }

            $old = DB::table('warehouses')->where('store_id', $u->store_id)->where('type', 'van')->whereNull('assigned_user_id')->where('code', 'VAN-'.$u->id)->first();
            if ($old) {
                DB::table('warehouses')->where('id', $old->id)->update(['assigned_user_id' => $u->id, 'is_active' => true, 'updated_at' => now()]);

                continue;
            }

            $branchId = $u->branch_id
                ?? (Schema::hasTable('user_branches') ? DB::table('user_branches')->where('user_id', $u->id)->value('branch_id') : null)
                ?? DB::table('branches')->where('store_id', $u->store_id)->where('is_active', true)->whereNull('deleted_at')->orderBy('id')->value('id');
            if (! $branchId) {
                continue;
            }

            $code = 'VAN-'.$u->id;
            if (DB::table('warehouses')->where('store_id', $u->store_id)->where('code', $code)->exists()) {
                $code .= '-'.substr((string) time(), -4);
            }

            DB::table('warehouses')->insert([
                'store_id' => $u->store_id, 'branch_id' => $branchId, 'name' => "{$u->name}'s van", 'code' => $code,
                'type' => 'van', 'assigned_user_id' => $u->id, 'is_default' => false, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
    }
};
