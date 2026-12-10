<?php

use App\Modules\Organization\Models\Store;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Accountant role can do everything an administrator can, in every business. Which branches an accountant works in
 * is set per person on the Users page: no branches ticked = every branch; ticked = only those.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Store::withoutGlobalScopes()->exists()) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (Permissions::all() as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $hasKey = Schema::hasColumn('roles', 'system_key');

        foreach (Store::withoutGlobalScopes()->get() as $store) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
            $roles = Role::where('store_id', $store->id)
                ->where(fn ($q) => $hasKey ? $q->where('system_key', 'accountant')->orWhere('name', 'Accountant') : $q->where('name', 'Accountant'))
                ->get();
            foreach ($roles as $role) {
                $role->givePermissionTo(Permissions::all());
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Permissions given are kept: taking them away could lock accountants out of work in progress.
    }
};
