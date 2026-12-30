<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Picking a branch in the switcher has to narrow every screen that holds branch records. This walks the lists one by
 * one with two branches set up, so a screen that forgets the branch is caught here rather than by the depot.
 */
class BranchPickedEverywhereTest extends TestCase
{
    use RefreshDatabase;

    private int $b1;
    private int $b2;
    private $store;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        [$this->store, $this->owner] = app(StoreProvisioner::class)->provision([
            'name' => 'Carol', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123',
        ]);
        $this->owner->refresh();
        Sanctum::actingAs($this->owner);

        $this->b1 = (int) Warehouse::withoutGlobalScopes()->where('store_id', $this->store->id)->value('branch_id');
        $this->b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Fresh scope for the next request: the switcher's branch is read once per request. */
    private function asBranch(int|string $branch)
    {
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);

        return $this->withHeaders(['X-Branch-Id' => (string) $branch]);
    }

    private function ids(string $path, int|string $branch, string $key = 'data'): array
    {
        $body = $this->asBranch($branch)->getJson($path)->assertOk()->json($key);

        return array_column($body ?? [], 'id');
    }

    public function test_every_list_narrows_to_the_branch_picked(): void
    {
        $in1 = [];
        $in2 = [];

        // Card terminals.
        $in1['pos-terminals'] = $this->postJson('/api/v1/pos-terminals', ['name' => 'Loko POS', 'branch_id' => $this->b1])->assertCreated()->json('id');
        $in2['pos-terminals'] = $this->postJson('/api/v1/pos-terminals', ['name' => 'Jeje POS', 'branch_id' => $this->b2])->assertCreated()->json('id');

        // Vehicles.
        foreach ([[$this->b1, 'LOK-111-AA'], [$this->b2, 'JEJ-222-BB']] as $i => [$b, $reg]) {
            $id = DB::table('vehicles')->insertGetId(['store_id' => $this->store->id, 'branch_id' => $b, 'reg_no' => $reg,
                'type' => 'van', 'created_at' => now(), 'updated_at' => now()]);
            $i === 0 ? $in1['vehicles'] = $id : $in2['vehicles'] = $id;
        }

        // Expenses.
        $cat = DB::table('expense_categories')->where('store_id', $this->store->id)->value('id')
            ?: DB::table('expense_categories')->insertGetId(['store_id' => $this->store->id, 'name' => 'Fuel', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$this->b1, 'Loko spend'], [$this->b2, 'Jeje spend']] as $i => [$b, $note]) {
            $id = DB::table('expenses')->insertGetId(['store_id' => $this->store->id, 'branch_id' => $b, 'category_id' => $cat,
                'number' => 'EXP-'.$i.'-'.uniqid(), 'expense_date' => now()->toDateString(), 'amount' => 1000, 'status' => 'posted',
                'method' => 'cash', 'description' => $note, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
            $i === 0 ? $in1['expenses'] = $id : $in2['expenses'] = $id;
        }

        // Salesman targets: a target belongs to the salesman, and a salesman belongs to a branch.
        foreach ([[$this->b1, 'Loko rep'], [$this->b2, 'Jeje rep']] as $i => [$b, $name]) {
            $rep = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $b, 'name' => $name,
                'email' => 'rep'.$i.'@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);
            DB::table('sales_targets')->insert(['store_id' => $this->store->id, 'user_id' => $rep->id, 'period' => now()->format('Y-m'),
                'product_id' => null, 'unit_id' => null, 'quantity' => 1, 'factor' => 1, 'target_base' => 100000,
                'reward_amount' => 0, 'reward_type' => 'flat', 'reward_percent' => 0, 'reward_base' => 'salary',
                'created_at' => now(), 'updated_at' => now()]);
            $i === 0 ? $in1['targets'] = $rep->id : $in2['targets'] = $rep->id;
        }

        // Payroll runs.
        foreach ([[$this->b1, '2026-10'], [$this->b2, '2026-11']] as $i => [$b, $period]) {
            $id = DB::table('payroll_runs')->insertGetId(['store_id' => $this->store->id, 'branch_id' => $b, 'period' => $period,
                'number' => 'PR-'.$i.'-'.uniqid(), 'status' => 'draft', 'created_by' => $this->owner->id,
                'created_at' => now(), 'updated_at' => now()]);
            $i === 0 ? $in1['payroll'] = $id : $in2['payroll'] = $id;
        }

        $lists = [
            'pos-terminals' => '/api/v1/pos-terminals',
            'vehicles' => '/api/v1/vehicles',
            'expenses' => '/api/v1/expenses',
            'payroll' => '/api/v1/payroll-runs',
        ];

        foreach ($lists as $name => $path) {
            $one = $this->ids($path, $this->b1);
            $two = $this->ids($path, $this->b2);
            $all = $this->ids($path, '');

            $this->assertContains($in1[$name], $one, "{$name}: branch one's record is missing when branch one is picked");
            $this->assertNotContains($in2[$name], $one, "{$name}: branch two's record still shows when branch one is picked");
            $this->assertContains($in2[$name], $two, "{$name}: branch two's record is missing when branch two is picked");
            $this->assertNotContains($in1[$name], $two, "{$name}: branch one's record still shows when branch two is picked");
            $this->assertContains($in1[$name], $all, "{$name}: all branches should show both");
            $this->assertContains($in2[$name], $all, "{$name}: all branches should show both");
        }

        // Targets are keyed by the salesman, not by a record id of their own.
        $reps = fn ($b) => array_column($this->asBranch($b)->getJson('/api/v1/targets')->assertOk()->json('reps') ?? [], 'user_id');
        $this->assertSame([$in1['targets']], $reps($this->b1));
        $this->assertSame([$in2['targets']], $reps($this->b2));
        $this->assertEqualsCanonicalizing([$in1['targets'], $in2['targets']], $reps(''));
    }

    /** The books are deliberately whole-business: every branch's entries, whatever the switcher says. */
    public function test_the_accounts_stay_whole_business_on_purpose(): void
    {
        $this->assertSame(200, $this->asBranch($this->b2)->getJson('/api/v1/accounts')->getStatusCode());
    }

    /**
     * The cards counting the estate follow the switcher too.
     *
     * The depot that reported this had Jeje picked, the header saying there were no warehouses there, and the card
     * below it saying two: the header was right.
     */
    public function test_the_dashboard_cards_count_the_branch_that_is_picked(): void
    {
        // Loko came with the business; give Jeje a warehouse and a van of its own, and Loko a second van.
        $make = fn (int $branch, string $name, string $code, string $type) => Warehouse::withoutGlobalScopes()->create([
            'store_id' => $this->store->id, 'branch_id' => $branch, 'name' => $name, 'code' => $code, 'type' => $type, 'is_active' => true,
        ]);
        $make($this->b2, 'Jeje Store', 'JJWH', 'standard');
        $make($this->b2, 'Jeje Van 1', 'JJV1', 'van');
        $make($this->b1, 'Loko Van 1', 'LKV1', 'van');

        // A head-office login that cannot see sales: the dashboard's best-seller query uses GREATEST, which SQLite
        // does not have, and none of that is what this test is about.
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
        $role = \Spatie\Permission\Models\Role::create(['name' => 'Estate Watcher', 'guard_name' => 'web', 'store_id' => $this->store->id]);
        $role->givePermissionTo(['branches.view', 'warehouses.view', 'users.view']);
        $watcher = User::create(['store_id' => $this->store->id, 'name' => 'Head Office', 'email' => 'ho@a.test', 'password' => bcrypt('password123')]);
        $watcher->assignRole($role);
        Sanctum::actingAs($watcher->refresh());

        $card = fn (int|string $branch) => $this->asBranch($branch)->getJson('/api/v1/dashboard/summary')->assertOk()->json();

        $jeje = $card($this->b2);
        $this->assertSame(1, $jeje['warehouses'], 'Jeje has one warehouse of its own');
        $this->assertSame(1, $jeje['vans'], 'Jeje has one van');
        $this->assertSame('Jeje', $jeje['branch'], 'the card names the branch being looked at');
        $this->assertNull($jeje['branches'], 'counting branches inside one branch says nothing, so there is no number');

        $first = $card($this->b1);
        $this->assertSame(1, $first['warehouses']);
        $this->assertSame(1, $first['vans']);
        $this->assertSame(DB::table('branches')->where('id', $this->b1)->value('name'), $first['branch']);

        // On "All branches" they go back to covering the whole business.
        $all = $card('');
        $this->assertSame(2, $all['warehouses'], 'both branches\' warehouses');
        $this->assertSame(2, $all['vans']);
        $this->assertSame(2, $all['branches']);
        $this->assertNull($all['branch']);
    }
}
