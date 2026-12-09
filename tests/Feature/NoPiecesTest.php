<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Stock is shown in the ways a product is sold, never as pieces: the screens get the variations to write it with. */
class NoPiecesTest extends TestCase
{
    use RefreshDatabase;

    public function test_expiry_and_stock_counts_carry_the_ways_a_product_is_sold(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();

        // Counted in pieces nobody buys; sold by the Small (6) and the Large (24).
        $id = $this->postJson('/api/v1/products', ['name' => '5alive', 'sku' => 'FIVE', 'packaging' => 'pet', 'category_id' => $cat, 'tracks_expiry' => true,
            'base_unit_name' => 'Pcs', 'units' => [['name' => 'Small', 'factor' => 6, 'quantity' => 6], ['name' => 'Large', 'factor' => 24, 'quantity' => 24]],
            'sells_single' => false, 'sells_variations' => true, 'sells_group' => false])->assertCreated()->json('id');
        app(StockService::class)->move($w, $id, 'saleable', 48, 'opening', ['note' => 't']);

        // Stock on hand with no expiry date yet: the screen gets the Large and Small, and is told pieces are not sold.
        $u = collect($this->getJson('/api/v1/stock/expiry')->assertOk()->json('untracked'))->firstWhere('product.id', $id);
        $this->assertSame(48, $u['quantity']);
        $this->assertFalse($u['product']['base_sold']);
        $this->assertSame(['Large', 'Small'], array_column($u['product']['packs'], 'name'));

        // A stock count line knows the product is not sold in pieces.
        $count = $this->postJson('/api/v1/stock-counts', ['warehouse_id' => $w->id])->assertCreated()->json('id');
        $line = collect($this->getJson("/api/v1/stock-counts/{$count}")->assertOk()->json('lines'))->firstWhere('product_id', $id);
        $this->assertFalse($line['product']['sells_single']);
        $this->assertSame(1, DB::table('stock_balances')->where('product_id', $id)->count());

        // What to buy is written with the same variations.
        $this->putJson('/api/v1/stock/reorder-levels', ['warehouse_id' => $w->id, 'product_id' => $id, 'min_quantity' => 96])->assertSuccessful();
        $r = collect($this->getJson('/api/v1/stock/reorder-suggestions')->assertOk()->json('data'))->firstWhere('product.id', $id);
        $this->assertSame('Pcs', $r['base_unit']);
        $this->assertSame('Large', $r['packs'][0]['name']);
    }
}
