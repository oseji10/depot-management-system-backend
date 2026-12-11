<?php

use App\Modules\Organization\Models\Store;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * "Fix a sale afterwards" (sales.amend): add items left off a sale, or enter a van salesman's forgotten sale. Given to the
 * Accountant and Sales Cashier roles of every business (the Owner can always do it). Others can be given it on Roles.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'sales.amend', 'guard_name' => 'web']);
        $hasKey = Schema::hasColumn('roles', 'system_key');

        foreach (Store::withoutGlobalScopes()->get() as $store) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
            Role::where('store_id', $store->id)
                ->where(fn ($q) => $hasKey
                    ? $q->whereIn('system_key', ['accountant', 'sales_cashier'])->orWhereIn('name', ['Accountant', 'Sales Cashier'])
                    : $q->whereIn('name', ['Accountant', 'Sales Cashier']))
                ->get()->each(fn ($role) => $role->givePermissionTo('sales.amend'));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Kept: removing it could stop a correction half way.
    }
};
