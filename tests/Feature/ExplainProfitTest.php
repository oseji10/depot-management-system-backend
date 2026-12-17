<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The profit breakdown has to add up to the same gross profit the Analytics page shows, or it explains nothing. */
class ExplainProfitTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_breakdown_adds_up_to_the_analytics_figure(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        // Two sales: one costed, one with no cost recorded at all.
        $sale = fn (int $total, int $cogs) => DB::table('sales')->insertGetId([
            'store_id' => $store->id, 'branch_id' => DB::table('branches')->where('store_id', $store->id)->value('id'),
            'warehouse_id' => DB::table('warehouses')->where('store_id', $store->id)->value('id'),
            'number' => 'SAL-'.DB::table('sales')->count().'-'.uniqid(), 'status' => 'completed', 'payment_status' => 'paid', 'channel' => 'counter',
            'sold_at' => now()->subDay(), 'subtotal' => $total, 'discount_total' => 0, 'total' => $total, 'deposit_total' => 0,
            'amount_paid' => $total, 'balance_due' => 0, 'cogs_total' => $cogs, 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $a = $sale(600_000, 600_000);   // bought at 6,000, sold at 6,000: no profit
        $b = $sale(620_000, 0);         // nothing recorded as cost: the whole price looks like profit

        $product = DB::table('products')->where('store_id', $store->id)->value('id') ?: DB::table('products')->insertGetId([
            'store_id' => $store->id, 'sku' => 'X', 'name' => 'RGB Coke 50cl', 'created_at' => now(), 'updated_at' => now(),
            'category_id' => DB::table('product_categories')->where('store_id', $store->id)->value('id'),
            'base_unit_id' => DB::table('units')->where('store_id', $store->id)->value('id'),
        ]);
        foreach ([[$a, 600_000, 600_000], [$b, 620_000, 0]] as [$id, $total, $cost]) {
            DB::table('sale_lines')->insert(['store_id' => $store->id, 'sale_id' => $id, 'product_id' => $product,
                'unit_id' => DB::table('units')->where('store_id', $store->id)->value('id'), 'factor' => 12, 'quantity' => 1,
                'list_price' => $total, 'unit_price' => $total, 'line_total' => $total, 'cost_total' => $cost,
                'created_at' => now(), 'updated_at' => now()]);
        }

        $card = $this->getJson('/api/v1/analytics?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())->assertOk()->json('totals.gross_profit');
        $this->assertSame(620_000, $card, 'the sale with no cost recorded is what shows as profit');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('profit:explain', ['--days' => 30, '--store' => $store->id]));
        $out = \Illuminate\Support\Facades\Artisan::output();

        $this->assertStringContainsString('GROSS PROFIT', $out);
        $this->assertStringContainsString('N6,200.00', $out, 'the breakdown must show the same gross profit as the page');
        $this->assertStringContainsString('No cost recorded: N6,200.00', $out, 'and say that it is all from sales with no cost');
        $this->assertStringContainsString('RGB Coke 50cl', $out);
    }
}
