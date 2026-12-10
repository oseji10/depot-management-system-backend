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

/** GRN-000004: 377 crates went in as 377 bottles because the product had no variations yet. The command corrects it. */
class RecountReceiptTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_receipt_counted_in_single_items_is_corrected(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'Coca Cola', 'code' => 'CC'])->assertCreated()->json('id');

        // Like a bulk-uploaded product: counted in Pcs, no variations.
        $p = $this->postJson('/api/v1/products', ['name' => 'RGB Coke 50cl', 'sku' => '5103091', 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'regular', 'base_unit_name' => 'Pcs'])->assertCreated()->json();
        $pcs = $p['base_unit_id'];
        $grn = $this->postJson('/api/v1/goods-receipts', ['supplier_id' => $supplier, 'warehouse_id' => $w->id, 'received_on' => now()->toDateString(), 'supplier_reference' => '2007975461',
            'lines' => [['product_id' => $p['id'], 'unit_id' => $pcs, 'delivered' => 378, 'damaged' => 1, 'reason' => 'broken', 'unit_cost' => 6000]]])->assertCreated()->json();
        $this->postJson("/api/v1/goods-receipts/{$grn['id']}/post")->assertOk();

        // Variations added afterwards: 377 bottles now read as 15.71 crates.
        $this->putJson("/api/v1/products/{$p['id']}", ['name' => 'RGB Coke 50cl', 'sku' => '5103091', 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'variation',
            'base_unit_name' => 'Pcs', 'base_quantity' => 1, 'count_in_singles' => true, 'units' => [
                ['name' => 'Four bottles', 'factor' => 4, 'quantity' => 4], ['name' => 'Six bottles', 'factor' => 6, 'quantity' => 6],
                ['name' => 'Half crate', 'factor' => 12, 'quantity' => 12], ['name' => 'Full crate', 'factor' => 24, 'quantity' => 24]]])->assertOk();
        $bal = fn ($status) => (int) DB::table('stock_balances')->where(['warehouse_id' => $w->id, 'product_id' => $p['id'], 'status' => $status])->value('quantity');
        $this->assertSame(377, $bal('saleable'));

        $number = DB::table('goods_receipts')->where('id', $grn['id'])->value('number');
        $this->artisan('receipts:recount', ['receipt' => $number])->assertSuccessful();
        $this->assertSame(377, $bal('saleable')); // report only

        $this->artisan('receipts:recount', ['receipt' => $number, '--fix' => true])->assertSuccessful();
        $this->assertSame(377 * 24, $bal('saleable'));
        $this->assertSame(24, $bal('damaged'));
        $this->assertSame(24, (int) DB::table('goods_receipt_lines')->where('goods_receipt_id', $grn['id'])->value('factor'));
        $cost = DB::table('product_costs')->where('product_id', $p['id'])->first();
        $this->assertSame(377 * 24, (int) $cost->quantity);
        $this->assertSame(377 * 6000 * 100, (int) $cost->value); // the money is unchanged: ₦250 a bottle

        // Running it again changes nothing.
        $this->artisan('receipts:recount', ['receipt' => $number, '--fix' => true])->assertSuccessful();
        $this->assertSame(377 * 24, $bal('saleable'));

        // The Stock on hand page's product panel: where it is, and its supply history.
        $d = $this->getJson("/api/v1/stock/products/{$p['id']}")->assertOk()->json();
        $this->assertSame(377 * 24, $d['where'][0]['saleable']);
        $this->assertSame('Full crate', $d['supply'][0]['unit']);
        $this->assertSame(377, $d['supply'][0]['accepted']);
        $this->assertSame(377 * 24, $d['supply_summary']['received_base']);
        $this->assertSame(['Coca Cola'], $d['supply_summary']['suppliers']);
        $this->assertEquals(2262000, $d['supply_summary']['value']);
        $this->assertNotEmpty($d['movements']);
        $this->getJson('/api/v1/stock/low-stock')->assertOk();

        // And the receipt can still be reversed cleanly.
        $this->postJson("/api/v1/goods-receipts/{$grn['id']}/reverse", ['reason' => 'test'])->assertOk();
        $this->assertSame(0, $bal('saleable'));
        $this->assertSame(0, $bal('damaged'));
    }
}
