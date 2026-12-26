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
 * Fixing mistakes around van sales: wrong load, wrong customer; and what the till and the van each get to see.
 * Salespeople and their vans. Money in these tests is kobo. One crate costs 6,000 naira (600,000 kobo) and sells for 6,200 naira (620,000 kobo);
 * a crate holds 12 bottles, a bottle sells for 600 naira (60,000 kobo).
 */
class VanCorrectionsTest extends TestCase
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


    public function test_stock_loaded_by_mistake_comes_off_the_van_and_counts_as_never_issued(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 4)->assertCreated()->json('trip.id');
        $this->sellFromVan($rep, $van, 12)->assertCreated(); // 1 crate sold, 3 left on the van

        Sanctum::actingAs($this->owner);
        // More than is left: refused.
        $this->postJson("/api/v1/trips/{$trip}/unload", ['to_warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 4]]])
            ->assertStatus(422)->assertJsonValidationErrors('lines.0.quantity');

        $r = $this->postJson("/api/v1/trips/{$trip}/unload", ['to_warehouse_id' => $this->w1->id, 'reason' => 'Loaded too many', 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]]])
            ->assertOk()->json();

        $line = collect($r['lines'])->firstWhere('product_id', $this->coke->id);
        $this->assertSame(24, $line['issued']);     // 4 crates loaded, 2 taken off = 2 crates issued
        $this->assertSame(12, $line['with_rep']);   // 1 crate still with them
        $this->assertSame(0, $line['returned']);    // not a return
        $this->assertSame(12, $this->onHand($van->id));
        $this->assertSame(120 - 48 + 24, $this->onHand($this->w1->id));
        $this->assertSame('unload', collect($r['loads'])->last()['kind']);
    }

    public function test_a_sale_moves_to_the_right_customer_with_what_it_owes(): void
    {
        Sanctum::actingAs($this->owner);
        $wrong = Customer::create(['store_id' => $this->store->id, 'name' => 'Gloria A', 'type' => 'retail', 'credit_limit' => 10_000_000]);
        $right = Customer::create(['store_id' => $this->store->id, 'name' => 'Gloria B', 'type' => 'retail', 'credit_limit' => 0]);
        $sale = $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id, 'customer_id' => $wrong->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 20_000]]])->assertCreated()->json();

        // B is cash-only, so cannot take over what is still owed; walk-in cannot either.
        $this->postJson("/api/v1/sales/{$sale['id']}/customer", ['customer_id' => $right->id])->assertStatus(422);
        $this->postJson("/api/v1/sales/{$sale['id']}/customer", ['customer_id' => null])->assertStatus(422);

        $right->update(['credit_limit' => 10_000_000]);
        $this->postJson("/api/v1/sales/{$sale['id']}/customer", ['customer_id' => $right->id, 'reason' => 'Wrong Gloria'])->assertOk()->assertJsonPath('customer.id', $right->id);
        $this->assertSame(0, Customer::outstanding([$wrong->id])[$wrong->id] ?? 0);
        $this->assertSame(600_000, Customer::outstanding([$right->id])[$right->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'sale.customer_changed', 'auditable_id' => $sale['id']]);
    }

    public function test_a_customers_orders_show_whatever_warehouse_is_picked(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 2)->assertCreated();
        Sanctum::actingAs($this->owner);
        $c = Customer::create(['store_id' => $this->store->id, 'name' => 'Gloria', 'type' => 'retail', 'credit_limit' => 0]);
        $this->sellFromVan($rep, $van, 12, [['method' => 'cash', 'amount' => 720_000]], ['customer_id' => $c->id])->assertCreated();

        Sanctum::actingAs($this->owner);
        // The depot warehouse is picked in the switcher; the van sale still shows on the customer.
        $this->withHeaders(['X-Warehouse-Id' => (string) $this->w1->id])->getJson("/api/v1/sales?customer_id={$c->id}")->assertOk()->assertJsonPath('total', 1);
        $this->withHeaders(['X-Warehouse-Id' => (string) $this->w1->id])->getJson('/api/v1/sales')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_the_till_lists_depot_machines_and_the_van_sees_its_own_stock_and_account(): void
    {
        [$rep, $van] = $this->rep();
        Sanctum::actingAs($this->owner);
        $bank = Account::create(['store_id' => $this->store->id, 'code' => '1015', 'name' => 'Moniepoint van', 'type' => 'asset', 'is_bank' => true, 'is_active' => true, 'bank_name' => 'Moniepoint', 'account_number' => '8123456789']);
        $depot = $this->postJson('/api/v1/pos-terminals', ['name' => 'Counter 1'])->assertCreated()->json('id');
        $vanPos = $this->postJson('/api/v1/pos-terminals', ['name' => 'Van 1', 'used_at' => 'van', 'account_id' => $bank->id])->assertCreated()->json('id');

        // A second product with stock at the depot but none on the van.
        $fanta = Product::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'sku' => 'F50', 'name' => 'Fanta 50cl', 'packaging' => 'rgb',
            'category_id' => $this->coke->category_id, 'base_unit_id' => $this->bottle]);
        $fpu = ProductUnit::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'product_id' => $fanta->id, 'unit_id' => $this->bottle, 'factor' => 1, 'is_base' => true]);
        $standard = PriceList::withoutGlobalScopes()->where('store_id', $this->store->id)->where('is_default', true)->value('id');
        $this->putJson("/api/v1/price-lists/{$standard}/prices", ['prices' => [['product_unit_id' => $fpu->id, 'price' => 500]]])->assertOk();
        app(StockService::class)->move($this->w1, $fanta->id, 'saleable', 10, 'opening', ['idempotency_key' => 'f-open']);

        $till = $this->getJson("/api/v1/pos/catalogue?warehouse_id={$this->w1->id}")->assertOk()->json();
        $this->assertSame([$depot], collect($till['terminals'])->pluck('id')->all());
        $this->assertContains($fanta->id, collect($till['products'])->pluck('id')->all());

        // Van 1 goes out with Musa.
        $this->postJson('/api/v1/trips/issue', ['rep_id' => $rep->id, 'from_warehouse_id' => $this->w1->id, 'pos_terminal_id' => $vanPos,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertCreated();

        Sanctum::actingAs($rep);
        $boot = $this->getJson('/api/v1/field/bootstrap')->assertOk()->json('catalogue');
        $this->assertSame([$this->coke->id], collect($boot['products'])->pluck('id')->all());   // only what is on the van
        $this->assertSame([$vanPos], collect($boot['terminals'])->pluck('id')->all());
        $this->assertSame([$bank->id], collect($boot['transfer_accounts'])->pluck('id')->all()); // only their machine's account
    }

    private function staff(string $roleKey, string $email): User
    {
        $u = new User(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => bcrypt('password123')]);
        $u->forceFill(['store_id' => $this->store->id, 'is_active' => true])->save();
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
        $u->assignRole(Role::where('store_id', $this->store->id)->where('system_key', $roleKey)->firstOrFail());

        return $u->fresh();
    }

    public function test_a_cashier_adds_a_forgotten_item_to_a_van_sale_and_voiding_undoes_it_all(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 4)->assertCreated()->json('trip.id');
        Sanctum::actingAs($this->owner);
        $c = Customer::create(['store_id' => $this->store->id, 'name' => 'Gloria', 'type' => 'retail', 'credit_limit' => 10_000_000]);
        $sale = $this->sellFromVan($rep, $van, 12, [['method' => 'cash', 'amount' => 720_000]], ['customer_id' => $c->id])->assertCreated()->json();
        $sales0 = $this->net('sales');

        // A depot manager cannot; the cashier can.
        Sanctum::actingAs($this->staff('depot_manager', 'mgr@a.test'));
        $this->postJson("/api/v1/sales/{$sale['id']}/lines", ['lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertForbidden();

        Sanctum::actingAs($this->staff('sales_cashier', 'cash@a.test'));
        $this->getJson("/api/v1/sales/{$sale['id']}/catalogue")->assertOk()->assertJsonPath('warehouse.id', $van->id);
        // One crate added: half paid in cash (his cash), the rest owed by Gloria.
        $r = $this->postJson("/api/v1/sales/{$sale['id']}/lines", ['note' => 'Forgot the second crate',
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 300_000]]])
            ->assertOk()->json();

        $this->assertSame(720_000 + 620_000, $r['total']);
        $this->assertSame(320_000, $r['balance_due']);
        $this->assertSame('partial', $r['payment_status']);
        $this->assertSame(48 - 24, $this->onHand($van->id));
        $this->assertSame($sales0 - 620_000, $this->net('sales')); // credit balance grows
        $this->assertSame(320_000, Customer::outstanding([$c->id])[$c->id]);
        Sanctum::actingAs($this->owner);
        $report = $this->getJson("/api/v1/trips/{$trip}")->json();
        $this->assertSame(24, collect($report['lines'])->firstWhere('product_id', $this->coke->id)['sold']);
        $this->assertSame(720_000 + 300_000, $report['money']['cash_expected']); // the van salesman's cash to hand in

        // Void: stock back on the van, every entry reversed.
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/sales/{$sale['id']}/void", ['reason' => 'test'])->assertOk();
        $this->assertSame(48, $this->onHand($van->id));
        $this->assertSame($sales0 + 720_000, $this->net('sales'));
    }

    public function test_a_cashier_enters_a_sale_the_van_salesman_forgot(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 4)->assertCreated()->json('trip.id');

        Sanctum::actingAs($this->staff('sales_cashier', 'cash@a.test'));
        $this->getJson('/api/v1/van-sales/trips')->assertOk()->assertJsonPath('data.0.rep.id', $rep->id);
        $this->getJson("/api/v1/van-sales/trips/{$trip}/catalogue")->assertOk()->assertJsonPath('warehouse.id', $van->id);
        $s = $this->postJson("/api/v1/van-sales/trips/{$trip}/sales", ['customer_id' => $this->someCustomer(),
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 1_240_000]],
        ])->assertCreated()->json();

        $this->assertSame($trip, $s['trip_id']);
        $this->assertSame($rep->id, $s['created_by']);
        $this->assertStringContainsString('Recorded at the depot by', $s['note']);
        $this->assertSame(24, $this->onHand($van->id)); // 4 crates loaded, 2 sold: 2 left
        Sanctum::actingAs($this->owner);
        $report = $this->getJson("/api/v1/trips/{$trip}")->json();
        $this->assertSame(24, collect($report['lines'])->firstWhere('product_id', $this->coke->id)['sold']);
        $this->assertSame(1_240_000, $report['money']['cash_expected']);
    }

    /**
     * Sales that already happened on the road are not turned down for paperwork.
     *
     * Two kinds were being refused on sync and left stuck on the phones: a cash sale to a passer-by with nobody to
     * put it to, and a card sale by a man carrying no machine of his own, where nobody can be asked at midnight
     * which terminal took the money. Both had already happened — the customer paid and drove off — so both are
     * recorded. The card one is filed without a machine for the office to match up later.
     */
    public function test_a_sale_made_on_the_road_is_not_refused_for_want_of_a_customer_or_a_card_machine(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 4)->assertCreated();

        // A depot machine exists, but it is the till's, not his — so he cannot be the one to choose it.
        $terminal = \App\Modules\Sales\Models\PosTerminal::create(['store_id' => $this->store->id, 'branch_id' => $this->w1->branch_id,
            'name' => 'Counter machine', 'is_active' => true]);

        Sanctum::actingAs($rep);
        // A machine he was carrying when he made the sale, since handed to somebody else — so it is no longer one
        // he could pick today, though it is the machine the customer actually paid on.
        $sinceHandedTo = User::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'name' => 'Another driver',
            'email' => 'another.driver@a.test', 'password' => bcrypt('password123'), 'is_active' => true]);
        $his = \App\Modules\Sales\Models\PosTerminal::create(['store_id' => $this->store->id, 'branch_id' => $this->w1->branch_id,
            'name' => 'Van machine', 'is_active' => true, 'assigned_user_id' => $sinceHandedTo->id]);

        $res = $this->postJson('/api/v1/field/sync', ['items' => [
            ['type' => 'sale', 'client_ref' => 'walkin-1', 'data' => [
                'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 620_000]]]],
            ['type' => 'sale', 'client_ref' => 'card-1', 'data' => ['customer_id' => $this->someCustomer(),
                'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
                'payments' => [['method' => 'pos', 'amount' => 620_000]]]],
            ['type' => 'sale', 'client_ref' => 'card-2', 'data' => ['customer_id' => $this->someCustomer(),
                'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
                'payments' => [['method' => 'pos', 'amount' => 620_000, 'pos_terminal_id' => $his->id]]]],
        ]])->assertOk()->json('results');

        $this->assertSame('created', $res[0]['status'], 'the walk-in sale is recorded');
        $this->assertSame('created', $res[1]['status'], 'and so is the card sale');
        $this->assertDatabaseMissing('sync_issues', ['client_ref' => 'walkin-1', 'status' => 'open']);
        $this->assertDatabaseMissing('sync_issues', ['client_ref' => 'card-1', 'status' => 'open']);

        $this->assertNull(DB::table('sales')->where('client_ref', 'walkin-1')->value('customer_id'));
        $this->assertNull(DB::table('sale_payments')->where('sale_id', DB::table('sales')->where('client_ref', 'card-1')->value('id'))->value('pos_terminal_id'),
            'the card payment is kept without a machine rather than losing the sale');

        // The one that named a machine keeps that machine, whoever is carrying it now.
        $this->assertSame('created', $res[2]['status']);
        $this->assertSame($his->id, (int) DB::table('sale_payments')
            ->where('sale_id', DB::table('sales')->where('client_ref', 'card-2')->value('id'))->value('pos_terminal_id'),
            'the money stays against the machine that took it');

        // At the counter nothing changes: whoever is standing there can be asked which machine took it.
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/sales', ['warehouse_id' => $this->w1->id, 'customer_id' => $this->someCustomer(),
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
            'payments' => [['method' => 'pos', 'amount' => 620_000]]])
            ->assertStatus(422)->assertJsonPath('errors.payments.0', fn ($m) => str_contains((string) $m, 'which card terminal'));
        $this->assertNotNull($terminal->id);
    }

    /**
     * The phone and the office give the same reason for the same sale.
     *
     * Each retry rewrites the reason held against an issue, so the office would be reading the latest one while the
     * phone still showed the one it was handed at the first attempt. The salesman was then chasing a customer record
     * while the office was looking at his stock. The phone takes the current reason on every check-in.
     */
    public function test_a_turned_down_sale_reads_the_same_on_the_phone_and_in_the_office(): void
    {
        [$rep] = $this->rep();
        $tripId = $this->issue($rep, 1)->assertCreated()->json('trip.id');   // 1 crate on the van

        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/field/sync', ['items' => [['type' => 'sale', 'client_ref' => 'two-tales', 'data' => [
            'customer_id' => $this->someCustomer(), 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 1_240_000]]]]]])
            ->assertOk()->assertJsonPath('results.0.status', 'rejected');

        $first = DB::table('sync_issues')->where('client_ref', 'two-tales')->value('error');

        // The world moves on while the issue sits there. The product is taken off sale, then the warehouse tops the
        // van up — which sets the office retrying by itself. Stock is no longer the problem, so the attempt fails
        // for an entirely different reason, and that is the reason the office now holds.
        \App\Modules\Catalogue\Models\Product::withoutGlobalScopes()->whereKey($this->coke->id)->update(['is_active' => false]);
        $this->issue($rep, 2)->assertCreated();

        $office = DB::table('sync_issues')->where('client_ref', 'two-tales')->value('error');
        $this->assertDatabaseHas('sync_issues', ['client_ref' => 'two-tales', 'status' => 'open']);
        $this->assertNotSame($first, $office, 'the office is now reading a different reason');

        // What the phone is told on its next check-in is that same current reason.
        Sanctum::actingAs($rep);
        $open = $this->postJson('/api/v1/field/ping', ['pending' => 0])->assertOk()->json('open');
        $this->assertSame('two-tales', $open[0]['client_ref']);
        $this->assertSame($office, $open[0]['error'], 'the phone and the office tell the salesman the same thing');
    }

    public function test_auto_sync_puts_a_turned_down_van_sale_through_once_the_cause_is_fixed(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 1)->assertCreated()->json('trip.id'); // 1 crate (12 bottles) on the van

        // He sold 2 crates on the road: only 1 is on the van, so the office turns it down.
        Sanctum::actingAs($rep);
        $item = ['type' => 'sale', 'client_ref' => 's-auto-1', 'data' => ['customer_id' => $this->someCustomer(), 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 1_240_000]]]];
        $this->postJson('/api/v1/field/sync', ['items' => [$item]])->assertOk()->assertJsonPath('results.0.status', 'rejected');
        $this->assertDatabaseHas('sync_issues', ['client_ref' => 's-auto-1', 'status' => 'open']);

        // The warehouse tops the van up: the sale goes through by itself.
        $this->issue($rep, 1)->assertCreated();
        $this->assertDatabaseHas('sync_issues', ['client_ref' => 's-auto-1', 'status' => 'resolved']);
        $this->assertSame(0, $this->onHand($van->id));

        // His device learns it on its next check-in, with the sale number.
        Sanctum::actingAs($rep);
        $resolved = $this->postJson('/api/v1/field/ping', ['pending' => 0])->assertOk()->json('resolved');
        $this->assertSame('s-auto-1', $resolved[0]['client_ref']);
        $this->assertStringStartsWith('SAL-', $resolved[0]['number']);
        Sanctum::actingAs($this->owner);
        $this->assertSame(1_240_000, $this->getJson("/api/v1/trips/{$trip}")->json('money.cash_expected'));
    }

    public function test_the_scheduled_auto_sync_retries_as_each_van_salesman(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1)->assertCreated();
        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/field/sync', ['items' => [['type' => 'sale', 'client_ref' => 's-auto-2', 'data' => [
            'customer_id' => $this->someCustomer(),
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 1_240_000]]]]]])
            ->assertJsonPath('results.0.status', 'rejected');

        // Still short: the job tries, it stays turned down.
        app('auth')->forgetGuards();
        $this->artisan('sync-issues:retry')->assertSuccessful();
        $this->assertDatabaseHas('sync_issues', ['client_ref' => 's-auto-2', 'status' => 'open']);

        // Stock put on the van another way (no top-up trigger): the next run puts the sale through.
        app(StockService::class)->move($van, $this->coke->id, 'saleable', 12, 'opening', ['idempotency_key' => 'auto-2-extra']);
        $this->artisan('sync-issues:retry')->assertSuccessful();
        $this->assertDatabaseHas('sync_issues', ['client_ref' => 's-auto-2', 'status' => 'resolved']);
        $this->assertDatabaseHas('sales', ['client_ref' => 's-auto-2', 'created_by' => $rep->id]);
    }

    public function test_a_test_load_is_deleted_as_if_it_never_happened(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 2)->assertCreated()->json('trip.id');          // the test load (2 crates)
        $test = \App\Modules\FieldSales\Models\TripLoad::withoutGlobalScopes()->where('trip_id', $trip)->value('id');
        DB::table('trip_loads')->where('id', $test)->update(['created_at' => now()->subMonth()]);
        DB::table('trips')->where('id', $trip)->update(['opened_at' => now()->subMonth()]);
        $this->travel(1)->minutes();
        $this->issue($rep, 3)->assertCreated();                                     // the real load (3 crates)

        $this->artisan('trips:delete-load', ['load' => $test])->assertSuccessful();  // report only
        $this->assertDatabaseHas('trip_loads', ['id' => $test]);

        $this->artisan('trips:delete-load', ['load' => $test, '--fix' => true])->assertSuccessful();
        $this->assertDatabaseMissing('trip_loads', ['id' => $test]);
        $this->assertDatabaseMissing('stock_movements', ['source_id' => $test, 'movement_type' => 'trip_issue', 'quantity' => 24]);
        $this->assertSame(36, $this->onHand($van->id));                              // only the real 3 crates
        $this->assertSame(120 - 60, $this->onHand($this->w1->id));                  // the warehouse is not given the test stock back
        Sanctum::actingAs($this->owner);
        $r = $this->getJson("/api/v1/trips/{$trip}")->json();
        $this->assertSame(36, collect($r['lines'])->firstWhere('product_id', $this->coke->id)['issued']);
        $this->assertCount(1, $r['loads']);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($r['trip']['opened_at'])->gt(now()->subDay()));  // starts at the real load
    }

    public function test_deleting_a_test_load_after_its_stock_was_cleared_keeps_the_real_stock_and_a_short_van_can_be_fixed(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 2)->assertCreated()->json('trip.id');            // test load: 24
        $test = \App\Modules\FieldSales\Models\TripLoad::withoutGlobalScopes()->where('trip_id', $trip)->value('id');
        DB::table('stock_balances')->where('warehouse_id', $van->id)->update(['quantity' => 0]); // test stock cleared by hand
        DB::table('trip_loads')->where('id', $test)->update(['created_at' => now()->subDay()]); // a day earlier, so the real load is its own
        $this->issue($rep, 3)->assertCreated();                                       // real load: 36

        $this->artisan('trips:delete-load', ['load' => $test, '--fix' => true])->assertSuccessful();
        $this->assertSame(36, $this->onHand($van->id));                               // the real stock stays

        // A van left short some other way is put right with fix-van-stock.
        DB::table('stock_balances')->where('warehouse_id', $van->id)->update(['quantity' => 12]);
        $this->artisan('trips:fix-van-stock', ['trip' => $trip])->assertSuccessful();
        $this->assertSame(12, $this->onHand($van->id));
        $this->artisan('trips:fix-van-stock', ['trip' => $trip, '--fix' => true])->assertSuccessful();
        $this->assertSame(36, $this->onHand($van->id));
    }

    public function test_sales_can_be_filtered_by_who_made_them(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 2)->assertCreated();
        $this->sellFromVan($rep, $van, 12)->assertCreated();
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 620_000]]])->assertCreated();

        $names = collect($this->getJson('/api/v1/sales/sellers')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$rep->id, $this->owner->id], $names);
        $this->getJson("/api/v1/sales?created_by={$rep->id}")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.creator.id', $rep->id);
        $this->getJson("/api/v1/sales/summary?created_by={$this->owner->id}")->assertOk()->assertJsonPath('orders', 1)->assertJsonPath('sales', 620_000);
    }

    public function test_a_van_salesman_with_only_leftovers_of_deleted_test_data_is_deleted(): void
    {
        [$rep, $van] = $this->rep();
        // What deleting test trips straight from the database leaves behind: van movements of a trip that is gone (stock in and
        // back out, so the van holds nothing), the empty stock line they made, and a phone sync problem.
        $gone = new \App\Modules\FieldSales\Models\Trip;
        $gone->id = 9999;
        $gone->exists = true;
        $stock = app(StockService::class);
        $stock->move($van, $this->coke->id, 'saleable', 24, 'trip_issue', ['source' => $gone, 'idempotency_key' => 'test:in']);
        $stock->move($van, $this->coke->id, 'saleable', -24, 'trip_return', ['source' => $gone, 'idempotency_key' => 'test:out']);
        DB::table('sync_issues')->insert(['store_id' => $this->store->id, 'user_id' => $rep->id, 'kind' => 'sale', 'client_ref' => 'x1', 'payload' => '{}', 'error' => 'test', 'created_at' => now(), 'updated_at' => now()]);

        // The check lists them as leftovers, with no history.
        $this->artisan('reps:history')->expectsOutputToContain('Musa')->assertSuccessful();
        $this->artisan('reps:history', ['--delete' => true])->assertFailed(); // never deletes everyone at once
        $this->artisan('reps:history', ['rep' => [$rep->id]])->expectsOutputToContain('leftover 2 stock movements on the van')->assertSuccessful();

        Sanctum::actingAs($this->owner);
        $this->deleteJson("/api/v1/reps/{$rep->id}")->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $rep->id]);
        $this->assertSame(0, DB::table('stock_movements')->where('warehouse_id', $van->id)->count());
        $this->assertSame(0, DB::table('sync_issues')->where('user_id', $rep->id)->count());
    }

    public function test_a_van_salesman_with_trips_is_archived_not_deleted_and_can_be_restored(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 1)->assertCreated()->json('trip.id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/v1/reps/{$rep->id}/archive")->assertStatus(422)->assertJsonPath('message', 'Musa still has stock out. Check them in before archiving them.');

        $this->postJson("/api/v1/trips/{$trip}/check-in", ['to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 0,
            'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertOk();

        $r = $this->deleteJson("/api/v1/reps/{$rep->id}")->assertStatus(422)->assertJsonPath('code', 'has_history');
        $this->assertStringContainsString('1 trip', $r->json('message'));
        $this->artisan('reps:history', ['rep' => [$rep->id], '--delete' => true, '--force' => true])->expectsOutputToContain('Not deleted: they have')->assertFailed();

        $this->postJson("/api/v1/reps/{$rep->id}/archive")->assertOk();
        $this->assertFalse((bool) $rep->fresh()->is_active);
        $this->assertNotNull($rep->fresh()->archived_at);
        $this->assertSame([], array_column($this->getJson('/api/v1/reps')->json(), 'id'));
        $this->assertSame([$rep->id], array_column($this->getJson('/api/v1/reps?archived=1')->json(), 'id'));
        $this->assertGreaterThanOrEqual(400, $this->postJson('/api/v1/auth/login', ['email' => 'musa@a.test', 'password' => 'password123'])->status()); // cannot log in

        $this->postJson("/api/v1/reps/{$rep->id}/restore")->assertOk();
        $this->assertTrue((bool) $rep->fresh()->is_active);
        $this->assertSame([$rep->id], array_column($this->getJson('/api/v1/reps')->json(), 'id'));
    }

    public function test_approving_damages_names_every_line_without_enough_stock(): void
    {
        Sanctum::actingAs($this->owner);
        $have = $this->onHand($this->w1->id);
        $adj = $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $this->w1->id, 'kind' => 'reclassify', 'reason' => 'damaged',
            'lines' => [['product_id' => $this->coke->id, 'status' => 'saleable', 'to_status' => 'damaged', 'quantity' => $have + 12]]])->assertCreated()->json('id');

        $show = $this->getJson("/api/v1/stock-adjustments/{$adj}")->assertOk();
        $this->assertNotNull($show->json('lines.0.short'));
        $this->assertStringNotContainsString('Pcs', $show->json('lines.0.quantity_text'));

        $r = $this->postJson("/api/v1/stock-adjustments/{$adj}/approve")->assertStatus(422)->assertJsonPath('code', 'not_enough_stock');
        $this->assertStringContainsString($this->coke->name, $r->json('message'));
        $this->assertSame($have, $this->onHand($this->w1->id)); // nothing moved

        $ok = $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $this->w1->id, 'kind' => 'reclassify', 'reason' => 'damaged',
            'lines' => [['product_id' => $this->coke->id, 'status' => 'saleable', 'to_status' => 'damaged', 'quantity' => 12]]])->json('id');
        $this->assertNull($this->getJson("/api/v1/stock-adjustments/{$ok}")->json('lines.0.short'));
        $this->postJson("/api/v1/stock-adjustments/{$ok}/approve")->assertOk();
        $this->assertSame(12, $this->onHand($this->w1->id, 'damaged'));
    }

    public function test_a_top_up_joins_the_same_days_load(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 2)->assertCreated()->json('trip.id');
        $this->issue($rep, 1)->assertCreated();   // the same product again
        $this->assertSame(36, $this->onHand($van->id));

        Sanctum::actingAs($this->owner);
        $r = $this->getJson("/api/v1/trips/{$trip}")->assertOk()->json();
        $this->assertCount(1, $r['loads']);                      // one gate pass
        $this->assertSame(36, $r['loads'][0]['lines'][0]['quantity']); // 2 + 1 crates on one line
        $this->assertNotNull($r['loads'][0]['topped_up_at']);
        $this->assertSame(36, collect($r['lines'])->firstWhere('product_id', $this->coke->id)['issued']);
    }

    /**
     * Goods handed back stop being owed for.
     *
     * Closing a return with no credit note left the sale's balance where it was, so a sale could say the customer
     * kept 203,000 of goods and still owed 212,900 — and the depot would chase the difference for crates sitting
     * back in the warehouse.
     */
    public function test_a_return_closed_with_no_credit_still_comes_off_what_is_owed(): void
    {
        Sanctum::actingAs($this->owner);
        $customer = \App\Modules\Sales\Models\Customer::create(['store_id' => $this->store->id, 'name' => 'Peace Soakf', 'phone' => '0899', 'credit_limit' => 50_000_000, 'is_active' => true]);

        // 3 crates on credit, nothing paid.
        $saleId = $this->postJson('/api/v1/sales', ['warehouse_id' => $this->w1->id, 'customer_id' => $customer->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 3]], 'payments' => []])
            ->assertCreated()->json('id');
        $lineId = DB::table('sale_lines')->where('sale_id', $saleId)->value('id');
        $owed = (int) DB::table('sales')->where('id', $saleId)->value('balance_due');
        $crate = (int) DB::table('sale_lines')->where('id', $lineId)->value('unit_price');

        $r = $this->postJson("/api/v1/sales/{$saleId}/returns", ['reason' => 'Short delivery',
            'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]]])->assertCreated()->json('id');
        $this->postJson("/api/v1/returns/{$r}/credit", ['none' => true, 'note' => 'Driver took it back'])
            ->assertOk()->assertJsonPath('credit_status', 'none');

        $sale = DB::table('sales')->where('id', $saleId)->first();
        $this->assertSame($crate, (int) $sale->returned_total, 'the crate is recorded as returned');
        $this->assertSame($owed - $crate, (int) $sale->balance_due, 'and is no longer owed for');
        $this->assertSame((int) $sale->total - (int) $sale->returned_total, (int) $sale->balance_due,
            'what is still to pay matches the goods the customer kept');
    }

    /**
     * The migration that corrects the sales already on the books.
     *
     * Returns closed with no credit note before this change left their sales still asking to be paid, and left
     * nothing in the ledger. The migration puts both right, and leaves alone whatever it has already touched.
     */
    public function test_sales_closed_with_no_credit_before_this_change_are_put_right(): void
    {
        Sanctum::actingAs($this->owner);
        $customer = \App\Modules\Sales\Models\Customer::create(['store_id' => $this->store->id, 'name' => 'Legacy Store', 'phone' => '0877', 'credit_limit' => 50_000_000, 'is_active' => true]);

        $saleId = $this->postJson('/api/v1/sales', ['warehouse_id' => $this->w1->id, 'customer_id' => $customer->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 3]], 'payments' => []])
            ->assertCreated()->json('id');
        $lineId = DB::table('sale_lines')->where('sale_id', $saleId)->value('id');

        $r = $this->postJson("/api/v1/sales/{$saleId}/returns", ['reason' => 'Short', 'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]]])->assertCreated()->json('id');
        $this->postJson("/api/v1/returns/{$r}/credit", ['none' => true, 'note' => 'Taken back'])->assertOk();

        $crate = (int) DB::table('sale_returns')->where('id', $r)->value('total');
        $full = (int) DB::table('sales')->where('id', $saleId)->value('total');

        // Put it back the way the old code left it: debt untouched, nothing in the ledger.
        DB::table('journal_entries')->where('posting_key', "salereturn:{$r}")->delete();
        DB::table('sales')->where('id', $saleId)->update(['balance_due' => $full, 'payment_status' => 'unpaid']);

        $migration = require base_path('database/migrations/2026_12_23_100001_no_credit_returns_clear_the_debt.php');
        $migration->up();

        $this->assertSame($full - $crate, (int) DB::table('sales')->where('id', $saleId)->value('balance_due'), 'the returned crate is no longer owed for');
        $this->assertSame(1, DB::table('journal_entries')->where('posting_key', "salereturn:{$r}")->count(), 'and receivables came down with it');

        // Running it a second time changes nothing.
        $migration->up();
        $this->assertSame($full - $crate, (int) DB::table('sales')->where('id', $saleId)->value('balance_due'));
        $this->assertSame(1, DB::table('journal_entries')->where('posting_key', "salereturn:{$r}")->count());
    }

    /**
     * A customer with no limit set can be sold to on credit; one with a limit is still held to it.
     *
     * Every customer is created at zero, and zero was read as "no credit allowed", so the counter was stopped on
     * customers the depot had dealt with for years — the warning even said the customer owed nothing. A limit now
     * holds only once somebody has typed a figure against the customer.
     */
    public function test_a_customer_with_no_limit_set_can_buy_on_credit(): void
    {
        Sanctum::actingAs($this->owner);
        $fresh = \App\Modules\Sales\Models\Customer::create(['store_id' => $this->store->id, 'name' => 'Mrs Martha Ibrahim',
            'phone' => '08031111111', 'credit_limit' => 0, 'is_active' => true]);

        $sale = fn (int $customer, int $crates) => $this->postJson('/api/v1/sales', ['warehouse_id' => $this->w1->id,
            'customer_id' => $customer, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => $crates]],
            'payments' => []]);

        $sale($fresh->id, 2)->assertCreated();

        // Give her a limit and it bites: two crates fit under it, a third does not.
        $fresh->update(['credit_limit' => 1_900_000]);
        $sale($fresh->id, 1)->assertCreated();
        $sale($fresh->id, 1)->assertStatus(422)
            ->assertJsonPath('errors.customer_id.0', fn ($m) => str_contains((string) $m, 'credit limit is'));
    }

    /**
     * The command that rescues sales stranded on a phone.
     *
     * A sale made on the road with no signal waits on the phone. If the trip is checked in before it gets through,
     * the van is empty and the sale can never post: the stock it needs is gone, though the goods went with the
     * customer days ago. The command puts it through and lets the van go below zero, so the shortfall is on the
     * record for the office to settle rather than the sale being lost.
     */
    public function test_a_sale_stranded_on_a_phone_is_posted_by_the_command(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 1)->assertCreated()->json('trip.id');

        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/field/sync', ['items' => [['type' => 'sale', 'client_ref' => 'stranded-1', 'data' => [
            'customer_id' => $this->someCustomer(), 'sold_at' => now()->subMinutes(5)->toIso8601String(),
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 1_240_000]]]]]])
            ->assertOk()->assertJsonPath('results.0.status', fn ($st) => $st !== 'created');
        $this->assertDatabaseHas('sync_issues', ['client_ref' => 'stranded-1', 'status' => 'open']);

        // Days pass before anyone looks. The trip gets checked in and closed and the van goes back to empty — which
        // is the state these sales were actually found in: no open trip, no stock, and no way to post. It is set
        // here directly because check-in refuses while a sale is still stuck, and on the depot's own data it had
        // already happened.
        DB::table('trips')->where('id', $trip)->update(['status' => 'closed', 'closed_at' => now(),
            'cash_expected' => 0, 'cash_handed_in' => 0, 'cash_variance' => 0]);
        DB::table('stock_balances')->where('warehouse_id', $van->id)->update(['quantity' => 0]);
        $this->assertSame(0, $this->onHand($van->id), 'the van is empty');

        // From here on nobody is signed in: the command is run at a terminal, which is where it failed before — a
        // sale cannot be written without knowing whose business and branch it belongs to.
        app('auth')->forgetGuards();

        // Reported, but nothing posted without --post.
        $this->artisan('sales:post-stranded')->assertSuccessful();
        $this->assertDatabaseHas('sync_issues', ['client_ref' => 'stranded-1', 'status' => 'open']);
        $this->assertDatabaseMissing('sales', ['client_ref' => 'stranded-1']);

        $this->artisan('sales:post-stranded --post')->assertSuccessful();

        $this->assertDatabaseHas('sync_issues', ['client_ref' => 'stranded-1', 'status' => 'resolved']);
        $sale = DB::table('sales')->where('client_ref', 'stranded-1')->first();
        $this->assertNotNull($sale, 'the sale is on the books');
        $this->assertSame(1_240_000, (int) $sale->total);

        // It went back onto the trip it was made on, not onto nothing.
        $this->assertSame($trip, (int) $sale->trip_id, 'the sale belongs to the trip it was made on');

        // The van is short by the goods that left it, and that is what the office has to settle.
        $this->assertSame(-24, $this->onHand($van->id), 'the shortfall shows on the van');

        // And the closed trip now says the salesman owes the money he collected and never handed in.
        $closed = DB::table('trips')->where('id', $trip)->first();
        $this->assertSame(1_240_000, (int) $closed->cash_expected, 'the trip expects the cash he took');
        $this->assertSame(-1_240_000, (int) $closed->cash_variance, 'and shows him short by it');
    }

    /**
     * A van that has gone short can still be loaded.
     *
     * Posting the sales stranded on the phones drove two vans below zero, which is exactly what should have happened
     * — but it then left them unloadable: the check refused any movement that ended below zero, including the
     * warehouse putting goods in. The storeman could not load the van at all until the shortfall was cleared, with
     * the lorry waiting. Taking stock out is still refused; putting it in never is.
     */
    public function test_stock_can_be_issued_into_a_van_that_is_short(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 2)->assertCreated();

        // Drive it short the way the stranded sales did.
        app(StockService::class)->move($van, $this->coke->id, 'saleable', -60, 'sale',
            ['allow_negative' => true, 'idempotency_key' => 'short-van']);
        $this->assertSame(-36, $this->onHand($van->id), 'the van is short by three crates');

        // The warehouse loads one crate in. The van is still short afterwards — and that is the case that was
        // refused: the movement ends below zero even though it is putting goods in, not taking any out.
        Sanctum::actingAs($this->owner);
        $this->issue($rep, 1)->assertCreated();
        $this->assertSame(-24, $this->onHand($van->id), 'the crate went in and the van is two short, not three');

        // Loading it the rest of the way is fine too, and now it is back in the black.
        $this->issue($rep, 3)->assertCreated();
        $this->assertSame(12, $this->onHand($van->id));

        // Taking out more than is there is still refused.
        Sanctum::actingAs($rep);
        $this->sellFromVan($rep, $van, 24, [['method' => 'cash', 'amount' => 1_440_000]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'Not enough'));
    }

    /**
     * The command that says why a van is short, and which document did it.
     *
     * "There is plenty of that product in stock" is about the main warehouse; a van is its own place in the books
     * and can only be short of what was issued to it. Being told that in the abstract settles nothing, so each
     * negative balance is walked back through its own movements and the documents behind them are named.
     */
    public function test_a_van_that_is_short_can_be_traced_to_the_document_that_did_it(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1)->assertCreated();

        // A sale takes more than was ever issued — the way the stranded sales did.
        app(StockService::class)->move($van, $this->coke->id, 'saleable', -36, 'sale',
            ['allow_negative' => true, 'reference' => 'SAL-000905', 'idempotency_key' => 'traced']);

        $this->artisan('stock:why-negative')
            ->expectsOutputToContain('short by')
            ->expectsOutputToContain('SAL-000905')
            ->expectsOutputToContain('(a van)')
            ->assertSuccessful();

        // Once it is settled the command says so, rather than listing it for ever.
        app(StockService::class)->move($van, $this->coke->id, 'saleable', 24, 'adjustment',
            ['reference' => 'ADJ-1', 'idempotency_key' => 'settled']);
        $this->artisan('stock:why-negative')->expectsOutputToContain('Nothing is below zero')->assertSuccessful();
    }

    /**
     * A sale made after the round was checked in belongs to that round, not to next week's.
     *
     * The phone's time often falls just after the trip was closed — the man finishes selling before the paperwork
     * catches up. There is then no trip covering that moment, and the sale was being put on his newest trip
     * instead: the cash landed against a day he was nowhere near, and the sale's own date was dragged forward with
     * it, because a sale is never booked earlier than the trip it sits on.
     */
    public function test_a_stranded_sale_goes_on_the_round_it_was_made_on(): void
    {
        [$rep, $van] = $this->rep();
        $old = $this->issue($rep, 2)->assertCreated()->json('trip.id');
        $soldAt = now()->subDays(3);

        // That round is checked in, and he is out again on a new one days later.
        DB::table('trips')->where('id', $old)->update(['status' => 'closed', 'opened_at' => $soldAt->copy()->subHour(),
            'closed_at' => $soldAt->copy()->addMinutes(10), 'cash_expected' => 0, 'cash_handed_in' => 0, 'cash_variance' => 0]);
        DB::table('stock_balances')->where('warehouse_id', $van->id)->update(['quantity' => 0]);
        $new = $this->issue($rep, 2)->assertCreated()->json('trip.id');
        $this->assertNotSame($old, $new);

        // A sale he made half an hour after that old round was closed.
        Sanctum::actingAs($rep);
        $this->postJson('/api/v1/field/sync', ['items' => [['type' => 'sale', 'client_ref' => 'late-one', 'data' => [
            'customer_id' => $this->someCustomer(), 'sold_at' => $soldAt->copy()->addMinutes(40)->toIso8601String(),
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 9]],
            'payments' => [['method' => 'cash', 'amount' => 5_580_000]]]]]])->assertOk();

        app('auth')->forgetGuards();
        $this->artisan('sales:post-stranded --post')->assertSuccessful();

        $sale = DB::table('sales')->where('client_ref', 'late-one')->first();
        $this->assertSame($old, (int) $sale->trip_id, 'it belongs to the round he was out on, not the new one');
        $this->assertTrue($soldAt->copy()->addMinutes(40)->diffInMinutes($sale->sold_at) < 2,
            'and keeps the time it was made, rather than being dragged forward to the new round');
    }

    /**
     * Squaring a short van against the warehouse that is holding the same goods on paper.
     *
     * The two sides are a matched pair: the van is short by what left it unrecorded, and the warehouse is over by
     * the same, because the whole load was handed back at check-in including goods already sold. The total across
     * both is already right, so this is a transfer — the van comes up to zero and the warehouse comes down to what
     * is really on its floor. Nothing is written off.
     */
    public function test_a_short_van_is_squared_against_the_warehouse(): void
    {
        [$rep, $van] = $this->rep();
        $this->issue($rep, 2)->assertCreated();

        $before = $this->onHand($this->w1->id);

        // Goods left the van that were never recorded leaving, the way a stranded sale does.
        app(StockService::class)->move($van, $this->coke->id, 'saleable', -36, 'sale',
            ['allow_negative' => true, 'reference' => 'SAL-001228', 'idempotency_key' => 'gone']);
        $this->assertSame(-12, $this->onHand($van->id));

        // Reported, but nothing moves without --post.
        $this->artisan('stock:settle-shortfall')->expectsOutputToContain('Nothing moved')->assertSuccessful();
        $this->assertSame(-12, $this->onHand($van->id));
        $this->assertSame($before, $this->onHand($this->w1->id));

        $this->artisan('stock:settle-shortfall --post')->assertSuccessful();

        $this->assertSame(0, $this->onHand($van->id), 'the van is square');
        $this->assertSame($before - 12, $this->onHand($this->w1->id), 'and the warehouse is down by the same');

        // Running it again moves nothing: there is no shortfall left, and the keys would stop a repeat anyway.
        $this->artisan('stock:settle-shortfall --post')->expectsOutputToContain('Nothing is short')->assertSuccessful();
        $this->assertSame(0, $this->onHand($van->id));
        $this->assertSame($before - 12, $this->onHand($this->w1->id));

        // And it refuses where the warehouse cannot cover the shortfall: that means the pair does not match, so the
        // goods may never have left at all and moving them would bury the real problem.
        app(StockService::class)->move($van, $this->coke->id, 'saleable', -100_000, 'sale',
            ['allow_negative' => true, 'reference' => 'SAL-999', 'idempotency_key' => 'absurd']);
        $this->artisan('stock:settle-shortfall --post')
            ->expectsOutputToContain('does not show enough')->assertSuccessful();
        $this->assertSame(-100_000, $this->onHand($van->id), 'left exactly as it was');
    }

    public function test_a_return_comes_first_and_its_credit_note_after(): void
    {
        Sanctum::actingAs($this->owner);
        $customer = \App\Modules\Sales\Models\Customer::create(['store_id' => $this->store->id, 'name' => 'Ada Retail', 'phone' => '0811', 'credit_limit' => 5_000_000, 'is_active' => true]);
        // 3 crates, 1 crate paid: 2 crates (₦12,400) still owed.
        $saleId = $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id, 'customer_id' => $customer->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'amount' => 620_000]]])->assertCreated()->json('id');
        $lineId = DB::table('sale_lines')->where('sale_id', $saleId)->value('id');
        $stock = $this->onHand($this->w1->id);
        $sales = fn () => (int) DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('a.store_id', $this->store->id)->where('a.role', 'sales')->sum(DB::raw('CAST(l.credit AS SIGNED) - CAST(l.debit AS SIGNED)'));
        $before = $sales();

        // The return: goods back on the shelf, nothing else yet.
        $r = $this->postJson("/api/v1/sales/{$saleId}/returns", ['reason' => 'Wrong flavour', 'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]]])->assertCreated()->json();
        $this->assertStringStartsWith('RET-', $r['number']);
        $this->assertSame('pending', $r['credit_status']);
        $this->assertNull($r['credit_number']);
        $this->assertSame(0, $r['open_amount']);
        $this->assertSame($stock + 12, $this->onHand($this->w1->id));
        $this->assertSame(1_240_000, (int) DB::table('sales')->where('id', $saleId)->value('balance_due'));
        $this->assertSame($before, $sales());
        $this->assertSame(1, $this->getJson('/api/v1/returns/summary')->json('awaiting_credit'));
        $this->assertCount(0, $this->getJson('/api/v1/returns?credit_notes=1')->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/returns?credit=pending')->json('data'));
        $this->postJson("/api/v1/returns/{$r['id']}/settle", ['method' => 'cash', 'amount' => 100])->assertStatus(422);

        // The credit note: it comes off what they owe.
        $cn = $this->postJson("/api/v1/returns/{$r['id']}/credit", [])->assertOk()->json();
        $this->assertSame('issued', $cn['credit_status']);
        $this->assertStringStartsWith('CN-', $cn['credit_number']);
        $this->assertSame(620_000, $cn['applied_to_balance']);
        $this->assertSame(620_000, (int) DB::table('sales')->where('id', $saleId)->value('balance_due'));
        $this->assertSame($before - 620_000, $sales());
        $this->assertCount(1, $this->getJson('/api/v1/returns?credit_notes=1')->json('data'));
        $this->postJson("/api/v1/returns/{$r['id']}/credit", [])->assertStatus(422); // only once

        // Another return closed with no credit note. No document goes to the customer, but the goods are back, so
        // the sale stops asking to be paid for them and the ledger comes down by the same amount.
        $r2 = $this->postJson("/api/v1/sales/{$saleId}/returns", ['reason' => 'Swapped', 'lines' => [['sale_line_id' => $lineId, 'quantity' => 1]]])->assertCreated()->json('id');
        $this->postJson("/api/v1/returns/{$r2}/credit", ['none' => true])->assertStatus(422);
        $this->postJson("/api/v1/returns/{$r2}/credit", ['none' => true, 'note' => 'Swapped for Fanta'])->assertOk()->assertJsonPath('credit_status', 'none');
        $this->assertSame(0, (int) DB::table('sales')->where('id', $saleId)->value('balance_due'));
        $this->assertSame($before - 1_240_000, $sales());
        $statement = $this->getJson("/api/v1/customers/{$customer->id}/statement")->assertOk()->json();
        $this->assertSame(0, $statement['closing'], 'the customer is not left owing for goods that came back');
    }

    public function test_more_of_a_product_added_to_a_sale_joins_its_line(): void
    {
        Sanctum::actingAs($this->owner);
        $sale = $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 620_000]]])->assertCreated()->json('id');
        $r = $this->postJson("/api/v1/sales/{$sale}/lines", ['lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 1_240_000]]])->assertOk()->json();
        $this->assertCount(1, $r['lines']);
        $this->assertSame(3, $r['lines'][0]['quantity']);
        $this->assertSame(1_860_000, $r['lines'][0]['line_total']);
        $this->assertSame(1_860_000, $r['total']);
    }

    public function test_stock_movements_read_in_variations_and_a_correction_adds_and_removes(): void
    {
        Sanctum::actingAs($this->owner);
        $adj = $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $this->w1->id, 'kind' => 'adjustment', 'reason' => 'correction', 'lines' => [
            ['product_id' => $this->coke->id, 'status' => 'saleable', 'quantity' => 24],
            ['product_id' => $this->coke->id, 'status' => 'saleable', 'quantity' => -12],
        ]])->assertCreated()->json('id');
        $before = $this->onHand($this->w1->id);
        $this->assertIsArray($this->getJson("/api/v1/stock-adjustments/{$adj}")->json('approvers'));
        $this->postJson("/api/v1/stock-adjustments/{$adj}/approve")->assertOk();
        $this->assertSame($before + 12, $this->onHand($this->w1->id));

        $rows = $this->getJson("/api/v1/stock/movements?warehouse_id={$this->w1->id}")->assertOk()->json('data');
        $texts = array_column($rows, 'quantity_text');
        $this->assertContains('2 Crates', $texts);
        $this->assertContains('1 Crate', $texts);
    }

    public function test_a_staff_charge_is_changed_with_its_reason_in_the_audit_log(): void
    {
        Sanctum::actingAs($this->owner);
        $emp = DB::table('employees')->insertGetId(['store_id' => $this->store->id, 'branch_id' => $this->w1->branch_id, 'staff_no' => 'EMP-9', 'name' => 'BAYO', 'basic_salary' => 5_000_000, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $c = $this->postJson('/api/v1/staff-charges', ['employee_id' => $emp, 'reason' => 'damage', 'description' => 'Broke a crate', 'amount' => 500_000])->assertCreated()->json('id');

        $this->putJson("/api/v1/staff-charges/{$c}", ['amount' => 600_000])->assertStatus(422); // a reason is required
        $this->putJson("/api/v1/staff-charges/{$c}", ['amount' => 600_000, 'description' => 'Broke two crates', 'edit_reason' => 'Two crates, not one'])->assertOk()->assertJsonPath('amount', 600_000);

        $this->postJson("/api/v1/staff-charges/{$c}/approve")->assertOk();
        $receivable = fn () => (int) DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('a.store_id', $this->store->id)->where('a.role', 'staff_receivable')->sum(DB::raw('CAST(l.debit AS SIGNED) - CAST(l.credit AS SIGNED)'));
        $this->assertSame(600_000, $receivable());
        $this->putJson("/api/v1/staff-charges/{$c}", ['amount' => 450_000, 'edit_reason' => 'Agreed to share the cost'])->assertOk()->assertJsonPath('amount', 450_000);
        $this->assertSame(450_000, $receivable());
        DB::table('staff_charges')->where('id', $c)->update(['recovered' => 300_000]);
        $this->putJson("/api/v1/staff-charges/{$c}", ['amount' => 200_000, 'edit_reason' => 'x'])->assertStatus(422); // below what was recovered
        $this->putJson("/api/v1/staff-charges/{$c}", ['employee_id' => $emp, 'edit_reason' => 'x'])->assertOk(); // employee is fixed once approved: ignored

        $h = $this->getJson("/api/v1/staff-charges/{$c}/history")->assertOk()->json('data');
        $this->assertSame('Agreed to share the cost', $h[0]['reason']);
        $this->assertSame(['field' => 'amount', 'from' => 600_000, 'to' => 450_000], collect($h[0]['changes'])->firstWhere('field', 'amount'));
        $this->assertSame('Two crates, not one', collect($h)->firstWhere('reason', 'Two crates, not one')['reason']);
    }

    public function test_the_receipt_carries_the_person_and_their_business(): void
    {
        Sanctum::actingAs($this->owner);
        $c = Customer::create(['store_id' => $this->store->id, 'first_name' => 'Musa', 'last_name' => 'Bello', 'business_name' => 'Bello Stores', 'type' => 'retail', 'credit_limit' => 0]);
        $sale = $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id, 'customer_id' => $c->id, 'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 620_000]]])->assertCreated()->json('id');
        $r = $this->getJson("/api/v1/sales/{$sale}")->assertOk()->json('customer');
        $this->assertSame(['Musa', 'Bello', 'Bello Stores'], [$r['first_name'], $r['last_name'], $r['business_name']]);
    }

    public function test_loads_given_before_top_ups_joined_are_put_together(): void
    {
        [$rep, $van] = $this->rep();
        $trip = $this->issue($rep, 2)->assertCreated()->json('trip.id');
        // Made before top-ups joined the day's load: a second load of its own.
        $first = \App\Modules\FieldSales\Models\TripLoad::withoutGlobalScopes()->where('trip_id', $trip)->firstOrFail();
        $second = \App\Modules\FieldSales\Models\TripLoad::withoutGlobalScopes()->create(['store_id' => $first->store_id, 'trip_id' => $trip, 'kind' => 'issue', 'warehouse_id' => $first->warehouse_id, 'user_id' => $first->user_id]);
        $second->lines()->create(['product_id' => $this->coke->id, 'status' => 'saleable', 'quantity' => 12]);
        DB::table('stock_movements')->where('source_id', $first->id)->where('quantity', 24)->limit(1)->update(['source_id' => $second->id]);

        $this->artisan('trips:merge-loads', ['trip' => $trip])->assertSuccessful();
        $this->assertDatabaseHas('trip_loads', ['id' => $second->id]);
        $this->artisan('trips:merge-loads', ['trip' => $trip, '--fix' => true])->assertSuccessful();
        $this->assertDatabaseMissing('trip_loads', ['id' => $second->id]);
        $this->assertSame(36, (int) DB::table('trip_load_lines')->where('trip_load_id', $first->id)->sum('quantity'));
        $this->assertSame(0, DB::table('stock_movements')->where('source_id', $second->id)->count());
        Sanctum::actingAs($this->owner);
        $this->assertCount(1, $this->getJson("/api/v1/trips/{$trip}")->json('loads'));
    }

    public function test_a_second_branch_works_for_moving_salesmen_transfers_and_loading(): void
    {
        $b1 = $this->w1->branch_id;
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Gwags', 'code' => 'GWG', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $w2 = Warehouse::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $b2, 'name' => 'Gwags WH', 'code' => 'GWH', 'type' => 'main', 'is_active' => true]);
        [$rep, $van] = $this->rep();

        // The owner, looking at branch 1, moves the van salesman to branch 2; the branch list offers both.
        $this->assertCount(2, $this->withHeaders(['X-Branch-Id' => (string) $b1])->getJson('/api/v1/branches-choices')->json('data'));
        $this->withHeaders(['X-Branch-Id' => (string) $b1])->putJson("/api/v1/reps/{$rep->id}", ['branch_id' => $b2])->assertOk();
        $this->assertSame($b2, $van->fresh()->branch_id);
        $this->assertSame($b2, $rep->fresh()->branch_id);
        $this->withHeaders(['X-Branch-Id' => ''])->putJson("/api/v1/reps/{$rep->id}", ['branch_id' => 99999])->assertStatus(422);

        // A store manager who works in branch 1 only sends stock to branch 2's warehouse.
        $m = $this->staff('depot_manager', 'manager@a.test');
        $m->forceFill(['branch_id' => $b1])->save();
        Sanctum::actingAs($m->fresh());
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $names = array_column($this->withHeaders(['X-Branch-Id' => ''])->getJson('/api/v1/stock-transfers/destinations')->assertOk()->json('data'), 'name');
        $this->assertContains('Gwags WH', $names);
        $this->assertNotContains("Musa's van", $names);
        $this->postJson('/api/v1/stock-transfers', ['from_warehouse_id' => $this->w1->id, 'to_warehouse_id' => $w2->id, 'lines' => [['product_id' => $this->coke->id, 'quantity' => 48]]])->assertCreated();
        $this->assertSame(48, $this->onHand($w2->id));
        $this->postJson('/api/v1/stock-transfers', ['from_warehouse_id' => $w2->id, 'to_warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $this->coke->id, 'quantity' => 12]]])->assertStatus(404); // not from another branch's warehouse

        // The van salesman (now in branch 2) is loaded from branch 1's warehouse too.
        Sanctum::actingAs($this->owner);
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $this->postJson('/api/v1/trips/issue', ['rep_id' => $rep->id, 'from_warehouse_id' => $this->w1->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertCreated()->assertJsonPath('trip.branch_id', $b2);
        $this->postJson('/api/v1/trips/issue', ['rep_id' => $rep->id, 'from_warehouse_id' => $w2->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertCreated();
        $this->assertSame(24, $this->onHand($van->id));
        // Stock out: cannot be moved back now.
        $this->putJson("/api/v1/reps/{$rep->id}", ['branch_id' => $b1])->assertStatus(422);
    }

    public function test_an_unused_proforma_is_deleted_for_good(): void
    {
        Sanctum::actingAs($this->owner);
        $id = DB::table('proformas')->insertGetId(['store_id' => $this->store->id, 'branch_id' => $this->w1->branch_id, 'number' => 'PRO-000099', 'status' => 'sent', 'customer_name' => 'Ade',
            'issued_on' => now()->toDateString(), 'subtotal' => 620_000, 'discount' => 0, 'delivery_fee' => 0, 'total' => 620_000, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('proforma_lines')->insert(['proforma_id' => $id, 'store_id' => $this->store->id, 'product_id' => $this->coke->id, 'unit_id' => $this->crate, 'description' => 'Coke', 'quantity' => 1, 'unit_price' => 620_000, 'line_total' => 620_000, 'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson("/api/v1/proformas/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('proformas', ['id' => $id]);
        $this->assertDatabaseMissing('proforma_lines', ['proforma_id' => $id]);
        $this->postJson("/api/v1/proformas/{$id}/status", ['status' => 'sent'])->assertNotFound()->assertJsonPath('message', 'This record could not be found. It may have been deleted, or it belongs to another branch: refresh the page or pick its branch.');
    }

    public function test_a_van_salesman_moved_to_another_branch_sees_what_is_loaded(): void
    {
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $w2 = Warehouse::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $b2, 'name' => 'Jeje WH', 'code' => 'JWH', 'type' => 'main', 'is_active' => true]);
        [$rep, $van] = $this->rep();
        // A first trip in the old branch, checked in: the van keeps its (now empty) stock row, marked with the old branch.
        $trip = $this->issue($rep, 1)->assertCreated()->json('trip.id');
        $this->postJson("/api/v1/trips/{$trip}/check-in", ['to_warehouse_id' => $this->w1->id, 'close' => true, 'cash_handed_in' => 0,
            'returns' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1]]])->assertOk();
        // Rows written before the fix, still with the old branch (the migration repairs those).
        $this->putJson("/api/v1/reps/{$rep->id}", ['branch_id' => $b2])->assertOk();
        DB::table('stock_balances')->where('warehouse_id', $van->id)->update(['branch_id' => $this->w1->branch_id]);

        $this->postJson('/api/v1/stock-transfers', ['from_warehouse_id' => $this->w1->id, 'to_warehouse_id' => $w2->id, 'lines' => [['product_id' => $this->coke->id, 'quantity' => 48]]])->assertCreated();
        $this->postJson('/api/v1/trips/issue', ['rep_id' => $rep->id, 'from_warehouse_id' => $w2->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2]]])->assertCreated();
        $this->assertSame($b2, (int) DB::table('stock_balances')->where('warehouse_id', $van->id)->value('branch_id'));

        Sanctum::actingAs($rep->fresh());
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $products = $this->withHeaders(['X-Branch-Id' => ''])->getJson('/api/v1/field/bootstrap')->assertOk()->json('catalogue.products');
        $this->assertSame(24, collect($products)->firstWhere('id', $this->coke->id)['stock']);
    }

    public function test_proformas_belong_to_the_branch_picked(): void
    {
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $make = fn ($branch, $name) => $this->withHeaders(['X-Branch-Id' => (string) $branch])->postJson('/api/v1/proformas', ['customer_name' => $name,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 1, 'unit_price' => 620_000]]])->assertCreated()->json('id');
        $loko = $make($this->w1->branch_id, 'Loko shop');
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $jeje = $make($b2, 'Y2K Store');
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);

        $ids = array_column($this->withHeaders(['X-Branch-Id' => (string) $b2])->getJson('/api/v1/proformas')->assertOk()->json('data'), 'id');
        $this->assertSame([$jeje], $ids);
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $this->assertEqualsCanonicalizing([$loko, $jeje], array_column($this->withHeaders(['X-Branch-Id' => ''])->getJson('/api/v1/proformas')->json('data'), 'id'));
    }

    public function test_the_repair_migration_puts_rows_in_their_warehouses_branch(): void
    {
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        [$rep, $van] = $this->rep();
        $this->issue($rep, 1)->assertCreated();
        DB::table('warehouses')->where('id', $van->id)->update(['branch_id' => $b2]); // moved before the fix: rows left behind
        $this->assertSame(1, DB::table('stock_balances')->where('warehouse_id', $van->id)->where('branch_id', '<>', $b2)->count());
        (require base_path('database/migrations/2026_12_15_100002_branch_rows_follow_their_warehouse.php'))->up();
        $this->assertSame(0, DB::table('stock_balances')->where('warehouse_id', $van->id)->where('branch_id', '<>', $b2)->count());
    }

    /** A fuel voucher raised while one branch is picked used to be written into another branch, which failed outright. */
    public function test_a_fuel_voucher_is_issued_in_the_branch_picked(): void
    {
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $station = $this->postJson('/api/v1/fuel-stations', ['name' => 'Total', 'price_per_litre' => 124_300])->assertCreated()->json('id');
        $this->postJson("/api/v1/fuel-stations/{$station}/top-up", ['amount' => 9_000_000, 'litres' => 43, 'method' => 'cash'])->assertSuccessful();

        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $id = $this->withHeaders(['X-Branch-Id' => (string) $b2])->postJson('/api/v1/fuel-vouchers', [
            'fuel_station_id' => $station, 'recipient_type' => 'other', 'recipient_name' => 'Engr Leke Peters', 'recipient_phone' => '08036102124',
            'litres' => 20, 'note' => 'JERRY CAN',
        ])->assertCreated()->json('id');
        $this->assertDatabaseHas('fuel_vouchers', ['id' => $id, 'branch_id' => $b2]);

        // And it is only in that branch's list.
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $this->assertSame([$id], array_column($this->withHeaders(['X-Branch-Id' => (string) $b2])->getJson('/api/v1/fuel-vouchers')->assertOk()->json('data'), 'id'));
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $this->assertSame([], array_column($this->withHeaders(['X-Branch-Id' => (string) $this->w1->branch_id])->getJson('/api/v1/fuel-vouchers')->json('data'), 'id'));
    }

    /** A record aimed at another branch says so in plain words instead of failing as a server error. */
    public function test_a_write_meant_for_another_branch_is_refused_in_plain_words(): void
    {
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);

        $this->withHeaders(['X-Branch-Id' => (string) $b2])->get('/api/v1/branches'); // put the picked branch in scope
        $thrown = null;
        try {
            \App\Modules\Sales\Models\Proforma::create(['store_id' => $this->store->id, 'branch_id' => $this->w1->branch_id,
                'number' => 'PF-X', 'customer_name' => 'Wrong branch', 'status' => 'draft', 'subtotal' => 0, 'total' => 0, 'created_by' => $this->owner->id]);
        } catch (\App\Support\Tenancy\CrossBranchWrite $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a cross-branch write should be refused');
        $this->assertSame(422, $thrown->render(request())->getStatusCode());
        $this->assertStringContainsString('another branch', $thrown->render(request())->getData()->message);
    }

    /** "Last went out" must read the same clock as the outing listed under it, not an hour behind. */
    public function test_the_last_outing_time_matches_the_outing_in_the_list(): void
    {
        [$rep] = $this->rep('owolabi@a.test');
        $this->issue($rep)->assertSuccessful();

        $out = $this->getJson("/api/v1/trips?rep_id={$rep->id}")->assertOk()->json();
        $listed = $out['data'][0]['opened_at'];
        $summary = $out['summary']['last_at'];

        $this->assertNotNull($summary);
        $this->assertSame(\Carbon\CarbonImmutable::parse($listed)->getTimestamp(), \Carbon\CarbonImmutable::parse($summary)->getTimestamp(),
            'the summary and the list must be the same moment');
        // Both carry their time zone, so a browser cannot read one as local and the other as UTC.
        $this->assertMatchesRegularExpression('/(Z|[+-]\d{2}:?\d{2})$/', $summary, 'the summary date must carry its time zone');
        $this->assertSame(\Carbon\CarbonImmutable::parse($out['summary']['first_at'])->getTimestamp(), \Carbon\CarbonImmutable::parse($summary)->getTimestamp());
    }

    /** A transfer is read in crates and packs, not in the pieces it is stored as, and both ends are named. */
    public function test_a_transfer_is_read_in_crates_and_names_both_warehouses(): void
    {
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $far = Warehouse::withoutGlobalScopes()->create(['store_id' => $this->store->id, 'branch_id' => $b2, 'name' => 'Jeje Store', 'code' => 'JJW', 'is_active' => true]);

        $id = $this->postJson('/api/v1/stock-transfers', [
            'from_warehouse_id' => $this->w1->id, 'to_warehouse_id' => $far->id,
            'lines' => [['product_id' => $this->coke->id, 'quantity' => 72]], // 6 crates of 12
        ])->assertCreated()->json('id');

        // Read while the receiving branch is picked: the sending warehouse is in another branch and must still be named.
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $out = $this->withHeaders(['X-Branch-Id' => (string) $b2])->getJson("/api/v1/stock-transfers/{$id}")->assertOk()->json();

        $this->assertSame($this->w1->name, $out['from_warehouse']['name'] ?? null, 'the sending warehouse must not read "undefined"');
        $this->assertSame('Jeje Store', $out['to_warehouse']['name'] ?? null);

        // The line is stored in bottles but carries the variations, so the screen can write "6 Crates".
        $line = $out['lines'][0];
        $this->assertSame(72, $line['quantity']);
        $this->assertSame(12, $line['packs'][0]['factor'] ?? null);
        $this->assertSame('Crate', $line['packs'][0]['name'] ?? null);
        $this->assertSame('Bottle', $line['base_unit'] ?? null);
    }

    public function test_card_terminals_are_listed_for_the_branch_picked(): void
    {
        $b2 = DB::table('branches')->insertGetId(['store_id' => $this->store->id, 'name' => 'Jeje', 'code' => 'JJ', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $mk = fn ($branch, $name) => $this->postJson('/api/v1/pos-terminals', ['name' => $name, 'branch_id' => $branch])->assertCreated()->json('id');
        $loko = $mk($this->w1->branch_id, 'Loko POS');
        $jeje = $mk($b2, 'Jeje POS');
        $shared = $this->postJson('/api/v1/pos-terminals', ['name' => 'Spare POS'])->assertCreated()->json('id');

        $ids = fn ($branch) => array_column($this->withHeaders(['X-Branch-Id' => (string) $branch])->getJson('/api/v1/pos-terminals')->assertOk()->json('data'), 'id');
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $this->assertEqualsCanonicalizing([$loko, $shared], $ids($this->w1->branch_id));
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $this->assertEqualsCanonicalizing([$jeje, $shared], $ids($b2));
        $this->app->forgetInstance(\App\Support\Tenancy\AccessScope::class);
        $this->assertEqualsCanonicalizing([$loko, $jeje, $shared], $ids(''));
    }
}
