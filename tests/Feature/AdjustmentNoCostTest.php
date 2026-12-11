<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\ProductCategory;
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
}
