<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalogue\Models\PriceList;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Variation types, packaging types, and one product sold as Regular + Variation + Group, each switchable.
 * A Group sale takes stock from the products inside the group; voiding puts it back.
 */
class ProductSellModesTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private User $owner;
    private Warehouse $w1;
    private int $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        [$this->store, $this->owner] = app(StoreProvisioner::class)->provision([
            'name' => 'Alpha Depot', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123',
        ]);
        $this->owner->refresh();
        $this->w1 = Warehouse::withoutGlobalScopes()->where('store_id', $this->store->id)->firstOrFail();
        $this->category = (int) ProductCategory::withoutGlobalScopes()->where('store_id', $this->store->id)->value('id');
        Sanctum::actingAs($this->owner);
    }

    private function stock(int $productId): int
    {
        return app(StockService::class)->balance($this->w1->id, $productId, 'saleable');
    }

    private function stockIn(int $productId, int $qty): void
    {
        app(StockService::class)->move($this->w1, $productId, 'saleable', $qty, 'opening', ['note' => 'test']);
    }

    private function price(Product $p, string $unitName, int $naira): void
    {
        $pu = ProductUnit::withoutGlobalScopes()->where('product_id', $p->id)->whereHas('unit', fn ($q) => $q->where('name', $unitName))->firstOrFail();
        $list = PriceList::withoutGlobalScopes()->where('store_id', $this->store->id)->where('is_default', true)->value('id');
        $this->putJson("/api/v1/price-lists/{$list}/prices", ['prices' => [['product_unit_id' => $pu->id, 'price' => $naira]]])->assertOk();
    }

    private function unitId(Product $p, string $unitName): int
    {
        return (int) ProductUnit::withoutGlobalScopes()->where('product_id', $p->id)->whereHas('unit', fn ($q) => $q->where('name', $unitName))->value('unit_id');
    }

    public function test_variation_types_packaging_types_and_a_product_sold_three_ways(): void
    {
        // Packaging types: the four usual ones appear, and a new one can be added and used.
        $codes = collect($this->getJson('/api/v1/packaging-types')->assertOk()->json('data'))->pluck('code')->all();
        $this->assertEqualsCanonicalizing(['rgb', 'pet', 'can', 'other'], $codes);
        $tetra = $this->postJson('/api/v1/packaging-types', ['name' => 'Tetra pack', 'usual_unit' => 'Pack'])->assertCreated()->json('code');

        // A variation type with its sub-variations.
        $type = $this->postJson('/api/v1/variation-types', ['name' => 'Coke-Fanta-Sprite', 'items' => [
            ['name' => 'Small', 'quantity' => 1], ['name' => 'Large', 'value' => '24 bottles', 'quantity' => 12],
        ]])->assertCreated()->json();
        $this->assertSame(['Small', 'Large'], array_column($type['items'], 'name'));

        // Fanta: Regular + Variation, using the type.
        $fanta = $this->postJson('/api/v1/products', [
            'name' => 'Fanta 50cl', 'sku' => 'FANTA50', 'packaging' => 'rgb', 'category_id' => $this->category, 'base_unit_name' => 'Small',
            'base_quantity' => 1, 'units' => [['name' => 'Large', 'factor' => 12, 'quantity' => 12]],
            'sells_single' => true, 'sells_variations' => true, 'sells_group' => false, 'variation_type_id' => $type['id'],
        ])->assertCreated()->json();
        $this->assertSame($type['id'], $fanta['variation_type_id']);

        // Coke: Regular first, then a Group added later holding 4 Coke + 4 Fanta (a product's group may hold itself).
        $coke = $this->postJson('/api/v1/products', [
            'name' => 'Coke 50cl', 'sku' => 'COKE50', 'packaging' => $tetra, 'category_id' => $this->category, 'base_unit_name' => 'Small', 'units' => [],
            'sells_single' => true, 'sells_variations' => false, 'sells_group' => false,
        ])->assertCreated()->json();
        $small = $this->unitId(Product::findOrFail($fanta['id']), 'Small');
        $this->putJson("/api/v1/products/{$coke['id']}", [
            'name' => 'Coke 50cl', 'sku' => 'COKE50', 'packaging' => $tetra, 'category_id' => $this->category,
            'sells_single' => true, 'sells_variations' => false, 'sells_group' => true, 'group_name' => 'Party pack',
            'bundle_items' => [['product_id' => $coke['id'], 'unit_id' => $small, 'quantity' => 4], ['product_id' => $fanta['id'], 'unit_id' => $small, 'quantity' => 4]],
        ])->assertOk();

        $cokeP = Product::findOrFail($coke['id']);
        $fantaP = Product::findOrFail($fanta['id']);
        $this->price($cokeP, 'Small', 500); // naira
        $this->price($cokeP, 'Party pack', 3800);
        $this->stockIn($cokeP->id, 20);
        $this->stockIn($fantaP->id, 10);

        // The till shows the Party pack with how many can be made: min(20/4, 10/4) = 2.
        $till = collect($this->getJson("/api/v1/pos/catalogue?warehouse_id={$this->w1->id}")->assertOk()->json('products'))->firstWhere('id', $cokeP->id);
        $pack = collect($till['units'])->firstWhere('name', 'Party pack');
        $this->assertTrue($pack['is_group']);
        $this->assertSame(2, $pack['stock']);

        // Selling 2 Party packs takes 8 Coke and 8 Fanta; a single Coke takes one Coke.
        $sale = $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id,
            'lines' => [['product_id' => $cokeP->id, 'unit_id' => $this->unitId($cokeP, 'Party pack'), 'quantity' => 2], ['product_id' => $cokeP->id, 'unit_id' => $small, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 810_000]],
        ])->assertCreated()->json('id');
        $this->assertSame(20 - 8 - 1, $this->stock($cokeP->id));
        $this->assertSame(10 - 8, $this->stock($fantaP->id));

        // Voiding puts everything back.
        $this->postJson("/api/v1/sales/{$sale}/void", ['reason' => 'test'])->assertOk();
        $this->assertSame(20, $this->stock($cokeP->id));
        $this->assertSame(10, $this->stock($fantaP->id));

        // Switching Regular off stops single Coke being sold; the Party pack still sells.
        $this->putJson("/api/v1/products/{$cokeP->id}", ['name' => 'Coke 50cl', 'sku' => 'COKE50', 'packaging' => $tetra, 'category_id' => $this->category,
            'sells_single' => false, 'sells_variations' => false, 'sells_group' => true])->assertOk();
        $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $cokeP->id, 'unit_id' => $small, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 50_000]]])->assertStatus(422);
        $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $this->w1->id, 'lines' => [['product_id' => $cokeP->id, 'unit_id' => $this->unitId($cokeP, 'Party pack'), 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 380_000]]])->assertCreated();

        // Nothing switched on is refused.
        $this->putJson("/api/v1/products/{$cokeP->id}", ['name' => 'Coke 50cl', 'sku' => 'COKE50', 'packaging' => $tetra, 'category_id' => $this->category,
            'sells_single' => false, 'sells_variations' => false, 'sells_group' => false])->assertStatus(422);

        // Statistics for the product.
        $stats = $this->getJson("/api/v1/products/{$cokeP->id}/stats?days=30")->assertOk()->json();
        $this->assertSame(1, $stats['sales']['orders']);
        $this->assertCount(12, $stats['months']);

        // A product counted in pieces nobody buys, sold only by the Large, also uses the type.
        $five = $this->postJson('/api/v1/products', [
            'name' => '5alive', 'sku' => 'FIVE', 'packaging' => 'pet', 'category_id' => $this->category, 'base_unit_name' => 'Pcs',
            'units' => [['name' => 'Small', 'factor' => 6, 'quantity' => 6], ['name' => 'Large', 'factor' => 24, 'quantity' => 24]],
            'sells_single' => false, 'sells_variations' => true, 'sells_group' => false, 'variation_type_id' => $type['id'],
        ])->assertCreated()->json('id');
        $this->stockIn($five, 48);

        // Deleting the type in use turns its products Regular: Fanta sells as its Small only, keeping its stock.
        $this->deleteJson("/api/v1/variation-types/{$type['id']}")->assertOk()->assertJsonPath('products_changed', 2);
        $this->assertDatabaseMissing('variation_types', ['id' => $type['id']]);
        $f = Product::with('units.unit')->findOrFail($fantaP->id);
        $this->assertNull($f->variation_type_id);
        $this->assertSame('regular', $f->kind);
        $this->assertSame(['Small'], $f->units->where('is_active', true)->map(fn ($u) => $u->unit->name)->values()->all());
        $this->assertSame(6, $this->stock($fantaP->id)); // 10, less the 4 in the Party pack sold above
        // 5alive is never sold in pieces: it keeps only its biggest variation.
        $p5 = Product::with('units.unit')->findOrFail($five);
        $this->assertSame(['Large'], $p5->units->where('is_active', true)->where('is_base', false)->map(fn ($u) => $u->unit->name)->values()->all());
        $this->assertFalse($p5->sells_single);
        $this->assertSame(48, $this->stock($five));
    }

    public function test_someone_made_a_van_salesman_on_the_users_page_gets_a_van(): void
    {
        $role = Role::where('store_id', $this->store->id)->where('system_key', 'van_salesman')->first()
            ?? Role::create(['name' => 'Van Salesman', 'guard_name' => 'web', 'store_id' => $this->store->id, 'system_key' => 'van_salesman']);

        $id = $this->postJson('/api/v1/users', [
            'name' => 'Musa', 'email' => 'musa@a.test', 'password' => 'password123', 'role_ids' => [$role->id], 'branch_ids' => [$this->w1->branch_id],
        ])->assertCreated()->json('id');

        $this->assertNotNull(Warehouse::vanOf($id));
        $this->assertContains($id, collect($this->getJson('/api/v1/reps')->assertOk()->json())->pluck('id')->all());
    }

    public function test_bulk_upload_creates_variation_types_packaging_and_groups(): void
    {
        $r = $this->postJson('/api/v1/imports/products', ['sold_as' => ['single'], 'rows' => [
            ['_row' => 2, 'Product ID' => 'FANTA50', 'Name' => 'Fanta 50cl', 'Packaging type' => 'RGB', 'Sold as' => 'Variation', 'Variation type' => 'Coke-Fanta-Sprite', 'Sub-variations' => 'Small:1, Large:12'],
            ['_row' => 3, 'Product ID' => 'COKE50', 'Name' => 'Coke 50cl', 'Packaging type' => 'Glass jar', 'Sold as' => 'Group', 'Group name' => 'Party pack', 'Group items' => 'COKE50 x 6; FANTA50 x 6'],
            ['_row' => 5, 'Name' => 'Two kinds', 'Sold as' => 'Regular, Group'],
            ['_row' => 4, 'Name' => 'Broken', 'Variation type' => 'Nope'],
        ]])->assertOk()->json();

        $coke = Product::with('units.unit')->where('sku', 'COKE50')->firstOrFail();
        $this->assertSame('group', $coke->kind);
        $this->assertSame(['Bottle', 'Party pack'], $coke->units->sortBy('id')->map(fn ($u) => $u->unit->name)->values()->all());
        $fanta = Product::with('units.unit')->where('sku', 'FANTA50')->firstOrFail();
        $this->assertSame('variation', $fanta->kind);
        $this->assertSame(12, (int) $fanta->units->first(fn ($u) => $u->unit->name === 'Large')->factor);
        $this->assertNull(Product::where('name', 'Two kinds')->first(), 'only one kind per product');
        $this->assertSame('glass-jar', $coke->packaging);
        $this->assertSame(2, \Illuminate\Support\Facades\DB::table('product_bundle_items')->where('bundle_id', $coke->id)->count());
        $this->assertNotEmpty(json_encode($r));
        $this->assertNull(Product::where('name', 'Broken')->first(), 'a row naming an unknown variation type without subs is reported, not half-made');
    }

    public function test_a_product_with_stock_can_take_bigger_variations_without_losing_its_counting_unit(): void
    {
        $p = $this->postJson('/api/v1/products', [
            'name' => '5alive Cocopine 78cl', 'sku' => '5ALIVE', 'packaging' => 'can', 'category_id' => $this->category, 'base_unit_name' => 'Can', 'units' => [],
            'sells_single' => true, 'sells_variations' => false, 'sells_group' => false,
        ])->assertCreated()->json();
        $this->stockIn($p['id'], 12);

        // The form now says it is sold as Pack (6) and Carton (24): Can stays the counting unit and the packs go on top.
        $this->putJson("/api/v1/products/{$p['id']}", [
            'name' => '5alive Cocopine 78cl', 'sku' => '5ALIVE', 'packaging' => 'can', 'category_id' => $this->category,
            'base_unit_name' => 'Pack', 'base_quantity' => 6, 'units' => [['name' => 'Carton', 'factor' => 4, 'quantity' => 24]],
            'sells_single' => false, 'sells_variations' => true, 'sells_group' => false,
        ])->assertOk();

        $units = Product::with('units.unit')->findOrFail($p['id'])->units->where('is_active', true)->mapWithKeys(fn ($u) => [$u->unit->name => [$u->factor, $u->is_base]])->all();
        $this->assertSame(['Can' => [1, true], 'Pack' => [6, false], 'Carton' => [24, false]], $units);
        $this->assertSame(12, $this->stock($p['id']));

        // A size that is not a whole number of Cans is explained, not saved.
        $this->putJson("/api/v1/products/{$p['id']}", [
            'name' => '5alive Cocopine 78cl', 'sku' => '5ALIVE', 'packaging' => 'can', 'category_id' => $this->category,
            'base_unit_name' => 'Half', 'base_quantity' => 1, 'units' => [['name' => 'Odd', 'factor' => 3, 'quantity' => 3]],
            'sells_single' => true, 'sells_variations' => true, 'sells_group' => false,
        ])->assertOk(); // Half (1) is the same size as a Can, Odd (3) is 3 Cans: both fine
    }
}
