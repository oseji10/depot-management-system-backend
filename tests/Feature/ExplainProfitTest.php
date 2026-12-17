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
        $crate = DB::table('units')->where('store_id', $store->id)->where('abbreviation', 'CRT')->value('id')
            ?: DB::table('units')->where('store_id', $store->id)->value('id');
        foreach ([[$a, 600_000, 600_000], [$b, 620_000, 0]] as [$id, $total, $cost]) {
            DB::table('sale_lines')->insert(['store_id' => $store->id, 'sale_id' => $id, 'product_id' => $product,
                'unit_id' => $crate, 'factor' => 12, 'quantity' => 1,
                'list_price' => $total, 'unit_price' => $total, 'line_total' => $total, 'cost_total' => $cost,
                'created_at' => now(), 'updated_at' => now()]);
        }

        // A second product bought and sold at the same price: the row that should read zero profit.
        $fanta = DB::table('products')->insertGetId([
            'store_id' => $store->id, 'sku' => 'FANTA', 'name' => 'RGB Fanta 50cl', 'created_at' => now(), 'updated_at' => now(),
            'category_id' => DB::table('product_categories')->where('store_id', $store->id)->value('id'),
            'base_unit_id' => DB::table('units')->where('store_id', $store->id)->value('id'),
        ]);
        $c = $sale(600_000, 600_000);
        DB::table('sale_lines')->insert(['store_id' => $store->id, 'sale_id' => $c, 'product_id' => $fanta,
            'unit_id' => $crate, 'factor' => 12, 'quantity' => 1,
            'list_price' => 600_000, 'unit_price' => 600_000, 'line_total' => 600_000, 'cost_total' => 600_000,
            'created_at' => now(), 'updated_at' => now()]);

        $page = $this->getJson('/api/v1/analytics?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())->assertOk()->json();
        $this->assertSame(620_000, $page['totals']['gross_profit'], 'the sale with no cost recorded is what shows as profit');

        // The breakdown on the page has to multiply out and add up to that same figure.
        $rows = $page['profit_lines'];
        $this->assertSame(620_000, array_sum(array_column($rows, 'profit')), 'the rows must add up to the gross profit');
        foreach ($rows as $r) {
            $this->assertSame($r['revenue'] - $r['cost'], $r['profit'], $r['name'].': profit must be sales less cost');
            $this->assertSame($r['cost_price'] * $r['quantity'], $r['cost'], $r['name'].': cost price times quantity must be the cost of goods');
            $this->assertSame($r['sell_price'] * $r['quantity'], $r['revenue'], $r['name'].': selling price times quantity must be the sales');
        }
        $fantaRow = collect($rows)->firstWhere('name', 'RGB Fanta 50cl');
        $this->assertSame([600_000, 600_000, 0], [$fantaRow['cost_price'], $fantaRow['sell_price'], $fantaRow['profit']],
            'bought at 6,000 and sold at 6,000 is no profit');
        $this->assertSame('Crate', $fantaRow['unit']);

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('profit:explain', ['--days' => 30, '--store' => $store->id]));
        $out = \Illuminate\Support\Facades\Artisan::output();

        $this->assertStringContainsString('GROSS PROFIT', $out);
        $this->assertStringContainsString('N6,200.00', $out, 'the breakdown must show the same gross profit as the page');
        $this->assertStringContainsString('No cost recorded: N6,200.00', $out, 'and say that it is all from sales with no cost');
        $this->assertStringContainsString('RGB Coke 50cl', $out);
        // Cost price and selling price, per the variation the line was sold in.
        $this->assertStringContainsString('Cost price', $out);
        $this->assertStringContainsString('Selling price', $out);
        $this->assertMatchesRegularExpression('/Crate/i', $out, 'the variation sold should be named');
        // Bought at 6,000 and sold at 6,000: both prices the same, and no profit on that row.
        $this->assertMatchesRegularExpression('/RGB Fanta 50cl\s*\|\s*Crate\s*\|\s*1\s*\|\s*N6,000\.00\s*\|\s*N6,000\.00\s*\|[^|]*\|[^|]*\|\s*N0\.00/', $out,
            'a crate bought and sold at 6,000 should show 6,000 in both price columns and no profit');
    }
}
