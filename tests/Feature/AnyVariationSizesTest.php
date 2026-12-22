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

/** Variations can be any sizes (4, 6, 12 and 24 bottles): stock is then counted in single bottles behind the scenes. */
class AnyVariationSizesTest extends TestCase
{
    use RefreshDatabase;

    private int $cat;

    private Warehouse $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $this->cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $this->w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
    }

    private function stock(int $productId): int
    {
        return (int) DB::table('stock_balances')->where(['warehouse_id' => $this->w->id, 'product_id' => $productId, 'status' => 'saleable'])->value('quantity');
    }

    private function unitId(array $p, string $name): int
    {
        return (int) collect($p['units'])->first(fn ($u) => $u['unit']['name'] === $name && $u['is_active'])['unit_id'];
    }

    private function sell(int $productId, int $unitId, int $qty, int $kobo): void
    {
        $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w->id, 'lines' => [['product_id' => $productId, 'unit_id' => $unitId, 'quantity' => $qty]],
            'payments' => [['method' => 'cash', 'amount' => $kobo]]])->assertCreated();
    }

    private const SIZES = [['name' => 'Four bottles', 'factor' => 4, 'quantity' => 4], ['name' => 'Six bottles', 'factor' => 6, 'quantity' => 6],
        ['name' => 'Half crate', 'factor' => 12, 'quantity' => 12], ['name' => 'Full crate', 'factor' => 24, 'quantity' => 24]];

    private const PRICES = [['name' => 'Four bottles', 'price' => 1200], ['name' => 'Six bottles', 'price' => 1800], ['name' => 'Half crate', 'price' => 3500], ['name' => 'Full crate', 'price' => 6800]];

    public function test_a_new_product_can_have_any_sizes(): void
    {
        $p = $this->postJson('/api/v1/products', ['name' => 'RGB Coke 50cl', 'sku' => 'C50', 'packaging' => 'rgb', 'category_id' => $this->cat, 'kind' => 'variation',
            'base_unit_name' => 'Pcs', 'base_quantity' => 1, 'count_in_singles' => true, 'units' => self::SIZES, 'prices' => self::PRICES])->assertCreated()->json();

        $this->assertFalse($p['sells_single']);
        app(StockService::class)->move($this->w, $p['id'], 'saleable', 48, 'opening', ['note' => 't']); // 2 full crates
        $this->sell($p['id'], $this->unitId($p, 'Six bottles'), 1, 180000);
        $this->sell($p['id'], $this->unitId($p, 'Four bottles'), 1, 120000);
        $this->assertSame(38, $this->stock($p['id']));

        // The till offers the four variations, never single bottles.
        $pos = collect($this->getJson("/api/v1/pos/catalogue?warehouse_id={$this->w->id}")->assertOk()->json('products'))->firstWhere('id', $p['id']);
        $this->assertEqualsCanonicalizing(['Four bottles', 'Six bottles', 'Half crate', 'Full crate'], collect($pos['units'])->pluck('name')->all());
    }

    public function test_an_existing_product_with_stock_and_sales_moves_to_any_sizes(): void
    {
        // Counted in Four bottles, with a Full crate of 6 of them; 10 Four-bottles in stock and one sold.
        $p = $this->postJson('/api/v1/products', ['name' => 'RGB Coke 50cl', 'sku' => 'C50', 'packaging' => 'rgb', 'category_id' => $this->cat, 'kind' => 'variation',
            'base_unit_name' => 'Four bottles', 'base_quantity' => 4, 'units' => [['name' => 'Full crate', 'factor' => 6, 'quantity' => 24]],
            'prices' => [['name' => 'Four bottles', 'price' => 1200], ['name' => 'Full crate', 'price' => 6800]]])->assertCreated()->json();
        app(StockService::class)->move($this->w, $p['id'], 'saleable', 10, 'opening', ['note' => 't']);
        $this->sell($p['id'], $this->unitId($p, 'Four bottles'), 1, 120000);
        $this->assertSame(9, $this->stock($p['id']));

        // Now: 4, 6, 12 and 24 bottles. Six is not a whole number of Four, so it is counted in bottles from now on.
        $p = $this->putJson("/api/v1/products/{$p['id']}", ['name' => 'RGB Coke 50cl', 'sku' => 'C50', 'packaging' => 'rgb', 'category_id' => $this->cat, 'kind' => 'variation',
            'base_unit_name' => 'Pcs', 'base_quantity' => 1, 'count_in_singles' => true, 'units' => self::SIZES, 'prices' => self::PRICES])->assertOk()->json();

        $this->assertSame(36, $this->stock($p['id'])); // 9 Four-bottles = 36 bottles: nothing lost
        $this->assertSame(36, (int) DB::table('stock_movements')->where('product_id', $p['id'])->sum('quantity'));
        $this->assertSame(4, (int) DB::table('sale_lines')->where('product_id', $p['id'])->value('factor')); // the old sale: 1 Four-bottles = 4 bottles
        $this->assertSame(6800.0, (float) DB::table('product_prices')->where('product_unit_id', collect($p['units'])->first(fn ($u) => $u['unit']['name'] === 'Full crate')['id'])->value('price'));

        $this->sell($p['id'], $this->unitId($p, 'Six bottles'), 1, 180000);
        $this->sell($p['id'], $this->unitId($p, 'Full crate'), 1, 680000);
        $this->assertSame(6, $this->stock($p['id']));
    }

    public function test_sizes_that_divide_evenly_still_count_in_the_smallest(): void
    {
        $p = $this->postJson('/api/v1/products', ['name' => 'Fanta', 'sku' => 'F1', 'packaging' => 'rgb', 'category_id' => $this->cat, 'kind' => 'variation',
            'base_unit_name' => 'Bottle', 'base_quantity' => 1, 'count_in_singles' => false, 'units' => [['name' => 'Crate', 'factor' => 24, 'quantity' => 24]],
            'prices' => [['name' => 'Bottle', 'price' => 300], ['name' => 'Crate', 'price' => 6800]]])->assertCreated()->json();
        $this->assertTrue($p['sells_single']);
        $this->assertSame('Bottle', $p['base_unit']['name']);
    }

    public function test_a_smaller_size_than_the_one_stock_is_counted_in_is_accepted(): void
    {
        // Counted in Six bottles with stock; the form now asks for 4, 12 and 24 (all whole numbers of 4).
        $p = $this->postJson('/api/v1/products', ['name' => 'Sprite', 'sku' => 'S1', 'packaging' => 'rgb', 'category_id' => $this->cat, 'kind' => 'variation',
            'base_unit_name' => 'Six bottles', 'base_quantity' => 6, 'units' => [['name' => 'Full crate', 'factor' => 4, 'quantity' => 24]], 'prices' => [['name' => 'Six bottles', 'price' => 1]]])->assertCreated()->json();
        app(StockService::class)->move($this->w, $p['id'], 'saleable', 8, 'opening', ['note' => 't']); // 48 bottles
        $this->sell($p['id'], $this->unitId($p, 'Six bottles'), 1, 100);

        $p = $this->putJson("/api/v1/products/{$p['id']}", ['name' => 'Sprite', 'sku' => 'S1', 'packaging' => 'rgb', 'category_id' => $this->cat, 'kind' => 'variation',
            'base_unit_name' => 'Four bottles', 'base_quantity' => 4, 'units' => [['name' => 'Half crate', 'factor' => 3, 'quantity' => 12], ['name' => 'Full crate', 'factor' => 6, 'quantity' => 24]]])->assertOk()->json();
        $this->assertSame(42, $this->stock($p['id']));
        $this->assertEqualsCanonicalizing([4, 12, 24], collect($p['units'])->where('is_active', true)->where('is_base', false)->pluck('factor')->all());
    }
}
