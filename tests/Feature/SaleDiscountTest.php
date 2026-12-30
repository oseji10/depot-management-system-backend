<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalogue\Models\PriceList;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Catalogue\Models\Unit;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Sales\Models\Customer;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Giving a discount, the two ways a depot actually gives one: off one product, or off the whole bill.
 *
 * Money is kobo. A crate costs 6,000 naira and sells for 6,200 (620,000 kobo).
 */
class SaleDiscountTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private Warehouse $w1;
    private Product $coke;
    private Supplier $supplier;
    private Customer $customer;
    private int $crate;
    private int $bottle;
    private int $refSeq = 7100;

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

        $this->supplier = Supplier::create(['store_id' => $this->store->id, 'name' => 'Coca-Cola Bottling', 'code' => 'CCB', 'is_manufacturer' => true]);
        $this->customer = Customer::create(['store_id' => $this->store->id, 'name' => 'Mama Put', 'type' => 'retail', 'phone' => '08031112222', 'credit_limit' => 5_000_000]);
        $this->receive(20);
    }

    private function receive(int $crates): void
    {
        $id = $this->postJson('/api/v1/goods-receipts', [
            'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->w1->id, 'received_on' => now()->toDateString(),
            'supplier_reference' => 'WB-'.$this->refSeq++,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'delivered' => $crates, 'unit_cost' => 6000]],
        ])->assertCreated()->json('id');

        $this->postJson("/api/v1/goods-receipts/{$id}/post")->assertOk();
    }

    /** Two crates at the list price, paid in cash, with whatever discount is passed. */
    private function sell(array $extra = [], int $crates = 2, int $pay = 0): \Illuminate\Testing\TestResponse
    {
        $each = (int) ($extra['line']['unit_price'] ?? 620_000);
        $goods = max(1, $each * $crates - (int) ($extra['discount'] ?? 0));

        return $this->postJson('/api/v1/sales', [
            'warehouse_id' => $this->w1->id, 'channel' => 'counter', 'customer_id' => $this->customer->id,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => $crates, ...($extra['line'] ?? [])]],
            'payments' => [['method' => 'cash', 'amount' => $pay ?: $goods]],
            ...(isset($extra['discount']) ? ['discount' => $extra['discount']] : []),
        ]);
    }

    public function test_a_discount_comes_off_one_product_or_off_the_whole_purchase(): void
    {
        // Nothing off: the bill is the list price.
        $this->sell()->assertCreated()->assertJsonPath('subtotal', 1_240_000)->assertJsonPath('discount_total', 0)->assertJsonPath('total', 1_240_000);

        // Off one product: the crate goes out at 6,000 instead of 6,200.
        $this->sell(['line' => ['unit_price' => 600_000]])->assertCreated()
            ->assertJsonPath('subtotal', 1_240_000)->assertJsonPath('discount_total', 40_000)->assertJsonPath('total', 1_200_000);

        // Off the whole purchase: 400 naira off the bill, with every line still at its list price.
        $sale = $this->sell(['discount' => 40_000])->assertCreated()
            ->assertJsonPath('subtotal', 1_240_000)->assertJsonPath('discount_total', 40_000)->assertJsonPath('total', 1_200_000)
            ->assertJsonPath('payment_status', 'paid')->json();

        $this->assertSame(620_000, (int) $sale['lines'][0]['unit_price'], 'the line keeps its list price');

        // Both at once add up: 200 off the crate (2 crates = 400) and 400 off the bill.
        $this->sell(['line' => ['unit_price' => 600_000], 'discount' => 40_000])->assertCreated()
            ->assertJsonPath('discount_total', 80_000)->assertJsonPath('total', 1_160_000);
    }

    public function test_the_discount_cannot_be_worth_more_than_the_goods(): void
    {
        $this->sell(['discount' => 1_240_001])->assertUnprocessable()->assertJsonValidationErrors('discount');

        // Everything off is not a sale: it is a free issue, which is a stock adjustment.
        $this->sell(['discount' => 1_240_000], 2, 1)->assertUnprocessable();
    }

    public function test_a_discount_off_the_purchase_needs_the_same_permission_as_one_off_a_product(): void
    {
        $cashier = User::create(['store_id' => $this->store->id, 'name' => 'Bisi', 'email' => 'bisi@a.test', 'password' => bcrypt('password123')]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
        $role = Role::where('name', 'Sales Cashier')->where('store_id', $this->store->id)->firstOrFail();
        $role->revokePermissionTo('sales.discount');
        $cashier->assignRole($role);

        Sanctum::actingAs($cashier->refresh());

        // Both ways are shut to her, with the same wording the price override already uses.
        $this->sell(['discount' => 40_000])->assertUnprocessable()->assertJsonValidationErrors('discount');
        $this->sell(['line' => ['unit_price' => 600_000]])->assertUnprocessable();

        // Selling at the list price is still her job.
        $this->sell()->assertCreated()->assertJsonPath('discount_total', 0);
    }

    public function test_the_money_posted_to_the_books_is_the_discounted_amount(): void
    {
        $sale = $this->sell(['discount' => 40_000])->assertCreated()->json();

        $posted = \Illuminate\Support\Facades\DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.posting_key', "sale:{$sale['id']}:{$sale['number']}")
            ->where('accounts.role', 'sales')->sum('journal_lines.credit');

        $this->assertSame(1_200_000, (int) $posted, 'the books show what the customer was charged, not the list price');
    }

    public function test_a_quote_given_at_a_discount_is_sold_at_that_discount(): void
    {
        $id = $this->postJson('/api/v1/proformas', [
            'customer_id' => $this->customer->id, 'customer_name' => 'Mama Put', 'issued_on' => now()->toDateString(), 'discount' => 40_000,
            'lines' => [['product_id' => $this->coke->id, 'unit_id' => $this->crate, 'quantity' => 2, 'unit_price' => 620_000]],
        ])->assertCreated()->assertJsonPath('total', 1_200_000)->json('id');

        $out = $this->postJson("/api/v1/proformas/{$id}/convert", ['warehouse_id' => $this->w1->id])->assertOk()->json();

        // The customer accepted 12,000 naira, so that is what the sale charges.
        $this->getJson("/api/v1/sales/{$out['sale_id']}")->assertOk()
            ->assertJsonPath('total', 1_200_000)->assertJsonPath('discount_total', 40_000);
    }
}
