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

    /**
     * A fuel voucher belongs to the branch of the person it is for.
     *
     * The owner works across the whole business with one branch or another showing on screen, and the voucher was
     * taking that branch rather than the driver's. A voucher raised for a driver at Jeje landed under Loko, and the
     * Jeje cashier — who is the one who has to hand over the fuel — never saw it.
     */
    public function test_a_voucher_the_owner_raises_for_jeje_is_seen_by_the_jeje_cashier(): void
    {
        Sanctum::actingAs($this->owner);
        $station = $this->postJson('/api/v1/fuel-stations', ['name' => 'Total', 'price_per_litre' => 90000])->assertCreated()->json('id');
        $this->postJson("/api/v1/fuel-stations/{$station}/top-up", ['amount' => 9_000_000, 'litres' => 100, 'method' => 'cash'])->assertSuccessful();

        // A driver who belongs to Jeje.
        $driver = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $this->b2,
            'name' => 'Sunday', 'email' => 'sunday@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);

        // The owner raises it while Loko is the branch on his screen.
        $voucher = $this->withHeader('X-Branch-Id', (string) $this->b1)
            ->postJson('/api/v1/fuel-vouchers', ['fuel_station_id' => $station, 'recipient_type' => 'user', 'driver_id' => $driver->id, 'litres' => 5])
            ->assertCreated()->json('id');

        $this->assertSame($this->b2, (int) DB::table('fuel_vouchers')->where('id', $voucher)->value('branch_id'),
            "the voucher belongs to the driver's branch, not the one the owner was looking at");

        // The manager at Jeje can see it; the one at Loko has no business with it.
        $cashier = fn (int $branch, string $email) => tap(User::withoutGlobalScopes()->create(['store_id' => $this->store->id,
            'branch_id' => $branch, 'name' => 'Cashier', 'email' => $email, 'password' => bcrypt('password123'), 'is_active' => true]),
            function ($u) {
                setPermissionsTeamId($this->store->id);
                $u->assignRole('Depot Manager');
            });

        Sanctum::actingAs($cashier($this->b2, 'jeje.cash@a.test')->refresh());
        $this->assertContains($voucher, collect($this->getJson('/api/v1/fuel-vouchers')->assertOk()->json('data'))->pluck('id')->all());

        Sanctum::actingAs($cashier($this->b1, 'loko.cash@a.test')->refresh());
        $this->assertNotContains($voucher, collect($this->getJson('/api/v1/fuel-vouchers')->assertOk()->json('data'))->pluck('id')->all());
    }

    /**
     * Someone ticked for two branches can work in both.
     *
     * The cashier at the depot is ticked for Loko and Jeje on the users screen, but could only ever reach Loko: the
     * switcher never appeared and every figure stayed on her main branch.
     */
    public function test_a_cashier_ticked_for_two_branches_can_work_in_either(): void
    {
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/warehouses', ['name' => 'JEJE WH', 'code' => 'JJW', 'branch_id' => $this->b2, 'is_active' => true])
            ->assertCreated();

        // Ticked for both branches on the users screen, with Loko as her main one.
        $user = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $this->b1,
            'name' => 'Otei Mercy Otei', 'email' => 'mercy@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);
        setPermissionsTeamId($this->store->id);
        $user->assignRole('Sales Cashier');
        $user->branches()->sync([$this->b1, $this->b2]);

        Sanctum::actingAs($user->refresh());

        // Her session offers both branches, which is what puts the switcher on screen.
        $me = $this->getJson('/api/v1/auth/me')->assertOk()->json();
        $this->assertSame([$this->b1, $this->b2], collect($me['branches'])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all(),
            'both branches she is ticked for come back');

        // And picking the second one actually puts her in it: what she sees is that branch's, not her main one's.
        $inJeje = collect($this->withHeader('X-Branch-Id', (string) $this->b2)
            ->getJson('/api/v1/warehouses')->assertOk()->json('data'))->pluck('branch_id')->unique()->values()->all();
        $this->assertSame([$this->b2], array_map('intval', $inJeje), 'working in Jeje shows Jeje');

        $inLoko = collect($this->withHeader('X-Branch-Id', (string) $this->b1)
            ->getJson('/api/v1/warehouses')->assertOk()->json('data'))->pluck('branch_id')->unique()->values()->all();
        $this->assertSame([$this->b1], array_map('intval', $inLoko), 'and switching back shows Loko');
    }

    /**
     * A storeman who belongs to one branch can work in it.
     *
     * The Jeje storeman is ticked for Jeje and nothing else, and could not get at Jeje at all. This checks the whole
     * way through: his session says which branch he is in, the branch's own warehouse is there, and its stock is
     * what he sees — while Loko's stays out of his way.
     */
    public function test_a_storeman_who_belongs_to_one_branch_can_work_in_it(): void
    {
        Sanctum::actingAs($this->owner);
        $jejeWh = $this->postJson('/api/v1/warehouses', ['name' => 'JEJE WH', 'code' => 'JJW2', 'branch_id' => $this->b2, 'is_active' => true])
            ->assertCreated()->json('id');

        $storeman = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $this->b2,
            'name' => 'Eidric Ibu Fanen', 'email' => 'eidric@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);
        setPermissionsTeamId($this->store->id);
        $storeman->assignRole('Inventory Officer');
        $storeman->branches()->sync([$this->b2]);

        Sanctum::actingAs($storeman->refresh());

        // His session puts him in Jeje and nowhere else.
        $me = $this->getJson('/api/v1/auth/me')->assertOk()->json();
        $this->assertSame('branch', $me['level'], 'he belongs to a branch rather than the whole business');
        $this->assertSame($this->b2, (int) $me['branch']['id'], 'and that branch is Jeje');
        $this->assertSame([$this->b2], collect($me['branches'])->pluck('id')->map(fn ($v) => (int) $v)->all());

        // Jeje's warehouse is his, and Loko's is not.
        $seen = collect($this->getJson('/api/v1/warehouses')->assertOk()->json('data'));
        $this->assertSame([$jejeWh], $seen->pluck('id')->map(fn ($v) => (int) $v)->all(), 'he sees Jeje\'s warehouse only');

        // And he can actually do his job in it: the stock screen answers for his branch.
        $this->getJson('/api/v1/stock/on-hand')->assertOk();
        $this->getJson("/api/v1/stock/on-hand?warehouse_id={$jejeWh}")->assertOk();
    }

    /**
     * The command that reports what a login can reach tells the truth about their roles.
     *
     * Roles are held per business, so the business has to be named before they can be read. Without that every
     * login came back with no roles at all, which reads as "this person can do nothing" when it only meant the
     * command was looking in the wrong place — and that is exactly the sort of wrong answer somebody then acts on.
     */
    public function test_the_access_report_names_the_branch_and_the_roles(): void
    {
        $storeman = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $this->b2,
            'name' => 'Eidric Ibu Fanen', 'email' => 'eidric.report@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);
        setPermissionsTeamId($this->store->id);
        $storeman->assignRole('Inventory Officer');
        $storeman->branches()->sync([$this->b2]);

        // A command run at a terminal starts with no business in mind, which is the state the roles must be read in.
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId(null);

        $this->artisan('users:access eidric.report@a.test')
            ->expectsOutputToContain('Inventory Officer')
            ->expectsOutputToContain('Eidric Ibu Fanen')
            ->assertSuccessful();

        // And somebody with no role at all is called out, rather than looking the same as everyone else.
        User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $this->b1,
            'name' => 'No Role Person', 'email' => 'norole@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);

        $this->artisan('users:access norole@a.test')->expectsOutputToContain('none')->assertSuccessful();
    }

    /**
     * Folding a vehicle that was entered twice into the one being kept.
     *
     * The same lorry gets added again under a slightly different plate, and by the time anyone notices, vouchers and
     * trips have been raised against both. The screen refuses to delete it, rightly — deleting it would orphan that
     * history. So the history moves across first, and then there is nothing holding the spare.
     */
    public function test_a_duplicated_vehicle_is_folded_into_the_one_being_kept(): void
    {
        Sanctum::actingAs($this->owner);
        $keep = \App\Modules\Fleet\Models\Vehicle::create(['store_id' => $this->store->id, 'branch_id' => $this->b1,
            'reg_no' => 'ABJ-777-XY', 'type' => 'van', 'status' => 'active']);
        $dup = \App\Modules\Fleet\Models\Vehicle::create(['store_id' => $this->store->id, 'branch_id' => $this->b1,
            'reg_no' => 'ABJ 777 XY', 'type' => 'van', 'status' => 'active']);

        $station = $this->postJson('/api/v1/fuel-stations', ['name' => 'Total', 'price_per_litre' => 90000])->assertCreated()->json('id');
        $this->postJson("/api/v1/fuel-stations/{$station}/top-up", ['amount' => 9_000_000, 'litres' => 100, 'method' => 'cash'])->assertSuccessful();

        // Fuel drawn against the duplicate, which is what stops it being deleted on screen.
        $driver = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $this->b1,
            'name' => 'Torungwa Akpen', 'email' => 'torungwa@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);

        $voucher = $this->postJson('/api/v1/fuel-vouchers', ['fuel_station_id' => $station, 'recipient_type' => 'user',
            'driver_id' => $driver->id, 'vehicle_id' => $dup->id, 'litres' => 5])->assertCreated()->json('id');

        // Reported, but nothing moves without --post.
        $this->artisan("vehicles:merge {$keep->id} {$dup->id}")->expectsOutputToContain('Nothing moved')->assertSuccessful();
        $this->assertSame($dup->id, (int) DB::table('fuel_vouchers')->where('id', $voucher)->value('vehicle_id'));

        $this->artisan("vehicles:merge {$keep->id} {$dup->id} --post")->assertSuccessful();

        // The fuel now sits under the vehicle being kept, and the spare is gone for good.
        $this->assertSame($keep->id, (int) DB::table('fuel_vouchers')->where('id', $voucher)->value('vehicle_id'),
            'the history moved rather than being lost');
        $this->assertSame('ABJ-777-XY', DB::table('fuel_vouchers')->where('id', $voucher)->value('vehicle'),
            'and the plate the forecourt reads follows it');
        $this->assertNull(\App\Modules\Fleet\Models\Vehicle::withoutGlobalScopes()->withTrashed()->find($dup->id),
            'the spare is deleted outright, not left lingering in every list');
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
