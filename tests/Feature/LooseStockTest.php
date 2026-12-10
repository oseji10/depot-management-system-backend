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

/** Opening stock typed in crates while the product had no variations: found by stock:loose, corrected by receipts:recount. */
class LooseStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_stock_typed_in_crates_is_found_and_corrected(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $p = $this->postJson('/api/v1/products', ['name' => 'RGB Fanta 50cl', 'sku' => '5105678', 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'regular', 'base_unit_name' => 'Pcs'])->assertCreated()->json();

        // Opening stock: 38, meant as crates, counted as 38 bottles.
        $adj = $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $w->id, 'kind' => 'adjustment', 'reason' => 'opening_balance',
            'lines' => [['product_id' => $p['id'], 'status' => 'saleable', 'quantity' => 38, 'unit_cost' => 6000]]])->assertCreated()->json();
        $this->postJson("/api/v1/stock-adjustments/{$adj['id']}/approve")->assertOk();

        // Variations added, then 108 crates received properly.
        $this->putJson("/api/v1/products/{$p['id']}", ['name' => 'RGB Fanta 50cl', 'sku' => '5105678', 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'variation',
            'base_unit_name' => 'Pcs', 'base_quantity' => 1, 'count_in_singles' => true, 'units' => [['name' => 'Half crate', 'factor' => 12, 'quantity' => 12], ['name' => 'Full crate', 'factor' => 24, 'quantity' => 24]]])->assertOk();
        $crate = (int) DB::table('product_units as pu')->join('units as u', 'u.id', '=', 'pu.unit_id')->where('pu.product_id', $p['id'])->where('u.name', 'Full crate')->value('pu.unit_id');
        $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'Coca Cola', 'code' => 'CC'])->assertCreated()->json('id');
        $grn = $this->postJson('/api/v1/goods-receipts', ['supplier_id' => $supplier, 'warehouse_id' => $w->id, 'received_on' => now()->toDateString(), 'supplier_reference' => 'X1',
            'lines' => [['product_id' => $p['id'], 'unit_id' => $crate, 'delivered' => 108, 'unit_cost' => 6000]]])->assertCreated()->json('id');
        $this->postJson("/api/v1/goods-receipts/{$grn}/post")->assertOk();

        $bal = fn () => (int) DB::table('stock_balances')->where(['warehouse_id' => $w->id, 'product_id' => $p['id'], 'status' => 'saleable'])->value('quantity');
        $this->assertSame(38 + 108 * 24, $bal()); // reads 109.58 crates

        $number = DB::table('stock_adjustments')->where('id', $adj['id'])->value('number');
        $this->artisan('stock:loose')->expectsOutputToContain($number)->assertSuccessful();

        $this->artisan('receipts:recount', ['receipt' => $number, '--product' => 'RGB Fanta 50cl'])->assertSuccessful();
        $this->assertSame(38 + 108 * 24, $bal());
        $this->artisan('receipts:recount', ['receipt' => $number, '--product' => 'RGB Fanta 50cl', '--fix' => true])->assertSuccessful();
        $this->assertSame((38 + 108) * 24, $bal()); // 146 crates exactly
        $this->artisan('receipts:recount', ['receipt' => $number, '--product' => 'RGB Fanta 50cl', '--fix' => true])->assertSuccessful();
        $this->assertSame((38 + 108) * 24, $bal());

        $this->artisan('stock:loose')->expectsOutputToContain('Every product')->assertSuccessful();
    }
}
