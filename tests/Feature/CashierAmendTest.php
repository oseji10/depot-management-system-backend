<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Every cashier role, whatever the business named it, can add items to a sale. */
class CashierAmendTest extends TestCase
{
    use RefreshDatabase;

    public function test_renamed_and_custom_cashier_roles_get_sales_amend(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
        $custom = Role::create(['name' => 'Head Cashier', 'guard_name' => 'web', 'store_id' => $store->id]);
        $custom->givePermissionTo('sales.view');
        $manager = Role::where('store_id', $store->id)->where('system_key', 'depot_manager')->firstOrFail();

        (require database_path('migrations/2026_12_11_100003_cashiers_can_amend_sales.php'))->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertTrue($custom->fresh()->hasPermissionTo('sales.amend'));
        $this->assertTrue(Role::where('store_id', $store->id)->where('system_key', 'sales_cashier')->firstOrFail()->hasPermissionTo('sales.amend'));
        $this->assertFalse($manager->fresh()->hasPermissionTo('sales.amend'));
    }
}
