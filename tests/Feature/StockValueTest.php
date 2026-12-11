<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\PriceList;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Catalogue\Models\ProductPrice;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The Products page totals: a crate price left on the hidden single bottle must not value every bottle at a crate's price. */
class StockValueTest extends TestCase
{
    use RefreshDatabase;

    public function test_totals_use_only_the_ways_a_product_is_sold(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();

        // Sold in Full crates of 24 (bottles hidden), priced ₦6,150 a crate, cost ₦6,000 a crate.
        $p = $this->postJson('/api/v1/products', ['name' => 'RGB Fanta 50cl', 'sku' => 'F50', 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'variation',
            'base_unit_name' => 'Pcs', 'base_quantity' => 1, 'count_in_singles' => true,
            'units' => [['name' => 'Half crate', 'factor' => 12, 'quantity' => 12], ['name' => 'Full crate', 'factor' => 24, 'quantity' => 24]],
            'prices' => [['name' => 'Half crate', 'price' => 3100, 'cost' => 3000], ['name' => 'Full crate', 'price' => 6150, 'cost' => 6000]]])->assertCreated()->json();
        // What an old upload left behind: the crate price on the hidden bottle.
        $pcs = DB::table('product_units')->where('product_id', $p['id'])->where('is_base', true)->value('id');
        ProductPrice::create(['store_id' => $store->id, 'price_list_id' => PriceList::where('is_default', true)->value('id'), 'product_unit_id' => $pcs, 'price' => 6150]);
        app(StockService::class)->move($w, $p['id'], 'saleable', 100 * 24, 'opening', ['note' => 't']); // 100 crates

        $sum = $this->getJson('/api/v1/products/summary')->assertOk()->json();
        $this->assertSame(100 * 615000, $sum['retail_value']);   // ₦615,000, not 2,400 × ₦6,150 = ₦14.76m
        $this->assertSame(100 * 600000, $sum['inventory_value']); // ₦600,000 from the cost price (nothing received yet)
        $this->assertSame('RGB Fanta 50cl', $sum['breakdown'][0]['name']);
        $this->assertSame(0, $sum['in_stock_without_price']);

        // Analytics shows the same stock value, whole days, and pack sizes as the ways things are sold (no hidden Pcs).
        $a = $this->getJson('/api/v1/analytics?from=2026-11-01&to=2026-11-30')->assertOk()->json();
        $this->assertSame(30, $a['range']['days']);
        $this->assertSame('2026-10-02', $a['previous']['from']);
        $this->assertSame($sum['inventory_value'], $a['catalogue']['stock_value']);
        $this->assertSame($sum['retail_value'], $a['catalogue']['retail_value']);
        $this->assertSame(2, $a['catalogue']['pack_sizes']); // Half crate, Full crate
        $this->assertSame(1, $a['catalogue']['in_stock']);
        $this->assertSame('100 Full crates', $a['catalogue']['slow_movers'][0]['stock']);

        // The stock shown beside a line on the adjustment form: one product, in base units, with its packs to write it.
        $on = $this->getJson("/api/v1/stock/on-hand?product_id={$p['id']}&include_zero=1&warehouse_id={$w->id}")->assertOk()->json('data');
        $this->assertCount(1, $on);
        $this->assertSame(2400, $on[0]['saleable']);
    }
}
