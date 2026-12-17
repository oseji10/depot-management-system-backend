<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Which rebate agreement the system is working to, and getting rid of one that was never used. */
class RebateAgreementTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_says_which_agreement_is_in_use_and_unused_ones_can_be_deleted(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $cat = $this->postJson('/api/v1/rebate-categories', ['code' => 'RGB', 'name' => 'Returnable glass'])->assertCreated()->json('id');

        $make = fn (array $extra) => $this->postJson('/api/v1/rebate-agreements', [
            'name' => $extra['name'], 'effective_from' => $extra['from'], 'effective_to' => $extra['to'] ?? null,
            'method' => 'all_units', 'accounting_treatment' => 'income', 'is_active' => $extra['active'] ?? true,
            'clusters' => [['name' => 'RGB', 'sort_order' => 1, 'tiers' => [['rebate_category_id' => $cat, 'from_cases' => 0, 'to_cases' => null, 'rate' => 5]]]],
        ])->assertCreated()->json('id');

        $old = $make(['name' => 'Last year', 'from' => now()->subYear()->startOfYear()->toDateString(), 'to' => now()->subYear()->endOfYear()->toDateString()]);
        $live = $make(['name' => 'This year', 'from' => now()->startOfYear()->toDateString()]);
        $off = $make(['name' => 'Draft', 'from' => now()->startOfYear()->toDateString(), 'active' => false]);

        $rows = collect($this->getJson('/api/v1/rebate-agreements')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$live]['in_use'], 'the agreement covering today should be the one in use');
        $this->assertFalse($rows[$old]['in_use']);
        $this->assertFalse($rows[$off]['in_use'], 'a switched-off agreement is never in use');
        $this->assertTrue($this->getJson("/api/v1/rebate-agreements/{$live}")->assertOk()->json('in_use'));

        // One that nothing was worked out from goes for good, clusters and tiers with it.
        $clusters = DB::table('rebate_clusters')->where('rebate_agreement_id', $off)->pluck('id');
        $this->assertNotEmpty($clusters);
        $this->deleteJson("/api/v1/rebate-agreements/{$off}")->assertNoContent();
        $this->assertDatabaseMissing('rebate_agreements', ['id' => $off]);
        $this->assertSame(0, DB::table('rebate_clusters')->whereIn('id', $clusters)->count());

        // One a payout was worked out from stays, with a message saying why.
        DB::table('rebate_calculations')->insert(['store_id' => $store->id, 'rebate_agreement_id' => $live, 'number' => 'RB-1',
            'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(),
            'status' => 'draft', 'method' => 'all_units', 'accounting_treatment' => 'income', 'cluster_name' => 'RGB', 'cluster_volume' => 0,
            'cluster_from' => now()->startOfQuarter()->toDateString(), 'cluster_to' => now()->endOfQuarter()->toDateString(),
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson("/api/v1/rebate-agreements/{$live}")->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'cannot be deleted'));
        $this->assertDatabaseHas('rebate_agreements', ['id' => $live]);
        $after = collect($this->getJson('/api/v1/rebate-agreements')->json('data'))->keyBy('id');
        $this->assertSame(1, $after[$live]['calculations_count']);
        $this->assertSame(0, $after[$old]['calculations_count']);
    }
}
