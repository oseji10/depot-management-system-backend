<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Services\FiscalPeriods;
use App\Modules\Catalogue\Models\PriceList;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Catalogue\Models\Unit;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Sales\Models\Customer;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Salespeople and their vans. Money in these tests is kobo. One crate costs 6,000 naira (600,000 kobo) and sells for 6,200 naira (620,000 kobo);
 * a crate holds 12 bottles, a bottle sells for 600 naira (60,000 kobo).
 */
class FieldSalesTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private Warehouse $w1;
    private Product $coke;
    private Supplier $cocaCola;
    private int $crate;
    private int $bottle;
    private int $refSeq = 5000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        [$this->store, $this->owner] = app(StoreProvisioner::class)->provision([
            'name' => 'Alpha Depot', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123',
        ]);
        $this->owner->refresh();

        $this->w1 = Warehouse::withoutGlobalScopes()->where('store_id', $this->store->id)->firstOrFail();
        $unit = fn ($abbr) => Unit::withoutGlobalScopes()->where('store_id', $this->store->id)->where('abbreviation', $abbr)->firstOrFail()->id;
        $this->bottle = $unit('BTL');
        $this->crate = $unit('CRT');

        $this->coke = Product::withoutGlobalScopes()->create([
            'store_id' => $this->store->id, 'sku' => 'COKE50', 'name' => 'Coke 50cl', 'packaging' => 'rgb',
            'category_id' => ProductCategory::withoutGlobalScopes()->where('store_id', $this->store->id)->value('id'), 'base_unit_id' => $this->bottle,
        ]);

        $prices = [];
        foreach ([[$this->bottle, 1, true, 600], [$this->crate, 12, false, 6200]] as [$u, $f, $base, $price]) {
            $pu = ProductUnit::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'product_id' => $this->coke->id, 'unit_id' => $u, 'factor' => $f, 'is_base' => $base]);
            $prices[] = ['product_unit_id' => $pu->id, 'price' => $price];
        }

        Sanctum::actingAs($this->owner);
        $standard = PriceList::withoutGlobalScopes()->where('store_id', $this->store->id)->where('is_default', true)->value('id');
        $this->putJson("/api/v1/price-lists/{$standard}/prices", ['prices' => $prices])->assertOk();

        $this->cocaCola = Supplier::create(['store_id' => $this->store->id, 'name' => 'Coca-Cola Bottling', 'code' => 'CCB', 'is_manufacturer' => true]);
        $this->receive(10); // 120 bottles, 6,000,000 kobo of inventory
    }

    // ---- helpers ----

    private function receive(int $crates): void
    {
        $id = $this->postJson('/api/v1/goods-receipts', [
            'supplier_id' => $this->cocaCola->id, 'warehouse_id' => $this->w1->id, 'received_on' => now()->toDateString(),
            'supplier_reference' => 'WB-'.$this->refSeq++,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'delivered' => $crates, 'unit_cost' => 6000]],
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/goods-receipts/{$id}/post")->assertOk();
    }

    private function net(string $role): int
    {
        $id = Account::withoutGlobalScopes()->where('store_id', $this->store->id)->where('role', $role)->value('id');

        return (int) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $id)->where('e.status', 'posted')
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) AS n')->value('n');
    }

    private function onHand(int $warehouseId, string $status = 'saleable'): int
    {
        return app(StockService::class)->balance($warehouseId, $this->coke->id, $status);
    }

    /** Creates Musa, a salesperson, and returns [user, van]. */
    private function rep(string $email = 'musa@a.test'): array
    {
        Sanctum::actingAs($this->owner);
        $id = $this->postJson('/api/v1/reps', [
            'name' => 'Musa', 'email' => $email, 'password' => 'password123', 'phone' => '0803', 'branch_id' => $this->w1->branch_id,
        ])->assertCreated()->json('id');

        return [User::findOrFail($id), Warehouse::vanOf($id)];
    }

    private function issue(User $rep, int $crates = 4): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/trips/issue', [
            'rep_id' => $rep->id, 'from_warehouse_id' => $this->w1->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => $crates]],
        ]);
    }

    private function sellFromVan(User $rep, Warehouse $van, int $bottles = 12, array $payments = [['method' => 'cash', 'amount' => 720_000]], array $extra = []): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($rep);

        return $this->postJson('/api/v1/sales', array_merge([
            'customer_id' => $this->someCustomer(),
            'warehouse_id' => $van->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => $bottles]],
            'payments' => $payments,
        ], $extra));
    }

    /**
     * The van sells to whoever flags it down.
     *
     * Requiring a customer on every sale was right for the counter but stopped the van: the salesman had to key in a
     * record for a passer-by at the roadside before he could take their money. A van sale that is paid in full may go
     * without one. Credit still needs a name, because an unpaid balance with nobody on it cannot be chased.
     */
    public function test_a_van_salesman_sells_to_a_walk_in_but_still_needs_a_name_for_credit(): void
    {
        [$rep, $van] = $this->rep('musa.walkin@a.test');
        $this->issue($rep);

        $sale = $this->sellFromVan($rep, $van, 12, [['method' => 'cash', 'amount' => 720_000]], ['customer_id' => null])
            ->assertCreated()->json();
        $this->assertNull($sale['customer_id'], 'a paid-up van sale needs no customer');

        // On credit he still has to say who is taking the goods.
        $this->sellFromVan($rep, $van, 12, [], ['customer_id' => null])->assertStatus(422)
            ->assertJsonPath('errors.customer_id.0', fn ($m) => str_contains((string) $m, 'sell on credit'));

        // The counter is unchanged: a walk-in there is still refused.
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/sales', [
            'warehouse_id' => $this->w1->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 60_000]],
        ])->assertStatus(422)->assertJsonPath('errors.customer_id.0', fn ($m) => str_contains((string) $m, 'Choose a customer'));
    }

    /**
     * Two van salesmen on the same depot see the same customers.
     *
     * A rep's routes used to narrow his customer list, so the man with a route saw a handful and the man without saw
     * every customer in the book — and the one with the route could not sell to a customer standing in front of him.
     * Routes still say who a rep normally calls on; they no longer hide anyone.
     */
    public function test_every_van_salesman_sees_the_whole_customer_book(): void
    {
        [$routed] = $this->rep('musa.routed@a.test');
        [$unrouted] = $this->rep('audu.unrouted@a.test');

        Sanctum::actingAs($this->owner);
        $onRoute = $this->someCustomer();
        $offRoute = $this->postJson('/api/v1/customers', ['name' => 'Peace Soakf Store', 'phone' => '08030000111', 'address' => 'Jeje road'])
            ->assertCreated()->json('id');

        $mine = $this->postJson('/api/v1/customer-groups', ['name' => 'Jeje run', 'kind' => 'route'])->assertCreated()->json('id');
        $his = $this->postJson('/api/v1/customer-groups', ['name' => 'Loko run', 'kind' => 'route'])->assertCreated()->json('id');
        $this->postJson("/api/v1/customer-groups/{$mine}/members", ['mode' => 'add', 'customer_ids' => [$onRoute]])->assertSuccessful();
        // The customer the other man calls on. This is the one a routed rep used to lose sight of.
        $this->postJson("/api/v1/customer-groups/{$his}/members", ['mode' => 'add', 'customer_ids' => [$offRoute]])->assertSuccessful();
        $this->putJson("/api/v1/reps/{$routed->id}", ['route_ids' => [$mine]])->assertSuccessful();
        $this->putJson("/api/v1/reps/{$unrouted->id}", ['route_ids' => [$his]])->assertSuccessful();

        foreach ([$routed, $unrouted] as $rep) {
            Sanctum::actingAs($rep);
            $seen = collect($this->getJson('/api/v1/customers?per_page=100')->assertOk()->json('data'))->pluck('id');
            $this->assertContains($onRoute, $seen->all(), "{$rep->name} should see the customer on the route");
            $this->assertContains($offRoute, $seen->all(), "{$rep->name} should see the customer on the other man's route too");

            // And the same book goes down to his phone, not just the web screen.
            $onPhone = collect($this->getJson('/api/v1/field/bootstrap')->assertOk()->json('customers'))->pluck('id');
            $this->assertContains($onRoute, $onPhone->all(), "{$rep->name}'s phone should carry the customer on the route");
            $this->assertContains($offRoute, $onPhone->all(), "{$rep->name}'s phone should carry the other man's customer too");
        }
    }

    // ---- accounts ----

    public function test_creating_a_salesperson_makes_a_login_and_a_van(): void
    {
        [$rep, $van] = $this->rep();

        $this->assertTrue($rep->hasRole('Van Salesman'));
        $this->assertSame('van', $van->type);
        $this->assertSame($rep->id, $van->assigned_user_id);
        $this->assertSame($this->w1->branch_id, $rep->branch_id);

        // vans stay out of the ordinary warehouse list, and out of the "warehouses" count
        $names = collect($this->getJson('/api/v1/warehouses')->json('data'))->pluck('name');
        $this->assertFalse($names->contains($van->name));

        $this->getJson('/api/v1/reps')->assertOk()->assertJsonPath('0.name', 'Musa')->assertJsonPath('0.open_trip', null);
        $this->postJson('/api/v1/auth/login', ['email' => 'musa@a.test', 'password' => 'password123'])->assertOk()->assertJsonPath('van.id', $van->id);
    }

    public function test_a_cashier_cannot_create_salespeople_or_issue_stock(): void
    {
        [$rep] = $this->rep();
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
        $cashier = User::create(['store_id' => $this->store->id, 'branch_id' => $this->w1->branch_id, 'name' => 'C', 'email' => 'c@a.test', 'password' => 'password123']);
        $cashier->assignRole(Role::where('store_id', $this->store->id)->where('name', 'Sales Cashier')->firstOrFail());

        Sanctum::actingAs($cashier);
        $this->postJson('/api/v1/reps', ['name' => 'X', 'email' => 'x@a.test', 'password' => 'password123', 'branch_id' => $this->w1->branch_id])->assertForbidden();
        $this->postJson('/api/v1/trips/issue', ['rep_id' => $rep->id, 'from_warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertForbidden();
    }

    // ---- issuing ----

    public function test_issuing_moves_stock_from_the_warehouse_to_the_van_and_opens_a_trip(): void
    {
        [$rep, $van] = $this->rep();

        $trip = $this->issue($rep, 4)->assertCreated()
            ->assertJsonPath('trip.status', 'open')->assertJsonPath('totals.issued', 48)->assertJsonPath('totals.with_rep', 48)->json();

        $this->assertSame('TRP-000001', $trip['trip']['number']);
        $this->assertSame(72, $this->onHand($this->w1->id));
        $this->assertSame(48, $this->onHand($van->id));
        $this->assertSame(6_000_000, $this->net('inventory'));   // moving stock between places in one branch changes no money
        $this->getJson('/api/v1/reports/inventory-reconciliation')->assertJsonPath('reconciled', true);

        // a second issue tops up the same trip
        $this->issue($rep, 1)->assertCreated()->assertJsonPath('trip.id', $trip['trip']['id'])->assertJsonPath('totals.issued', 60);
        $this->assertSame(1, DB::table('trips')->count());
    }

    public function test_cannot_issue_more_than_the_warehouse_holds_or_from_a_van(): void
    {
        [$rep, $van] = $this->rep();

        $this->issue($rep, 11)->assertStatus(422);
        $this->assertSame(120, $this->onHand($this->w1->id));
        $this->assertSame(0, DB::table('trips')->count());   // the failed issue left nothing behind

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/trips/issue', ['rep_id' => $rep->id, 'from_warehouse_id' => $van->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertStatus(422);
    }

    // ---- selling from the van ----

    public function test_a_salesperson_sells_from_the_van_and_the_sale_belongs_to_the_trip(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 4);

        $sale = $this->sellFromVan($rep, $van, 12)->assertCreated()->assertJsonPath('total', 720_000)->json();

        $this->assertSame(36, $this->onHand($van->id));
        $this->assertSame(72, $this->onHand($this->w1->id));
        $this->assertSame(1, DB::table('sales')->where('id', $sale['id'])->whereNotNull('trip_id')->count());
        $this->assertSame(720_000, $this->net('cash'));
        $this->assertSame(-720_000, $this->net('sales'));

        // the manager watches it happen
        Sanctum::actingAs($this->owner);
        $tripId = DB::table('trips')->value('id');
        $this->getJson("/api/v1/trips/{$tripId}")->assertOk()
            ->assertJsonPath('totals.sold', 12)->assertJsonPath('totals.with_rep', 36)
            ->assertJsonPath('money.orders', 1)->assertJsonPath('money.sales', 720_000)->assertJsonPath('money.cash_expected', 720_000)
            ->assertJsonPath('sales.0.number', $sale['number']);

        // stock on the van reads in the ways it is sold, never as a count of pieces
        $this->getJson("/api/v1/trips/{$tripId}")->assertJsonPath('lines.0.packs.0.factor', 12)->assertJsonPath('lines.0.base_sold', true);
        $this->getJson('/api/v1/reps')->assertJsonPath('0.van_stock.0.quantity', 36)->assertJsonPath('0.van_stock.0.packs.0.factor', 12);

        // and every outing this van salesman has made, with what they sold on them
        $this->getJson("/api/v1/trips?rep_id={$rep->id}")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $tripId)->assertJsonPath('data.0.sales_total', 720_000)
            ->assertJsonPath('summary.trips', 1)->assertJsonPath('summary.open', 1)->assertJsonPath('summary.sales_total', 720_000)->assertJsonPath('summary.orders', 1);
        $this->assertArrayNotHasKey('summary', $this->getJson('/api/v1/trips')->json());
    }

    public function test_selling_is_blocked_without_a_load_or_from_the_wrong_place(): void
    {
        [$rep, $van] = $this->rep();

        $this->sellFromVan($rep, $van)->assertStatus(422);               // nothing issued yet

        $this->issue($rep, 1);
        [$other, $otherVan] = $this->rep('amina@a.test');
        $this->issue($other, 1);

        $this->sellFromVan($rep, $otherVan)->assertForbidden();           // someone else's van

        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(),                                 // the main warehouse
            'warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 60_000]],
        ])->assertForbidden();
        $this->getJson("/api/v1/pos/catalogue?warehouse_id={$this->w1->id}")->assertForbidden();
        $this->getJson("/api/v1/pos/catalogue?warehouse_id={$van->id}")->assertOk()->assertJsonPath('products.0.stock', 12);

        // a manager cannot sell out of a salesperson's van either
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 
            'warehouse_id' => $van->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 60_000]],
        ])->assertForbidden();
    }

    public function test_a_salesperson_cannot_sell_more_than_is_on_the_van(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1);

        $this->sellFromVan($rep, $van, 13, [['method' => 'cash', 'amount' => 780_000]])->assertStatus(422);
        $this->assertSame(12, $this->onHand($van->id));
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_a_salesperson_sees_only_their_own_sales(): void
    {
        [$rep, $van] = $this->rep();
        [$other, $otherVan] = $this->rep('amina@a.test');
        $this->issue($rep, 2);
        $this->issue($other, 2);

        $mine = $this->sellFromVan($rep, $van, 6, [['method' => 'cash', 'amount' => 360_000]])->assertCreated()->json('id');
        $theirs = $this->sellFromVan($other, $otherVan, 6, [['method' => 'cash', 'amount' => 360_000]])->assertCreated()->json('id');

        Sanctum::actingAs($rep);
        // His sales list stays his own.
        $this->assertSame([$mine], collect($this->getJson('/api/v1/sales')->json('data'))->pluck('id')->all());
        // Every sale is made out to a customer now, and a receipt belongs to the customer it was made out to, so he
        // can open another rep's sale to print it again. What he still cannot do is touch the money on it.
        $this->getJson("/api/v1/sales/{$theirs}")->assertOk();
        $this->postJson("/api/v1/sales/{$theirs}/payments", ['method' => 'cash', 'amount' => 1])->assertNotFound();
        $this->getJson('/api/v1/dashboard/summary')->assertOk()->assertJsonPath('sales', null);
        $this->getJson('/api/v1/field/me')->assertOk()->assertJsonPath('report.totals.sold', 6)->assertJsonPath('van.id', $van->id);
    }

    // ---- checking back in ----

    public function test_check_in_returns_the_leftovers_and_clears_the_van(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 4);                                   // 48 bottles out
        $this->sellFromVan($rep, $van, 12);                      // 12 sold, 600,000 cash taken
        $tripId = DB::table('trips')->value('id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 720_000,
            'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 36]],
        ])->assertOk()
            ->assertJsonPath('trip.status', 'closed')->assertJsonPath('totals.returned', 36)->assertJsonPath('totals.shortage', 0)
            ->assertJsonPath('money.cash_expected', 720_000)->assertJsonPath('money.cash_variance', 0);

        $this->assertSame(0, $this->onHand($van->id));
        $this->assertSame(108, $this->onHand($this->w1->id));    // 120 - 12 sold
        $this->assertSame(5_400_000, $this->net('inventory'));
        $this->getJson('/api/v1/reports/inventory-reconciliation')->assertJsonPath('reconciled', true);

        // the van is free for the next trip
        $this->issue($rep, 1)->assertCreated();
        $this->assertSame(2, DB::table('trips')->count());
    }

    public function test_stock_that_does_not_come_back_is_written_off_as_a_shortage_and_cash_variance_is_recorded(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 4);
        $this->sellFromVan($rep, $van, 12);
        $tripId = DB::table('trips')->value('id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 670_000,
            'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 30]],   // 6 never came back
        ])->assertOk()
            ->assertJsonPath('totals.shortage', 6)->assertJsonPath('money.cash_expected', 720_000)
            ->assertJsonPath('money.cash_handed_in', 670_000)->assertJsonPath('money.cash_variance', -50_000);

        $this->assertSame(0, $this->onHand($van->id));
        $this->assertSame(102, $this->onHand($this->w1->id));
        // 6 bottles at 50,000 kobo each leave inventory and land in the adjustment (loss) account
        $this->assertSame(5_100_000, $this->net('inventory'));
        $this->assertSame(300_000, $this->net('inventory_adjustment'));
        $this->getJson('/api/v1/reports/inventory-reconciliation')->assertJsonPath('reconciled', true);
    }

    public function test_a_trip_shortage_raises_a_pending_staff_charge_for_the_rep_at_selling_price(): void
    {
        [$rep, $van] = $this->rep();
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/employees/from-user', ['user_id' => $rep->id, 'basic_salary' => 10_000_000])->assertCreated();

        $this->issue($rep, 1);                                   // 12 bottles
        $tripId = DB::table('trips')->value('id');
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 0,
            'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 9]],   // 3 missing
        ])->assertOk()->assertJsonPath('totals.shortage', 3);

        $charge = DB::table('staff_charges')->first();
        $this->assertNotNull($charge);
        $this->assertSame('shortage', $charge->reason);
        $this->assertSame('pending', $charge->status);
        $this->assertSame(3, (int) $charge->quantity);
        $this->assertSame(3 * 60_000, (int) $charge->amount);    // 600 naira a bottle
    }

    public function test_a_shortage_for_a_rep_who_is_not_on_the_payroll_just_closes_the_trip(): void
    {
        [$rep] = $this->rep();
        $this->issue($rep, 1);
        $tripId = DB::table('trips')->value('id');
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 0, 'returns' => [],
        ])->assertOk();

        $this->assertSame(0, DB::table('staff_charges')->count());
    }

    public function test_damaged_returns_go_to_damaged_stock_and_are_written_off(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1);                                   // 12 bottles
        $tripId = DB::table('trips')->value('id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 0,
            'returns' => [
                ['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 10],
                ['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 2, 'status' => 'damaged'],
            ],
        ])->assertOk()->assertJsonPath('totals.returned', 10)->assertJsonPath('totals.damaged', 2)->assertJsonPath('totals.shortage', 0);

        $this->assertSame(118, $this->onHand($this->w1->id));
        $this->assertSame(2, $this->onHand($this->w1->id, 'damaged'));
        $this->assertSame(100_000, $this->net('inventory_adjustment'));
        $this->getJson('/api/v1/reports/inventory-reconciliation')->assertJsonPath('reconciled', true);
    }

    public function test_a_part_return_keeps_the_trip_open_and_cannot_return_more_than_the_van_holds(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1);
        $tripId = DB::table('trips')->value('id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 13]],
        ])->assertStatus(422);

        $this->postJson("/api/v1/trips/{$tripId}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 5]],
        ])->assertOk()->assertJsonPath('trip.status', 'open')->assertJsonPath('totals.with_rep', 7);

        $this->assertSame(7, $this->onHand($van->id));
    }

    public function test_closing_needs_the_cash_figure_and_a_closed_trip_cannot_be_reused(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1);
        $tripId = DB::table('trips')->value('id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", ['close' => true])->assertStatus(422);

        $this->postJson("/api/v1/trips/{$tripId}/check-in", ['close' => true, 'cash_handed_in' => 0, 'to_warehouse_id' => $this->w1->id,
            'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 12]]])->assertOk();
        $this->postJson("/api/v1/trips/{$tripId}/check-in", ['close' => true, 'cash_handed_in' => 0])->assertStatus(422);

        $this->sellFromVan($rep, $van, 1, [['method' => 'cash', 'amount' => 60_000]])->assertStatus(422);   // no open trip any more
    }

    public function test_a_trip_sale_cannot_be_voided_after_check_in_and_cash_taken_after_the_trip_is_not_counted(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1);
        $saleId = $this->sellFromVan($rep, $van, 2, [['method' => 'cash', 'amount' => 120_000]])->assertCreated()->json('id');
        $tripId = DB::table('trips')->value('id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/trips/{$tripId}/check-in", ['close' => true, 'cash_handed_in' => 120_000, 'to_warehouse_id' => $this->w1->id,
            'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 10]]])->assertOk()->assertJsonPath('money.cash_variance', 0);

        $this->postJson("/api/v1/sales/{$saleId}/void", ['reason' => 'mistake'])->assertStatus(422);
    }

    public function test_a_salesperson_with_stock_out_cannot_be_disabled(): void
    {
        [$rep] = $this->rep();
        $this->issue($rep, 1);

        Sanctum::actingAs($this->owner);
        $this->putJson("/api/v1/reps/{$rep->id}", ['is_active' => false])->assertStatus(422);
    }

    public function test_credit_sales_from_the_van_are_not_counted_as_cash_to_hand_in(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 2);

        Sanctum::actingAs($this->owner);
        $customer = $this->postJson('/api/v1/customers', ['name' => 'Mama Ngozi', 'phone' => '08031230000', 'address' => 'Market Rd', 'credit_limit' => 1_000_000])->assertCreated()->json('id');

        $this->sellFromVan($rep, $van, 12, [['method' => 'cash', 'amount' => 200_000]], ['customer_id' => $customer])->assertCreated()->assertJsonPath('balance_due', 520_000);
        $this->sellFromVan($rep, $van, 2, [['method' => 'transfer', 'amount' => 120_000]])->assertCreated();

        Sanctum::actingAs($this->owner);
        $tripId = DB::table('trips')->value('id');
        $this->getJson("/api/v1/trips/{$tripId}")
            ->assertJsonPath('money.sales', 840_000)->assertJsonPath('money.cash', 200_000)->assertJsonPath('money.transfer', 120_000)
            ->assertJsonPath('money.on_credit', 520_000)->assertJsonPath('money.cash_expected', 200_000);
    }

    // ---- terminals on the van, transfers, credit ----

    private function terminal(string $name, array $extra = []): int
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson('/api/v1/pos-terminals', ['name' => $name, 'provider' => 'Moniepoint', ...$extra])->assertCreated()->json('id');
    }

    private function bankAccount(string $code, string $name): int
    {
        return \App\Modules\Accounting\Models\Account::withoutGlobalScopes()->create([
            'store_id' => $this->store->id, 'code' => $code, 'name' => $name, 'type' => 'asset', 'is_system' => false, 'is_active' => true,
        ])->id;
    }

    private function netOf(int $accountId): int
    {
        return (int) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $accountId)->where('e.status', 'posted')->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) AS n')->value('n');
    }

    public function test_a_terminal_handed_over_with_the_load_is_the_one_the_rep_uses(): void
    {
        [$rep, $van] = $this->rep();
        $van_pos = $this->terminal('Van POS');
        $counter = $this->terminal('Counter');

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/trips/issue', [
            'rep_id' => $rep->id, 'from_warehouse_id' => $this->w1->id, 'pos_terminal_id' => $van_pos,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 4]],
        ])->assertCreated()->assertJsonPath('terminal.name', 'Van POS');

        $this->assertSame($rep->id, \App\Modules\Sales\Models\PosTerminal::withoutGlobalScopes()->find($van_pos)->assigned_user_id);

        // The rep names no machine: the one they carry is used. Naming another is refused.
        $sale = $this->sellFromVan($rep, $van, 12, [['method' => 'pos', 'amount' => 720_000]])->assertCreated();
        $this->assertSame($van_pos, $sale->json('payments.0.pos_terminal_id'));
        $this->sellFromVan($rep, $van, 12, [['method' => 'pos', 'amount' => 720_000, 'pos_terminal_id' => $counter]])->assertUnprocessable();

        // The phone is told about only that machine.
        Sanctum::actingAs($rep);
        $this->getJson('/api/v1/field/bootstrap')->assertOk()->assertJsonCount(1, 'catalogue.terminals')->assertJsonPath('catalogue.terminals.0.name', 'Van POS');
    }

    public function test_a_machine_with_someone_else_cannot_be_handed_over(): void
    {
        [$musa] = $this->rep();
        [$ade, $adeVan] = $this->rep('ade@a.test');
        $t = $this->terminal('Van POS');

        Sanctum::actingAs($this->owner);
        $load = fn (User $r, int $term) => $this->postJson('/api/v1/trips/issue', [
            'rep_id' => $r->id, 'from_warehouse_id' => $this->w1->id, 'pos_terminal_id' => $term,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
        ]);

        $load($musa, $t)->assertCreated();
        $load($ade, $t)->assertUnprocessable()->assertJsonValidationErrors(['pos_terminal_id']);
    }

    public function test_a_transfer_names_where_the_money_went(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 4);
        $gtb = $this->bankAccount('1030', 'GTB Savings');
        $moniepoint = $this->bankAccount('1040', 'Moniepoint Settlement');
        $vanPos = $this->terminal('Van POS', ['account_id' => $moniepoint]);

        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/trips/issue', [
            'rep_id' => $rep->id, 'from_warehouse_id' => $this->w1->id, 'pos_terminal_id' => $vanPos,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
        ])->assertCreated();

        // Into another account from the list
        $r = $this->sellFromVan($rep, $van, 12, [['method' => 'transfer', 'amount' => 720_000, 'transfer_to' => 'account', 'account_id' => $gtb]])->assertCreated();
        $this->assertSame('account', $r->json('payments.0.transfer_to'));
        $this->assertSame(720_000, $this->netOf($gtb));

        // Into the POS machine's own account
        $this->sellFromVan($rep, $van, 12, [['method' => 'transfer', 'amount' => 720_000, 'transfer_to' => 'pos']])->assertCreated();
        $this->assertSame(720_000, $this->netOf($moniepoint));

        // "Another account" must be named, and must be one of the listed accounts (not, say, receivables)
        $this->sellFromVan($rep, $van, 12, [['method' => 'transfer', 'amount' => 720_000, 'transfer_to' => 'account']])->assertUnprocessable();
        $receivables = \App\Modules\Accounting\Models\Account::withoutGlobalScopes()->where('store_id', $this->store->id)->where('role', 'receivables')->value('id');
        $this->sellFromVan($rep, $van, 12, [['method' => 'transfer', 'amount' => 720_000, 'transfer_to' => 'account', 'account_id' => $receivables]])->assertUnprocessable();

        // The phone gets the list to choose from
        Sanctum::actingAs($rep);
        $names = collect($this->getJson('/api/v1/field/bootstrap')->assertOk()->json('catalogue.transfer_accounts'))->pluck('name');
        $this->assertTrue($names->contains('GTB Savings'));
        $this->assertFalse($names->contains('Trade Receivables'));
    }

    public function test_a_credit_sale_is_settled_later_by_the_rep_or_the_office(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 4);
        $gtb = $this->bankAccount('1030', 'GTB Savings');

        Sanctum::actingAs($this->owner);
        $customer = $this->postJson('/api/v1/customers', ['name' => 'Mama Ngozi', 'phone' => '08031239999', 'address' => 'Market Rd', 'credit_limit' => 5_000_000])->assertCreated()->json('id');

        // Nothing paid now: it goes on the customer's account
        $sale = $this->sellFromVan($rep, $van, 12, [], ['customer_id' => $customer])->assertCreated()->assertJsonPath('payment_status', 'unpaid')->assertJsonPath('balance_due', 720_000)->json('id');

        // The rep confirms part of the money, then the office confirms the rest
        Sanctum::actingAs($rep);
        $this->postJson("/api/v1/sales/{$sale}/payments", ['method' => 'cash', 'amount' => 200_000])->assertOk()->assertJsonPath('payment_status', 'partial');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/sales/{$sale}/payments", ['method' => 'transfer', 'amount' => 520_000, 'transfer_to' => 'account', 'account_id' => $gtb])
            ->assertOk()->assertJsonPath('payment_status', 'paid')->assertJsonPath('balance_due', 0)->assertJsonPath('payments.1.account.name', 'GTB Savings');
        $this->assertSame(520_000, $this->netOf($gtb));
    }

    public function test_a_customer_needs_a_phone_and_an_address_and_can_join_groups(): void
    {
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/customers', ['name' => 'No Phone', 'address' => 'Somewhere'])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
        $this->postJson('/api/v1/customers', ['name' => 'No Address', 'phone' => '08030001111'])->assertUnprocessable()->assertJsonValidationErrors(['address']);

        $group = $this->postJson('/api/v1/customer-groups', ['name' => 'Ikeja route', 'kind' => 'route'])->assertCreated()->json('id');
        $id = $this->postJson('/api/v1/customers', ['name' => 'Full', 'phone' => '08030001112', 'address' => '4 Allen Ave', 'group_ids' => [$group]])->assertCreated()->json('id');

        $this->assertDatabaseHas('customer_group_members', ['customer_group_id' => $group, 'customer_id' => $id]);
    }

    public function test_a_salesperson_carries_every_customer_and_can_still_work_a_route(): void
    {
        Sanctum::actingAs($this->owner);
        $ikeja = $this->postJson('/api/v1/customer-groups', ['name' => 'Ikeja route', 'kind' => 'route'])->assertCreated()->json('id');
        $lekki = $this->postJson('/api/v1/customer-groups', ['name' => 'Lekki route', 'kind' => 'route'])->assertCreated()->json('id');
        $a = $this->postJson('/api/v1/customers', ['name' => 'Ikeja Shop', 'phone' => '08030000001', 'address' => '1 Allen', 'group_ids' => [$ikeja]])->assertCreated()->json('id');
        $b = $this->postJson('/api/v1/customers', ['name' => 'Lekki Shop', 'phone' => '08030000002', 'address' => '2 Admiralty', 'group_ids' => [$lekki]])->assertCreated()->json('id');

        [$rep] = $this->rep();
        $this->putJson("/api/v1/reps/{$rep->id}", ['route_ids' => [$ikeja]])->assertOk();
        $this->issue($rep)->assertCreated();

        Sanctum::actingAs($rep);
        $boot = $this->getJson('/api/v1/field/bootstrap')->assertOk();

        // His phone carries every customer, his own round's and the other man's alike: a route says who he normally
        // calls on, not who he may serve. So there is nothing further left for him to load.
        $this->assertSame([$a, $b], collect($boot->json('customers'))->pluck('id')->sort()->values()->all());
        $this->assertSame(['Ikeja route'], collect($boot->json('routes'))->pluck('name')->all());
        $this->assertSame([], $boot->json('other_routes'));

        // Asking for one round still narrows the list, for working through a day in order.
        $this->assertSame([$b], collect($this->getJson("/api/v1/field/customers?route_id={$lekki}")->assertOk()->json('customers'))->pluck('id')->all());
        $this->assertCount(2, $this->getJson('/api/v1/field/customers?route_id=all')->assertOk()->json('customers'));

        // A customer the rep adds joins the rep's own route.
        $this->postJson('/api/v1/field/sync', ['items' => [['type' => 'customer', 'client_ref' => 'c-new-1', 'data' => ['name' => 'New Kiosk', 'phone' => '08030000003', 'address' => '3 Obafemi']]]])->assertOk();
        $new = \App\Modules\Sales\Models\Customer::withoutGlobalScopes()->where('client_ref', 'c-new-1')->value('id');
        $this->assertDatabaseHas('customer_group_members', ['customer_group_id' => $ikeja, 'customer_id' => $new]);
    }

    public function test_targets_pay_full_partial_or_no_reward_and_land_on_the_payslip(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 4)->assertCreated();
        $period = now()->format('Y-m');

        Sanctum::actingAs($this->owner);
        // 30 bottles for a N10,000 reward.
        $this->postJson('/api/v1/targets', ['period' => $period, 'user_ids' => [$rep->id], 'product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 30, 'reward_type' => 'flat', 'reward_amount' => 1_000_000])->assertCreated();
        // Someone who is not a salesperson cannot be given a target.
        $this->postJson('/api/v1/targets', ['period' => $period, 'user_ids' => [$this->owner->id], 'product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 30, 'reward_type' => 'flat', 'reward_amount' => 1])->assertUnprocessable();

        // 24 of 30 = 80%: the default rules pay half.
        $this->sellFromVan($rep, $van, 24, [['method' => 'cash', 'amount' => 1_440_000]])->assertCreated();
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/v1/targets?period={$period}")->assertOk()
            ->assertJsonPath('reps.0.targets.0.percent', 80)->assertJsonPath('reps.0.targets.0.payout_percent', 50)->assertJsonPath('reps.0.reward_total', 500_000);

        // The reward goes on the payslip as its own line, outside basic pay.
        $this->postJson('/api/v1/employees/from-user', ['user_id' => $rep->id, 'basic_salary' => 10_000_000])->assertCreated();
        $run = $this->postJson('/api/v1/payroll-runs', ['period' => $period])->assertCreated()->assertJsonPath('total_gross', 10_500_000)->json('id');
        $slip = $this->getJson("/api/v1/payroll-runs/{$run}")->assertOk()->json('payslips.0');
        $this->assertSame(10_000_000, $slip['basic']);
        $this->assertTrue(collect($slip['lines'])->contains(fn ($l) => $l['source'] === 'target' && $l['amount'] === 500_000));

        // Selling the rest takes them to 100%: the whole reward.
        $this->sellFromVan($rep, $van, 6, [['method' => 'cash', 'amount' => 360_000]])->assertCreated();
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/payroll-runs/{$run}/recalculate")->assertOk()->assertJsonPath('total_gross', 11_000_000);

        // The reward can instead be a percentage of the person's salary or of a fixed amount, and a target can cover every product.
        $this->postJson('/api/v1/targets', ['period' => $period, 'user_ids' => [$rep->id], 'product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 30, 'reward_type' => 'salary_percent', 'reward_percent' => 5])->assertCreated();
        $this->getJson("/api/v1/targets?period={$period}")->assertJsonPath('reps.0.targets.0.reward_full', 500_000);   // 5% of N100,000
        $this->postJson('/api/v1/targets', ['period' => $period, 'user_ids' => [$rep->id], 'product_id' => $this->coke->id, 'unit_id' => $this->bottle, 'quantity' => 30, 'reward_type' => 'fixed_percent', 'reward_percent' => 10, 'reward_base' => 2_000_000])->assertCreated();
        $this->getJson("/api/v1/targets?period={$period}")->assertJsonPath('reps.0.targets.0.reward_full', 200_000);
        $this->postJson('/api/v1/targets', ['period' => $period, 'user_ids' => [$rep->id], 'all_products' => true, 'target_amount' => 1_000_000, 'reward_type' => 'flat', 'reward_amount' => 300_000])->assertCreated();
        $all = collect($this->getJson("/api/v1/targets?period={$period}")->json('reps.0.targets'))->firstWhere('all_products', true);
        $this->assertSame(1_800_000, $all['achieved_base']);   // 30 bottles sold, in kobo
        $this->assertSame(100.0, (float) min(100, $all['percent']));
        $this->postJson('/api/v1/targets', ['period' => $period, 'user_ids' => [$rep->id], 'reward_type' => 'flat', 'reward_amount' => 1])->assertUnprocessable();

        // Below the lowest level nothing is paid; the levels can be changed.
        $this->putJson('/api/v1/target-rules', ['tiers' => [['min' => 100, 'pays' => 100], ['min' => 90, 'pays' => 60]], 'pay_lag' => 0])->assertOk();
        $this->getJson("/api/v1/targets?period={$period}")->assertJsonPath('rules.tiers.1.min', 90);
    }

    /**
     * Imprest a driver was given has to be spendable, and the spending has to turn up on the expenses page.
     *
     * A driver out on the road hands in receipts; the office enters them against that driver's trip. Until now
     * only the driver's own phone could do it, so imprest handed out at the depot could never be spent down and
     * nothing about it appeared under expenses at all.
     */
    /**
     * The driver spends the running money himself.
     *
     * His trip page showed Given / Spent / Left and nothing else, so there was no way for him to say where the money
     * went: the office had to key it in for him. He posts it the same way, and it comes off the same float.
     */
    public function test_a_van_salesman_records_what_he_spent_out_of_his_own_imprest(): void
    {
        [$rep, $van] = $this->rep('musa.spends@a.test');
        $trip = $this->issue($rep)->assertCreated()->json('trip.id');

        Sanctum::actingAs($this->owner);
        $category = DB::table('expense_categories')->where('store_id', $this->store->id)->value('id');
        $this->postJson("/api/v1/trips/{$trip}/imprest", ['amount' => 2_000_000, 'method' => 'cash'])->assertSuccessful();

        // The driver himself, from his own phone.
        Sanctum::actingAs($rep);
        $expense = $this->postJson('/api/v1/expenses', [
            'category_id' => $category, 'amount' => 600_000, 'method' => 'imprest', 'trip_id' => $trip,
            'paid_to' => 'Park ticket',
        ])->assertCreated()->json();

        $this->assertSame('imprest', $expense['method'], 'what a driver spends on the road comes out of his imprest');

        // It comes off his float, and the office can see it did.
        Sanctum::actingAs($this->owner);
        $this->assertSame(1_400_000, collect($this->getJson('/api/v1/imprests/open-trips')->assertOk()->json('data'))
            ->firstWhere('id', $trip)['balance']);
        $this->assertSame('imprest', collect($this->getJson('/api/v1/expenses')->assertOk()->json('data'))
            ->firstWhere('id', $expense['id'])['method']);
    }

    /**
     * The "imprest out with drivers" card, and the breakdown behind it.
     *
     * The card used to add up every imprest ever issued, so it only ever grew: a depot that had handed out running
     * money all year was told that was all still in drivers' pockets, long after every trip had closed and been
     * settled. It is what is actually out: unspent float on trips still open.
     */
    public function test_imprest_out_with_drivers_is_what_is_still_out_and_says_who_has_it(): void
    {
        [$rep, $van] = $this->rep('musa.holds@a.test');
        $trip = $this->issue($rep)->assertCreated()->json('trip.id');

        Sanctum::actingAs($this->owner);
        $category = DB::table('expense_categories')->where('store_id', $this->store->id)->value('id');
        $this->postJson("/api/v1/trips/{$trip}/imprest", ['amount' => 2_000_000, 'method' => 'cash'])->assertSuccessful();
        $this->postJson('/api/v1/expenses', ['category_id' => $category, 'amount' => 600_000, 'method' => 'imprest',
            'trip_id' => $trip, 'paid_to' => 'Diesel'])->assertCreated();

        $out = fn () => $this->getJson('/api/v1/imprests/out')->assertOk()->json();
        $range = 'from='.now()->startOfMonth()->toDateString().'&to='.now()->toDateString();
        $card = fn () => $this->getJson("/api/v1/overview?{$range}")->assertOk()->json('fleet.imprest_issued');

        // 20,000 given, 6,000 spent: 14,000 is still in his hands, and that is what the card shows.
        $this->assertSame(1_400_000, $card());

        $rows = $out()['data'];
        $this->assertCount(1, $rows);
        $this->assertSame($rep->name, $rows[0]['driver'], 'the breakdown names who is holding it');
        $this->assertSame([$this->owner->name], $rows[0]['issued_by'], 'and who handed it over');
        $this->assertSame(2_000_000, $rows[0]['issued']);
        $this->assertSame(600_000, $rows[0]['spent']);
        $this->assertSame(1_400_000, $rows[0]['balance']);

        // The breakdown adds up to the card, which is the whole point of being able to open it.
        $this->assertSame($card(), $out()['total']);

        // Once the trip is closed and he has handed the rest back, nothing is out with him any more.
        $this->postJson("/api/v1/trips/{$trip}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 0, 'imprest_returned' => 1_400_000,
        ])->assertOk()->assertJsonPath('trip.status', 'closed');
        $this->assertSame(0, $card(), 'a settled trip is not money out with a driver');
        $this->assertCount(0, $out()['data']);
    }

    /**
     * Taking running money back off a driver before the trip closes.
     *
     * Until now check-in was the only moment it could come off him, so a driver who handed back what he did not need
     * at midday left the office holding cash that was on nobody's books. It is taken back here, and check-in settles
     * only what is still left.
     */
    public function test_running_money_can_be_taken_back_off_a_driver_mid_trip(): void
    {
        [$rep, $van] = $this->rep('musa.handsback@a.test');
        $trip = $this->issue($rep)->assertCreated()->json('trip.id');

        Sanctum::actingAs($this->owner);
        $category = DB::table('expense_categories')->where('store_id', $this->store->id)->value('id');
        $this->postJson("/api/v1/trips/{$trip}/imprest", ['amount' => 2_000_000, 'method' => 'cash'])->assertSuccessful();
        $this->postJson('/api/v1/expenses', ['category_id' => $category, 'amount' => 500_000, 'method' => 'imprest',
            'trip_id' => $trip, 'paid_to' => 'Diesel'])->assertCreated();

        $row = fn () => collect($this->getJson('/api/v1/imprests')->assertOk()->json('data'))->firstWhere('trip_id', $trip);

        // 20,000 given, 5,000 spent: he is holding 15,000.
        $this->assertSame(1_500_000, $row()['balance']);
        $this->assertSame('holding', $row()['status']);
        $this->assertTrue($row()['can_collect']);

        // He hands 10,000 back at the depot.
        $this->postJson("/api/v1/trips/{$trip}/imprest/collect", ['amount' => 1_000_000, 'method' => 'cash', 'note' => 'Handed in at the depot'])
            ->assertCreated()->assertJsonPath('amount', 1_000_000);

        $after = $row();
        $this->assertSame(1_000_000, $after['returned']);
        $this->assertSame(500_000, $after['balance'], 'he is left holding the rest');
        $this->assertCount(1, $after['hand_backs']);
        $this->assertSame($this->owner->name, $after['hand_backs'][0]['received_by'], 'who took the money is on the record');

        // He cannot hand back more than he is holding.
        $this->postJson("/api/v1/trips/{$trip}/imprest/collect", ['amount' => 600_000, 'method' => 'cash'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');

        // Check-in settles only what is still with him, and the trip records everything he handed back.
        $this->postJson("/api/v1/trips/{$trip}/check-in", [
            'to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 0, 'imprest_returned' => 500_000,
        ])->assertOk()->assertJsonPath('trip.status', 'closed');

        $this->assertSame(1_500_000, (int) DB::table('trips')->where('id', $trip)->value('imprest_returned'),
            'the trip shows both hand-backs, not just the one at check-in');
        $this->assertSame(0, (int) DB::table('trips')->where('id', $trip)->value('imprest_unreturned'));

        // And the books hold the money, not the driver.
        $imprest = DB::table('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.role', 'imprest')->selectRaw('SUM(journal_lines.debit) - SUM(journal_lines.credit) as bal')->value('bal');
        $this->assertSame(0, (int) $imprest, 'nothing is left sitting on the driver imprest account');

        // Nothing is out any more, and a closed trip cannot have money taken off it.
        $this->assertSame('closed', $row()['status']);
        $this->assertFalse($row()['can_collect']);
        $this->postJson("/api/v1/trips/{$trip}/imprest/collect", ['amount' => 100, 'method' => 'cash'])->assertStatus(422);
    }

    public function test_the_office_can_spend_a_drivers_imprest_and_it_shows_under_expenses(): void
    {
        [$rep] = $this->rep('musa.imprest@a.test');
        $trip = $this->issue($rep)->assertCreated()->json('trip.id');

        Sanctum::actingAs($this->owner);
        $category = DB::table('expense_categories')->where('store_id', $this->store->id)->value('id');

        // Before any imprest is given there is nothing to spend.
        $this->postJson('/api/v1/expenses', ['category_id' => $category, 'amount' => 500_000, 'method' => 'imprest',
            'trip_id' => $trip, 'branch_id' => $this->w1->branch_id])->assertStatus(422)
            ->assertJsonPath('errors.trip_id.0', fn ($m) => str_contains((string) $m, 'No imprest was given'));

        // 20,000 given to the driver for the trip.
        $this->postJson("/api/v1/trips/{$trip}/imprest", ['amount' => 2_000_000, 'method' => 'cash'])->assertSuccessful();

        // The office can see whose imprest is still unspent, and how much is left.
        $open = collect($this->getJson('/api/v1/imprests/open-trips')->assertOk()->json('data'))->firstWhere('id', $trip);
        $this->assertSame('Musa', $open['driver']);
        $this->assertSame(2_000_000, $open['balance']);

        // The office enters 7,500 the driver spent on loading.
        $expense = $this->postJson('/api/v1/expenses', ['category_id' => $category, 'amount' => 750_000, 'method' => 'imprest',
            'trip_id' => $trip, 'paid_to' => 'Loading boys', 'branch_id' => $this->w1->branch_id])->assertCreated()->json();
        $this->assertSame('imprest', $expense['method']);

        // It comes off the driver's float.
        $this->assertSame(1_250_000, collect($this->getJson('/api/v1/imprests/open-trips')->assertOk()->json('data'))
            ->firstWhere('id', $trip)['balance']);

        // And it is on the expenses page, which is where it was missing before, named as the driver's imprest.
        $onPage = collect($this->getJson('/api/v1/expenses')->assertOk()->json('data'))->firstWhere('id', $expense['id']);
        $this->assertNotNull($onPage, 'an imprest expense belongs on the expenses page');
        $this->assertSame('imprest', $onPage['method']);
        $this->assertSame('Musa', $onPage['trip']['rep']['name'], 'and it says whose imprest it came out of');
        $this->assertContains($expense['id'], array_column($this->getJson("/api/v1/expenses?trip_id={$trip}")->assertOk()->json('data'), 'id'));

        // The money came off the imprest account, not the till.
        $this->assertSame(750_000, (int) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.posting_key', "expense:{$expense['id']}")
            ->where('accounts.code', '1400')->sum('journal_lines.credit'));

        // A closed trip is settled, so nothing more can be charged to it.
        $this->postJson("/api/v1/trips/{$trip}/check-in", ['close' => true, 'cash_handed_in' => 0, 'imprest_returned' => 1_250_000])->assertSuccessful();
        $this->postJson('/api/v1/expenses', ['category_id' => $category, 'amount' => 100_000, 'method' => 'imprest',
            'trip_id' => $trip, 'branch_id' => $this->w1->branch_id])->assertStatus(422)
            ->assertJsonPath('errors.trip_id.0', fn ($m) => str_contains((string) $m, 'closed'));
    }

    /**
     * The whole of a transfer goes onto a van salesman in one go.
     *
     * The main warehouse sends stock to the other branch and the driver carries it there, so the branch was then
     * loading the very same goods onto the very same driver, product by product. One action does the lot.
     */
    public function test_a_transfer_can_be_loaded_onto_a_van_salesman_in_one_go(): void
    {
        [$rep, $van] = $this->rep('jeje.driver@a.test');
        Sanctum::actingAs($this->owner);

        // A second warehouse to send the goods to, in the same branch as the van.
        $to = Warehouse::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $van->branch_id,
            'name' => 'Jeje store', 'code' => 'JJW', 'type' => 'standard', 'is_active' => true]);

        $transfer = $this->postJson('/api/v1/stock-transfers', [
            'from_warehouse_id' => $this->w1->id, 'to_warehouse_id' => $to->id,
            'lines' => [['product_id' => $this->coke->id, 'quantity' => 120]],
        ])->assertCreated()->json();

        // One call puts the entire transfer on his van.
        $report = $this->postJson("/api/v1/stock-transfers/{$transfer['id']}/load-van", ['rep_id' => $rep->id])
            ->assertCreated()->json();

        $this->assertSame(120, (int) collect($report['lines'])->firstWhere('product_id', $this->coke->id)['issued'],
            'everything on the transfer is on the van');
        $this->assertSame(0, (int) DB::table('stock_balances')->where('warehouse_id', $to->id)
            ->where('product_id', $this->coke->id)->sum('quantity'), 'and it has left the receiving warehouse');

        // He can sell it straight away.
        Sanctum::actingAs($rep);
        $this->sellFromVan($rep, $van, 12, [['method' => 'cash', 'amount' => 720_000]])->assertCreated();

        // And it cannot be loaded a second time.
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/stock-transfers/{$transfer['id']}/load-van", ['rep_id' => $rep->id])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'already gone onto a van'));
    }

    /**
     * Selling on credit needs nobody's say-so.
     *
     * Credit sales used to be held at "awaiting approval" until someone decided on them. The goods had already gone
     * out by then and nobody was watching the queue, so the flag did nothing but sit on the sale. Selling on credit
     * is the thing the depot needs to be able to do; the customer's credit limit is what holds it in check.
     */
    public function test_a_credit_sale_goes_through_without_waiting_to_be_approved(): void
    {
        [$rep, $van] = $this->rep('credit.driver@a.test');
        $this->issue($rep)->assertCreated();

        // Half paid, so half is owed — and it still goes straight through.
        $sale = $this->sellFromVan($rep, $van, 12, [['method' => 'cash', 'amount' => 360_000]])->assertCreated()->json();
        $this->assertSame('approved', $sale['approval_status'], 'credit does not wait on anyone');

        $paid = $this->sellFromVan($rep, $van, 6, [['method' => 'cash', 'amount' => 360_000]])->assertCreated()->json();
        $this->assertSame('approved', $paid['approval_status']);

        // Nothing is left sitting in a queue for somebody to clear.
        Sanctum::actingAs($this->owner);
        $this->assertSame([], array_column($this->getJson('/api/v1/sales?approval_status=pending')->assertOk()->json('data'), 'id'));
    }
}
