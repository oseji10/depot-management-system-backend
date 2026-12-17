<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** What the business earned from rebates over a period, and what of it has actually been paid. */
class RebateEarningsTest extends TestCase
{
    use RefreshDatabase;

    public function test_earnings_count_approved_claims_and_separate_what_is_still_owed(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $cat = $this->postJson('/api/v1/rebate-categories', ['code' => 'RGB', 'name' => 'Returnable glass'])->assertCreated()->json('id');
        $agreement = $this->postJson('/api/v1/rebate-agreements', [
            'name' => 'NBC 2026', 'effective_from' => now()->startOfYear()->toDateString(), 'method' => 'all_units',
            'accounting_treatment' => 'income', 'is_active' => true,
            'clusters' => [['name' => 'RGB', 'sort_order' => 1, 'tiers' => [['rebate_category_id' => $cat, 'from_cases' => 0, 'to_cases' => null, 'rate' => 5]]]],
        ])->assertCreated()->json('id');

        $claim = function (string $month, string $status, int $eligible, int $rebate) use ($store, $owner, $agreement) {
            $start = $month.'-01';
            $id = DB::table('rebate_calculations')->insertGetId([
                'store_id' => $store->id, 'rebate_agreement_id' => $agreement, 'number' => 'RB-'.$month.'-'.$status,
                'period_start' => $start, 'period_end' => date('Y-m-t', strtotime($start)), 'status' => $status,
                'active' => $status === 'void' ? null : true, 'method' => 'all_units', 'accounting_treatment' => 'income',
                'cluster_name' => 'RGB', 'cluster_volume' => 100, 'cluster_from' => $start, 'cluster_to' => $start,
                'total_eligible_value' => $eligible, 'total_rebate' => $rebate,
                'settled_on' => $status === 'settled' ? $start : null, 'settlement_method' => $status === 'settled' ? 'bank' : null,
                'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('rebate_calculation_lines')->insert(['store_id' => $store->id, 'rebate_calculation_id' => $id,
                'rebate_category_id' => 1, 'category_name' => 'Returnable glass', 'cases' => 100,
                'eligible_value' => $eligible, 'tier_rate' => 5, 'effective_rate' => 5, 'rebate' => $rebate, 'no_tier' => false]);

            return $id;
        };

        $claim(now()->format('Y-m'), 'settled', 10_000_000, 500_000);
        $claim(now()->subMonthNoOverflow()->format('Y-m'), 'approved', 8_000_000, 400_000);
        $claim(now()->subMonthsNoOverflow(2)->format('Y-m'), 'draft', 6_000_000, 300_000);
        $claim(now()->subMonthsNoOverflow(3)->format('Y-m'), 'void', 9_000_000, 450_000);

        $out = $this->getJson('/api/v1/rebate-earnings?from='.now()->subMonthsNoOverflow(5)->startOfMonth()->toDateString().'&to='.now()->endOfMonth()->toDateString())
            ->assertOk()->json();

        // Earned = approved + settled. A draft is not income yet and a void claim is worth nothing.
        $this->assertSame(900_000, $out['totals']['earned']);
        $this->assertSame(500_000, $out['totals']['settled']);
        $this->assertSame(400_000, $out['totals']['awaiting_settlement']);
        $this->assertSame(300_000, $out['totals']['draft']);
        $this->assertSame(2, $out['totals']['claims']);
        $this->assertSame(18_000_000, $out['totals']['eligible']);
        $this->assertEquals(5, $out['totals']['rate'], 'the rebate is 5% of the goods it was earned on');

        // Every month in the range is present for the chart, and only earned months carry money.
        $this->assertCount(6, $out['months']);
        $this->assertSame(900_000, array_sum(array_column($out['months'], 'rebate')));

        // The void claim is left out of the list; the draft is listed but marked.
        $statuses = array_column($out['periods'], 'status');
        $this->assertEqualsCanonicalizing(['draft', 'approved', 'settled'], $statuses);

        $this->assertSame('Returnable glass', $out['by_category'][0]['name']);
        $this->assertSame(900_000, $out['by_category'][0]['rebate'], 'only earned claims count towards a category');
    }
}
