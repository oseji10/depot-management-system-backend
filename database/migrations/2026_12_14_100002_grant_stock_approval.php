<?php

use App\Modules\Organization\Models\Store;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Approving stock adjustments and counts (inventory.approve) is not left to the Owner alone: the Administrator, Depot
 * Manager and Accountant roles of every business get it too. Nobody can approve their own request either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'inventory.approve', 'guard_name' => 'web']);
        $hasKey = Schema::hasColumn('roles', 'system_key');
        $keys = ['administrator', 'depot_manager', 'accountant'];
        $names = ['Administrator', 'Depot Manager', 'Accountant'];

        foreach (Store::withoutGlobalScopes()->get() as $store) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
            Role::where('store_id', $store->id)
                ->where(fn ($q) => $hasKey ? $q->whereIn('system_key', $keys)->orWhereIn('name', $names) : $q->whereIn('name', $names))
                ->get()->each(fn ($role) => $role->givePermissionTo('inventory.approve'));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Kept: taking it away could leave requests nobody can approve.
    }
};
