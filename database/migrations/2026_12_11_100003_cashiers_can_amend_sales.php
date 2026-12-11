<?php

use App\Modules\Organization\Models\Store;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Cashiers can add items left off a sale (and enter a van salesman's forgotten sale): sales.amend for every role that is
 * a cashier, whatever the business named it ("Cashier", "Sales Cashier", "Head Cashier"…), and for accountants.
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
                ->where(function ($q) use ($hasKey) {
                    $q->where('name', 'like', '%cashier%')->orWhere('name', 'like', '%accountant%');
                    if ($hasKey) {
                        $q->orWhereIn('system_key', ['sales_cashier', 'accountant']);
                    }
                })
                ->get()->each(fn ($role) => $role->givePermissionTo('sales.amend'));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Kept: removing it could stop a correction half way.
    }
};
