<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Prices typed on the product form, price history, the Products page figures, and one kind per product. */
class ProductPricesTest extends TestCase
{
    use RefreshDatabase;

    public function test_prices_on_the_product_form_history_and_summary(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $base = ['name' => 'Limca 50cl', 'sku' => 'LIM50', 'packaging' => 'rgb', 'category_id' => $cat];

        // A Variation product, with a price for each variation.
        $p = $this->postJson('/api/v1/products', $base + ['kind' => 'variation', 'base_unit_name' => 'Bottle', 'base_quantity' => 1,
            'units' => [['name' => 'Crate', 'factor' => 24, 'quantity' => 24]],
            'prices' => [['name' => 'Bottle', 'price' => 300], ['name' => 'Crate', 'price' => 6800]]])->assertCreated()->json();
        $this->assertSame('variation', $p['kind']);

        $row = collect($this->getJson('/api/v1/products')->json('data'))->firstWhere('id', $p['id']);
        $this->assertEqualsCanonicalizing([300.0, 6800.0], collect($row['units'])->pluck('price')->all());

        // Changing the crate price is recorded with old and new.
        $this->putJson("/api/v1/products/{$p['id']}", $base + ['kind' => 'variation', 'base_unit_name' => 'Bottle', 'base_quantity' => 1,
            'units' => [['name' => 'Crate', 'factor' => 24, 'quantity' => 24]], 'prices' => [['name' => 'Crate', 'price' => 7000]]])->assertOk();
        $hist = $this->getJson("/api/v1/products/price-history?product_id={$p['id']}")->assertOk()->json('data');
        $this->assertEquals(['Crate', 6800, 7000, 'Ada'], [$hist[0]['sold_as'], $hist[0]['old_price'], $hist[0]['new_price'], $hist[0]['user']]);
        $this->assertCount(3, $hist);

        // Products page figures: 48 bottles in stock at ₦300 each = ₦14,400 retail; one product, not out of stock.
        app(StockService::class)->move($w, $p['id'], 'saleable', 48, 'opening', ['note' => 't']);
        $sum = $this->getJson('/api/v1/products/summary')->assertOk()->json();
        $this->assertSame(1_440_000, $sum['retail_value']);
        $this->assertSame(0, $sum['out_of_stock']);

        // One kind only: switching it to Regular stops the crate selling.
        $this->putJson("/api/v1/products/{$p['id']}", $base + ['kind' => 'regular'])->assertOk();
        $prod = Product::with('units')->findOrFail($p['id']);
        $this->assertSame('regular', $prod->kind);
        $this->assertFalse($prod->sells($prod->units->first(fn ($u) => ! $u->is_base)));
    }
}
