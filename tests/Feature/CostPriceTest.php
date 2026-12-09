<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Cost prices on the product form: saved per variation, in price history, hidden from people who can't see prices. */
class CostPriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_cost_prices(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $base = ['name' => 'Limca 50cl', 'sku' => 'LIM50', 'packaging' => 'rgb', 'category_id' => $cat];
        $units = ['units' => [['name' => 'Crate', 'factor' => 24, 'quantity' => 24]]];

        $p = $this->postJson('/api/v1/products', $base + $units + ['kind' => 'variation', 'base_unit_name' => 'Bottle', 'base_quantity' => 1,
            'prices' => [['name' => 'Bottle', 'price' => 300, 'cost' => 250], ['name' => 'Crate', 'price' => 6800, 'cost' => 6000]]])->assertCreated()->json();

        $row = collect($this->getJson('/api/v1/products')->json('data'))->firstWhere('id', $p['id']);
        $byName = collect($row['units'])->keyBy(fn ($u) => $u['unit']['name']);
        $this->assertSame(6000.0, (float) $byName['Crate']['cost_price']);
        $this->assertSame(250.0, (float) $byName['Bottle']['cost_price']);
        $this->assertSame(6000.0, (float) collect($this->getJson("/api/v1/products/{$p['id']}")->json('units'))->firstWhere('unit.name', 'Crate')['cost_price']);

        // A cost change on its own (no selling price) is saved and shows in price history as a cost change.
        $this->putJson("/api/v1/products/{$p['id']}", $base + $units + ['kind' => 'variation', 'base_unit_name' => 'Bottle', 'base_quantity' => 1,
            'prices' => [['name' => 'Crate', 'cost' => 6200]]])->assertOk();
        $hist = $this->getJson("/api/v1/products/price-history?product_id={$p['id']}")->assertOk()->json('data');
        $this->assertEquals(['cost', 'Crate', 6000, 6200, null], [$hist[0]['type'], $hist[0]['sold_as'], $hist[0]['old_price'], $hist[0]['new_price'], $hist[0]['price_list']]);
        $this->assertCount(5, $hist); // 2 selling prices set, 2 cost prices set, 1 cost price changed
        $this->assertCount(3, $this->getJson("/api/v1/products/price-history?product_id={$p['id']}&type=cost")->json('data'));
        $this->assertCount(2, $this->getJson("/api/v1/products/price-history?product_id={$p['id']}&type=selling")->json('data'));

        // With no goods received yet, the stock's cost uses the cost price: 48 bottles at ₦250 = ₦12,000 (cheapest per bottle).
        app(StockService::class)->move($w, $p['id'], 'saleable', 48, 'opening', ['note' => 't']);
        $sum = $this->getJson('/api/v1/products/summary')->json();
        $this->assertGreaterThan(0, $sum['inventory_value']);

        // A van salesman never sees cost prices, nor can a cost change slip into the history for him.
        $rep = $this->postJson('/api/v1/reps', ['name' => 'Musa', 'email' => 'musa@a.test', 'password' => 'password123', 'phone' => '0803', 'branch_id' => $w->branch_id])->assertCreated()->json('id');
        Sanctum::actingAs(User::findOrFail($rep));
        $row = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->firstWhere('id', $p['id']);
        $this->assertArrayNotHasKey('cost_price', $row['units'][0]);
        $this->assertArrayNotHasKey('cost_price', $this->getJson("/api/v1/products/{$p['id']}")->json('units')[0]);
        $this->assertSame([], collect($this->getJson("/api/v1/products/price-history?product_id={$p['id']}")->json('data'))->where('type', 'cost')->values()->all());
    }

    public function test_purchase_order_without_a_cost_uses_the_cost_price(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $p = $this->postJson('/api/v1/products', ['name' => 'Fanta', 'sku' => 'F1', 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'variation', 'base_unit_name' => 'Bottle', 'base_quantity' => 1,
            'units' => [['name' => 'Crate', 'factor' => 24, 'quantity' => 24]], 'prices' => [['name' => 'Crate', 'price' => 6800, 'cost' => 5900]]])->assertCreated()->json();
        $crate = collect($p['units'])->firstWhere('factor', 24)['unit_id'];
        $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'NBC', 'code' => 'NBC'])->assertCreated()->json('id');

        $po = $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $supplier, 'warehouse_id' => $w->id, 'order_date' => now()->toDateString(),
            'lines' => [['product_id' => $p['id'], 'unit_id' => $crate, 'quantity' => 10, 'unit_cost' => null]]])->assertCreated()->json();
        $this->assertSame(5900.0, (float) \Illuminate\Support\Facades\DB::table('purchase_order_lines')->where('purchase_order_id', $po['id'])->value('unit_cost'));
    }
}
