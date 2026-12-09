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

    public function test_a_regular_product_counted_in_pieces_is_sold_in_its_pack_and_messages_never_say_pieces(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();

        // Like 5Alive Berry Burst: Regular, counted in Pcs, a Big of 24 switched off, priced on the Pcs.
        $id = $this->postJson('/api/v1/products', ['name' => 'Berry Burst', 'sku' => 'BB', 'packaging' => 'pet', 'category_id' => $cat, 'kind' => 'variation',
            'base_unit_name' => 'Pcs', 'base_quantity' => 1, 'units' => [['name' => 'Big', 'factor' => 24, 'quantity' => 24]]])->assertCreated()->json('id');
        $this->putJson("/api/v1/products/{$id}", ['name' => 'Berry Burst', 'sku' => 'BB', 'packaging' => 'pet', 'category_id' => $cat, 'kind' => 'regular',
            'base_unit_name' => 'Pcs', 'prices' => [['name' => 'Pcs', 'price' => 5150]]])->assertOk();
        // Switched to Regular: still sold by the Big behind the scenes, priced on it, shown as Regular.
        $r = \App\Modules\Catalogue\Models\Product::with('units.unit')->findOrFail($id);
        $this->assertSame('regular', $r->kind);
        $this->assertSame(['Big'], $r->units->where('is_active', true)->where('is_base', false)->map(fn ($u) => $u->unit->name)->values()->all());
        $this->assertEquals(5150, DB::table('product_prices')->where('product_unit_id', $r->units->first(fn ($u) => $u->unit->name === 'Big')->id)->value('price'));
        $this->assertTrue($r->sells($r->units->first(fn ($u) => $u->unit->name === 'Big')));
        $this->assertFalse($r->sells($r->units->firstWhere('is_base', true)));
        // A Regular product reads as a plain number everywhere, never "Bigs" or pieces.
        app(StockService::class)->move($w, $id, 'saleable', 480, 'opening', ['note' => 't']);
        $this->assertSame('20', \App\Support\Qty::text($r, 480));
        $row = collect($this->getJson('/api/v1/stock/on-hand')->assertOk()->json('data'))->firstWhere('product.id', $id);
        $this->assertSame('', $row['product']['pack']['name']);
        $this->assertSame(24, $row['product']['pack']['factor']);
        app(StockService::class)->move($w, $id, 'saleable', -480, 'adjustment', ['note' => 't']);

        // An older one, before this was in place:
        DB::table('products')->where('id', $id)->update(['kind' => null]);
        DB::table('product_prices')->delete();
        DB::table('product_prices')->insert(['store_id' => $store->id, 'price_list_id' => DB::table('price_lists')->value('id'), 'product_unit_id' => $r->units->firstWhere('is_base', true)->id, 'price' => 5150, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_units')->where('product_id', $id)->where('is_base', false)->update(['is_active' => false]);
        DB::table('products')->where('id', $id)->update(['sells_single' => true, 'sells_variations' => false]);
        app(StockService::class)->move($w, $id, 'saleable', 480, 'opening', ['note' => 't']);

        (include database_path('migrations/2026_12_09_100001_no_selling_in_pieces.php'))->up();

        $p = \App\Modules\Catalogue\Models\Product::with('units.unit')->findOrFail($id);
        $big = $p->units->first(fn ($u) => $u->unit->name === 'Big');
        $this->assertTrue((bool) $big->is_active);
        $this->assertFalse((bool) $p->sells_single);
        $this->assertEquals(5150, DB::table('product_prices')->where('product_unit_id', $big->id)->value('price'));
        $this->assertSame(480, (int) DB::table('stock_balances')->where('product_id', $id)->sum('quantity'));

        // Quantities are written in the pack, never in pieces.
        $this->assertSame('20 Bigs', \App\Support\Qty::text($p, 480));
        $this->assertSame('0.5 Bigs', \App\Support\Qty::text($p, 12));
        try {
            app(StockService::class)->move($w, $id, 'saleable', -504, 'adjustment', ['note' => 't']);
            $this->fail('Expected not enough stock');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertStringContainsString('20 Bigs available, 21 Bigs needed', $e->getMessage());
            $this->assertStringNotContainsStringIgnoringCase('pcs', $e->getMessage());
        }
    }
}