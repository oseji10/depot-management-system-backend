<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The adjustment form asks no cost: opening stock is valued at the product's cost price (or nothing), never blocked. */
class AdjustmentNoCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_balance_without_a_cost_uses_the_cost_price(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();

        $p = $this->postJson('/api/v1/products', ['name' => 'RGB Fanta 50cl', 'sku' => 'F50', 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'variation',
            'base_unit_name' => 'Pcs', 'base_quantity' => 1, 'count_in_singles' => true,
            'units' => [['name' => 'Full crate', 'factor' => 24, 'quantity' => 24]],
            'prices' => [['name' => 'Full crate', 'price' => 6150, 'cost' => 6000]]])->assertCreated()->json();
        $plain = $this->postJson('/api/v1/products', ['name' => 'Water', 'sku' => 'W1', 'packaging' => 'pet', 'category_id' => $cat, 'kind' => 'regular',
            'base_unit_name' => 'Bottle', 'base_quantity' => 1, 'prices' => [['name' => 'Bottle', 'price' => 100]]])->assertCreated()->json();

        $adj = $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $w->id, 'kind' => 'adjustment', 'reason' => 'opening_balance',
            'lines' => [['product_id' => $p['id'], 'status' => 'saleable', 'quantity' => 10 * 24], ['product_id' => $plain['id'], 'status' => 'saleable', 'quantity' => 5]]])->assertCreated()->json();
        $this->postJson("/api/v1/stock-adjustments/{$adj['id']}/approve")->assertOk();

        $this->assertSame(10 * 600000, (int) DB::table('product_costs')->where('product_id', $p['id'])->value('value')); // 10 crates × ₦6,000
        $this->assertSame(5, (int) DB::table('product_costs')->where('product_id', $plain['id'])->value('quantity'));    // no cost: counted, valued at 0
    }

    /**
     * The same write-off sent twice is one write-off.
     *
     * A slow line and an impatient second click were raising two identical adjustments a minute apart. Somebody then
     * had to spot the pair and reject one — and if nobody did, the stock came off twice. The resend is answered with
     * the adjustment that is already waiting.
     */
    public function test_the_same_adjustment_sent_twice_is_not_raised_twice(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $p = $this->postJson('/api/v1/products', ['name' => 'Fanta', 'sku' => 'F9', 'packaging' => 'rgb', 'category_id' => $cat,
            'kind' => 'regular', 'base_unit_name' => 'Bottle', 'base_quantity' => 1,
            'prices' => [['name' => 'Bottle', 'price' => 100]]])->assertCreated()->json();

        // Stock to write off, otherwise approval has nothing to take.
        $opening = $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $w->id, 'kind' => 'adjustment',
            'reason' => 'opening_balance', 'lines' => [['product_id' => $p['id'], 'status' => 'saleable', 'quantity' => 40]]])
            ->assertCreated()->json('id');
        $this->postJson("/api/v1/stock-adjustments/{$opening}/approve")->assertOk();

        $writeOff = fn () => $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $w->id, 'kind' => 'adjustment',
            'reason' => 'expiry_write_off', 'lines' => [['product_id' => $p['id'], 'status' => 'saleable', 'quantity' => -4]]]);

        $first = $writeOff()->assertCreated()->json();
        $second = $writeOff()->assertOk()->json();

        $this->assertSame($first['id'], $second['id'], 'the second click gets the adjustment already waiting');
        $this->assertSame(1, StockAdjustment::withoutGlobalScopes()->where('warehouse_id', $w->id)->where('reason', 'expiry_write_off')->count());

        // Once it has been decided, a genuine repeat stands on its own.
        $this->postJson("/api/v1/stock-adjustments/{$first['id']}/approve")->assertOk();
        $third = $writeOff()->assertCreated()->json();
        $this->assertNotSame($first['id'], $third['id'], 'a fresh write-off after the first was dealt with is its own document');

        // And a different quantity is never mistaken for a resend.
        $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $w->id, 'kind' => 'adjustment',
            'reason' => 'expiry_write_off', 'lines' => [['product_id' => $p['id'], 'status' => 'saleable', 'quantity' => -5]]])
            ->assertCreated();
        $this->assertSame(3, StockAdjustment::withoutGlobalScopes()->where('warehouse_id', $w->id)->where('reason', 'expiry_write_off')->count());
    }
}
