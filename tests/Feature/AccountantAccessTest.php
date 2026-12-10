<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Services\StoreProvisioner;
use App\Support\Permissions;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Accountants can do everything; with no branches they work in every branch, with branches only in those. */
class AccountantAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_accountants_get_everything_and_branches_decide_where(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
        $role = Role::where('store_id', $store->id)->where('name', 'Accountant')->firstOrFail();
        $this->assertEqualsCanonicalizing(Permissions::all(), $role->permissions->pluck('name')->all());

        $first = Branch::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $second = $this->postJson('/api/v1/branches', ['name' => 'Second', 'code' => 'SEC'])->assertCreated()->json('id');

        $all = $this->postJson('/api/v1/users', ['name' => 'Ama', 'email' => 'ama@a.test', 'password' => 'password123', 'role_ids' => [$role->id], 'branch_ids' => []])->assertCreated()->json('id');
        $one = $this->postJson('/api/v1/users', ['name' => 'Obi', 'email' => 'obi@a.test', 'password' => 'password123', 'role_ids' => [$role->id], 'branch_ids' => [$first->id]])->assertCreated()->json('id');

        Sanctum::actingAs(User::findOrFail($all));
        $this->assertCount(2, $this->getJson('/api/v1/branches')->assertOk()->json('data') ?? $this->getJson('/api/v1/branches')->json());
        $this->getJson('/api/v1/products')->assertOk();
        $this->getJson('/api/v1/roles')->assertOk();

        Sanctum::actingAs(User::findOrFail($one));
        $mine = $this->getJson('/api/v1/branches')->assertOk()->json();
        $mine = $mine['data'] ?? $mine;
        $this->assertSame([$first->id], collect($mine)->pluck('id')->all());
        $this->assertNotContains($second, collect($mine)->pluck('id')->all());
    }

    public function test_the_migration_upgrades_existing_accountant_roles(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
        $role = Role::where('store_id', $store->id)->where('name', 'Accountant')->firstOrFail();
        $role->syncPermissions(['reports.view']);

        (require database_path('migrations/2026_12_10_100001_accountants_get_full_access.php'))->up();

        app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
        $this->assertEqualsCanonicalizing(Permissions::all(), $role->fresh()->permissions->pluck('name')->all());
        $this->assertFalse(Role::where('store_id', $store->id)->where('name', 'Sales Cashier')->firstOrFail()->hasPermissionTo('roles.manage'));
    }
}
