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

/** What each role is shown: payroll across branches, and a customer's history on a van. */
class RoleVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private $store;
    private User $owner;
    private int $b1;
    private int $b2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        [$this->store, $this->owner] = app(StoreProvisioner::class)->provision([
            'name' => 'Carol', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123',
        ]);
        $this->owner->refresh();
        $this->b1 = (int) Warehouse::withoutGlobalScopes()->where('store_id', $this->store->id)->value('branch_id');
        $this->b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** An accountant tied to one branch still has to see a payroll run that covers every branch: it pays their staff. */
    public function test_a_branch_accountant_sees_a_payroll_run_for_all_branches(): void
    {
        Sanctum::actingAs($this->owner);
        $staff = fn (int $branch, string $name) => DB::table('employees')->insertGetId([
            'store_id' => $this->store->id, 'branch_id' => $branch, 'staff_no' => 'EMP-'.$name, 'name' => $name,
            'job_title' => 'Van assistant', 'status' => 'active', 'basic_salary' => 5_000_000,
            'hired_on' => now()->subYear()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $staff($this->b1, 'Loko Staff');
        $staff($this->b2, 'Jeje Staff');

        // One run for Loko only, one for the whole business.
        $loko = $this->postJson('/api/v1/payroll-runs', ['period' => '2026-11', 'branch_id' => $this->b1])->assertCreated()->json('id');
        $all = $this->postJson('/api/v1/payroll-runs', ['period' => '2026-12'])->assertCreated()->json('id');
        $this->assertNull(DB::table('payroll_runs')->where('id', $all)->value('branch_id'), 'the second run covers every branch');

        // An accountant who belongs to Loko.
        $acct = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $this->b1,
            'name' => 'Moses', 'email' => 'moses@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);
        setPermissionsTeamId($this->store->id);
        $acct->assignRole('Accountant');
        Sanctum::actingAs($acct->refresh());

        $seen = array_column($this->getJson('/api/v1/payroll-runs')->assertOk()->json('data'), 'id');
        $this->assertContains($loko, $seen, "their own branch's run");
        $this->assertContains($all, $seen, 'a run covering every branch pays their staff too, so it must be listed');

        // Opening it shows their own branch's payslips and totals, not everybody's.
        $out = $this->getJson("/api/v1/payroll-runs/{$all}")->assertOk()->json();
        $this->assertTrue($out['partial'], 'they are seeing part of the run');
        $this->assertSame(['Loko Staff'], array_column(array_column($out['payslips'], 'employee'), 'name'));
        $this->assertSame((int) $out['payslips'][0]['gross'], $out['total_gross'], 'the totals on screen are what they can see');

        // But changing a run that covers every branch stays with head office.
        $this->postJson("/api/v1/payroll-runs/{$all}/recalculate")->assertStatus(403)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'only head office'));
    }

    /** A van salesman needs a customer's whole history to print a receipt again, not only his own sales. */
    public function test_a_van_salesman_sees_a_customers_orders_but_cannot_change_them(): void
    {
        Sanctum::actingAs($this->owner);
        $rep = $this->postJson('/api/v1/reps', ['name' => 'Owolabi', 'email' => 'owolabi@a.test',
            'password' => 'password123', 'phone' => '08030009999', 'branch_id' => $this->b1])->assertCreated()->json('id');
        $customer = $this->postJson('/api/v1/customers', ['first_name' => 'Mangoro', 'phone' => '08031112222', 'address' => 'Car park'])
            ->assertCreated()->json('id');

        // A sale the depot made to that customer; the salesman had nothing to do with it.
        $sale = DB::table('sales')->insertGetId([
            'store_id' => $this->store->id, 'branch_id' => $this->b1,
            'warehouse_id' => Warehouse::withoutGlobalScopes()->where('store_id', $this->store->id)->where('type', '<>', 'van')->value('id'),
            'customer_id' => $customer, 'number' => 'SAL-000131', 'status' => 'completed', 'payment_status' => 'paid',
            'channel' => 'counter', 'sold_at' => now()->subDay(), 'subtotal' => 18_485_000, 'discount_total' => 0,
            'total' => 18_485_000, 'deposit_total' => 0, 'amount_paid' => 18_485_000, 'balance_due' => 0,
            'cogs_total' => 0, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        Sanctum::actingAs(User::findOrFail($rep));

        // His own sales list is still his own: the depot's sale is not in it.
        $this->assertNotContains($sale, array_column($this->getJson('/api/v1/sales')->assertOk()->json('data'), 'id'),
            "a salesman's own sales list stays his own");

        // The customer's history is the customer's, so he can find the sale and print its receipt.
        $this->assertContains($sale, array_column($this->getJson("/api/v1/sales?customer_id={$customer}")->assertOk()->json('data'), 'id'),
            'he must be able to see what this customer bought');
        $this->getJson("/api/v1/sales/{$sale}")->assertOk()->assertJsonPath('number', 'SAL-000131');

        // Reading it is as far as it goes: he cannot take money on it or void it.
        $this->assertContains($this->postJson("/api/v1/sales/{$sale}/payments", ['method' => 'cash', 'amount' => 1000])->getStatusCode(), [403, 404]);
        $this->assertContains($this->postJson("/api/v1/sales/{$sale}/void", ['reason' => 'nope'])->getStatusCode(), [403, 404]);
        $this->assertSame(18_485_000, (int) DB::table('sales')->where('id', $sale)->value('total'), 'the sale is untouched');
    }
}
