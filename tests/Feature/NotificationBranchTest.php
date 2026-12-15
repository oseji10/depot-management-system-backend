<?php

namespace Tests\Feature;

use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The bell shows the branch picked in the switcher: that branch's alerts (and the business's subscription ones). With
 * all branches it shows the alerts for the whole business.
 */
class NotificationBranchTest extends TestCase
{
    use RefreshDatabase;

    public function test_alerts_follow_the_branch_picked(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $b1 = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->value('branch_id');
        $b2 = DB::table('branches')->insertGetId(['store_id' => $store->id, 'name' => 'Gwags', 'code' => 'GWG', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        // A phone sync problem in branch 2 only.
        DB::table('sync_issues')->insert(['store_id' => $store->id, 'branch_id' => $b2, 'user_id' => $owner->id, 'kind' => 'sale', 'client_ref' => 'x1', 'payload' => '{}', 'error' => 'x', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($owner->refresh());

        $kinds = function (?int $branch) {
            Cache::flush();
            $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class); // one per request, as on the server

            return collect(($branch ? $this->withHeaders(['X-Branch-Id' => (string) $branch]) : $this->withHeaders(['X-Branch-Id' => '']))->getJson('/api/v1/notifications')->assertOk()->json('data'))->pluck('kind')->all();
        };

        $this->assertContains('sync', $kinds(null));      // all branches: the whole business
        $this->assertContains('sync', $kinds($b2));       // its own branch
        $this->assertNotContains('sync', $kinds($b1));    // not the other branch
        $this->assertSame(1, DB::table('app_notifications')->where('kind', 'sync')->whereNull('branch_id')->count());
        $this->assertSame(1, DB::table('app_notifications')->where('kind', 'sync')->where('branch_id', $b2)->count());
    }
}
