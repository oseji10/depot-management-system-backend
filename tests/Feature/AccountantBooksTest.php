<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Accountants tied to a branch still keep the books; a platform admin on "All stores" is asked which business. */
class AccountantBooksTest extends TestCase
{
    use RefreshDatabase;

    private function branchUser(int $storeId, int $branchId, string $roleKey, string $email): User
    {
        $u = new User(['name' => $email, 'email' => $email, 'password' => Hash::make('password123')]);
        $u->forceFill(['store_id' => $storeId, 'branch_id' => $branchId, 'is_active' => true])->save();
        app(PermissionRegistrar::class)->setPermissionsTeamId($storeId);
        $u->assignRole(Role::where('store_id', $storeId)->where('system_key', $roleKey)->firstOrFail());

        return $u->fresh();
    }

    public function test_a_branch_accountant_opens_the_books_and_others_are_kept_out(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();

        Sanctum::actingAs($this->branchUser($store->id, $w->branch_id, 'accountant', 'acc@a.test'));
        $this->getJson('/api/v1/reports/trial-balance')->assertOk();

        // Someone else tied to a branch, with the same report permission, is still kept out of the books.
        $mgr = $this->branchUser($store->id, $w->branch_id, 'accountant', 'mgr@a.test');
        app(PermissionRegistrar::class)->setPermissionsTeamId($store->id);
        $other = Role::create(['name' => 'Branch books', 'guard_name' => 'web', 'store_id' => $store->id]);
        $other->givePermissionTo('reports.view');
        $mgr->syncRoles([$other]);
        Sanctum::actingAs($mgr->fresh());
        $this->getJson('/api/v1/reports/trial-balance')->assertForbidden();
    }

    public function test_a_platform_admin_without_a_store_is_asked_which_business(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = new User(['name' => 'Root', 'email' => 'root@a.test', 'password' => Hash::make('password123')]);
        $admin->forceFill(['is_super_admin' => true, 'is_active' => true])->save();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/reports/trial-balance')->assertStatus(422)->assertJsonPath('code', 'store_required');
    }
}
