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

/**
 * Sales emptied straight from the database (test data cleared) leave their lines, payments, stock movements and journals
 * behind, and the same sale ids are handed out again. A new sale must not pick any of that up.
 */
class ReusedSaleIdsTest extends TestCase
{
    use RefreshDatabase;

    private function setUpStore(): array
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);
        $cat = ProductCategory::withoutGlobalScopes()->where('store_id', $store->id)->value('id');
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();
        $mk = fn ($name, $sku, $price) => $this->postJson('/api/v1/products', ['name' => $name, 'sku' => $sku, 'packaging' => 'rgb', 'category_id' => $cat, 'kind' => 'regular',
            'base_unit_name' => 'Crate', 'prices' => [['name' => 'Crate', 'price' => $price]]])->assertCreated()->json();
        $fanta = $mk('RGB Fanta 50cl', 'F50', 6000);
        $berry = $mk('Berry Blast 78cl', 'BB78', 7150);
        app(StockService::class)->move($w, $fanta['id'], 'saleable', 2000, 'opening', ['note' => 't']);
        app(StockService::class)->move($w, $berry['id'], 'saleable', 10, 'opening', ['note' => 't']);

        return [$store, $w, $fanta, $berry];
    }

    private function sell(Warehouse $w, array $p, int $qty, int $naira): int
    {
        return $this->postJson('/api/v1/sales', ['customer_id' => $this->someCustomer(), 'warehouse_id' => $w->id, 'lines' => [['product_id' => $p['id'], 'unit_id' => $p['units'][0]['unit_id'], 'quantity' => $qty]],
            'payments' => [['method' => 'cash', 'amount' => $naira * 100 * $qty]]])->assertCreated()->json('id');
    }

    private function wipeSalesTable(): void
    {
        // What clearing test sales in the database does: the sales go, everything that pointed at them stays, ids restart.
        DB::statement('PRAGMA foreign_keys = OFF');
        DB::table('sales')->delete();
        DB::table('sqlite_sequence')->where('name', 'sales')->delete();
        DB::statement('PRAGMA foreign_keys = ON');
    }

    private function stockOf(Warehouse $w, array $p): int
    {
        return (int) DB::table('stock_balances')->where(['warehouse_id' => $w->id, 'product_id' => $p['id'], 'status' => 'saleable'])->value('quantity');
    }

    public function test_a_new_sale_with_a_reused_id_is_clean(): void
    {
        [, $w, $fanta, $berry] = $this->setUpStore();
        $old = $this->sell($w, $fanta, 1232, 6000);
        $this->wipeSalesTable();
        $this->travel(2)->hours();

        $new = $this->sell($w, $berry, 1, 7150);
        $this->assertSame($old, $new); // the database gave the same id out again

        $sale = $this->getJson("/api/v1/sales/{$new}")->assertOk()->json();
        $this->assertCount(1, $sale['lines']);
        $this->assertSame('Berry Blast 78cl', $sale['lines'][0]['product']['name']);
        $this->assertCount(1, $sale['payments']);
        $this->assertSame(9, $this->stockOf($w, $berry)); // stock really came off
        $this->assertTrue(DB::table('journal_entries')->where('posting_key', "sale:{$new}:{$sale['number']}")->exists());

        // Voiding it puts back only the Berry Blast.
        $before = $this->stockOf($w, $fanta);
        $this->postJson("/api/v1/sales/{$new}/void", ['reason' => 'test'])->assertOk();
        $this->assertSame(10, $this->stockOf($w, $berry));
        $this->assertSame($before, $this->stockOf($w, $fanta));
    }

    public function test_the_repair_command_cleans_sales_made_before_the_fix(): void
    {
        [$store, $w, $fanta, $berry] = $this->setUpStore();
        $old = $this->sell($w, $fanta, 1232, 6000);
        $oldLine = DB::table('sale_lines')->where('sale_id', $old)->first();
        $this->wipeSalesTable();
        $this->travel(2)->hours();

        $new = $this->sell($w, $berry, 1, 7150);
        // Recreate what the old code left: the old line and payment back under the new sale, and the void of the new sale
        // that put the old line's 1,232 Fanta back on the shelf.
        DB::table('sale_lines')->insert((array) $oldLine);
        DB::table('sale_payments')->insert(['store_id' => $store->id, 'branch_id' => $w->branch_id, 'sale_id' => $new, 'method' => 'cash', 'amount' => 739_200_000,
            'paid_at' => now()->subHours(2), 'received_by' => 1, 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        app(StockService::class)->move($w, $fanta['id'], 'saleable', 1232, 'sale_void', ['idempotency_key' => "sale:{$new}:line:{$oldLine->id}:void", 'note' => 'old code']);
        $this->assertSame(2000, $this->stockOf($w, $fanta));

        $this->artisan('sales:repair-reused-ids')->assertSuccessful();
        $this->assertSame(2000, $this->stockOf($w, $fanta)); // a dry run changes nothing

        $this->artisan('sales:repair-reused-ids', ['--fix' => true])->assertSuccessful();
        $this->assertSame(768, $this->stockOf($w, $fanta)); // the wrongly returned 1,232 are taken back
        $this->assertSame(1, DB::table('sale_lines')->where('sale_id', $new)->count());
        $this->assertSame(1, DB::table('sale_payments')->where('sale_id', $new)->count());

        // Running it again finds nothing more to do.
        $this->artisan('sales:repair-reused-ids', ['--fix' => true])->assertSuccessful();
        $this->assertSame(768, $this->stockOf($w, $fanta));
    }
}
