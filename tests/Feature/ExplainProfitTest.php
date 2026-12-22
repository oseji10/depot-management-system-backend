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

        // Every row multiplies out: quantity x cost price is the cost of goods, quantity x selling price the sales.
        $rows = $page['profit_lines'];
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

    /**
     * Carolken's case: a juice pack bought and sold at 6,150, where the stock had been costed at a fraction of that.
     * The table is priced at what the depot buys for, so it reads 6,150 against 6,150 and no profit, and it says
     * plainly what the books make of the same sales.
     */
    public function test_the_breakdown_is_priced_at_what_the_depot_buys_for(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $unit = DB::table('units')->where('store_id', $store->id)->value('id');
        $product = DB::table('products')->insertGetId(['store_id' => $store->id, 'sku' => 'COCO', 'name' => '5alive Cocopine 78cl X6',
            'category_id' => DB::table('product_categories')->where('store_id', $store->id)->value('id'),
            'base_unit_id' => $unit, 'created_at' => now(), 'updated_at' => now()]);
        // 6,150 naira is what the products page shows as the cost of one.
        $pu = DB::table('product_units')->insertGetId(['store_id' => $store->id, 'product_id' => $product, 'unit_id' => $unit,
            'factor' => 1, 'is_base' => true, 'is_active' => true, 'cost_price' => 6150, 'created_at' => now(), 'updated_at' => now()]);
        // And 6,150 is what the standard price list asks for one, so the products page prints 6,150 against 6,150.
        DB::table('product_prices')->insert(['store_id' => $store->id, 'product_unit_id' => $pu, 'price' => 6150,
            'price_list_id' => DB::table('price_lists')->where('store_id', $store->id)->where('is_default', true)->value('id'),
            'created_at' => now(), 'updated_at' => now()]);

        $sale = DB::table('sales')->insertGetId([
            'store_id' => $store->id, 'branch_id' => DB::table('branches')->where('store_id', $store->id)->value('id'),
            'warehouse_id' => DB::table('warehouses')->where('store_id', $store->id)->value('id'),
            'number' => 'SAL-COCO', 'status' => 'completed', 'payment_status' => 'paid', 'channel' => 'counter',
            'sold_at' => now()->subDay(), 'subtotal' => 58_425_000, 'discount_total' => 0, 'total' => 58_425_000, 'deposit_total' => 0,
            'amount_paid' => 58_425_000, 'balance_due' => 0, 'cogs_total' => 4_243_840, 'created_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // 95 sold at 6,150 each; the books costed the lot at 446.72 each.
        DB::table('sale_lines')->insert(['store_id' => $store->id, 'sale_id' => $sale, 'product_id' => $product, 'unit_id' => $unit,
            'factor' => 1, 'quantity' => 95, 'list_price' => 615_000, 'unit_price' => 615_000,
            'line_total' => 58_425_000, 'cost_total' => 4_243_840, 'created_at' => now(), 'updated_at' => now()]);

        $row = collect($this->getJson('/api/v1/analytics?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())
            ->assertOk()->json('profit_lines'))->firstWhere('id', $product);

        $this->assertSame(95, $row['quantity']);
        $this->assertSame(615_000, $row['cost_price'], 'the cost price must be what the products page shows');
        $this->assertSame(615_000, $row['sell_price']);
        $this->assertSame(0, $row['profit'], 'bought at 6,150 and sold at 6,150 is no profit');
        $this->assertTrue($row['priced']);
        // The figure the books used is still reported, so the gap is not hidden.
        $this->assertSame(44_672, $row['costed_at']);
        $this->assertSame(4_243_840, $row['costed_total']);
    }

    /**
     * Pet Coke 50cl: 2,262 sold off a 4,950 price list, with 322,500 given away in counter discounts.
     *
     * The selling price column must read 4,950 — the price list, the same figure as on the products page — and not
     * 4,807.43, which is what is left once the discounts are spread back over every bottle. The money given away is
     * its own column, so it is visible rather than disguised as a lower price.
     */
    public function test_a_discount_shows_as_a_discount_and_not_as_a_lower_selling_price(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $unit = DB::table('units')->where('store_id', $store->id)->value('id');
        $product = DB::table('products')->insertGetId(['store_id' => $store->id, 'sku' => 'PETCOKE50', 'name' => 'Pet Coke 50cl',
            'category_id' => DB::table('product_categories')->where('store_id', $store->id)->value('id'),
            'base_unit_id' => $unit, 'created_at' => now(), 'updated_at' => now()]);
        $pu = DB::table('product_units')->insertGetId(['store_id' => $store->id, 'product_id' => $product, 'unit_id' => $unit,
            'factor' => 1, 'is_base' => true, 'is_active' => true, 'cost_price' => 4950, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_prices')->insert(['store_id' => $store->id, 'product_unit_id' => $pu, 'price' => 4950,
            'price_list_id' => DB::table('price_lists')->where('store_id', $store->id)->where('is_default', true)->value('id'),
            'created_at' => now(), 'updated_at' => now()]);

        $sale = DB::table('sales')->insertGetId([
            'store_id' => $store->id, 'branch_id' => DB::table('branches')->where('store_id', $store->id)->value('id'),
            'warehouse_id' => DB::table('warehouses')->where('store_id', $store->id)->value('id'),
            'number' => 'SAL-PC50', 'status' => 'completed', 'payment_status' => 'paid', 'channel' => 'counter',
            'sold_at' => now()->subDay(), 'subtotal' => 1_087_440_000, 'discount_total' => 0, 'total' => 1_087_440_000,
            'deposit_total' => 0, 'amount_paid' => 1_087_440_000, 'balance_due' => 0, 'cogs_total' => 0,
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // 2,004 at the full 4,950, then 258 at 1,250 off: 322,500 given away over 2,262 bottles.
        DB::table('sale_lines')->insert([
            ['store_id' => $store->id, 'sale_id' => $sale, 'product_id' => $product, 'unit_id' => $unit, 'factor' => 1,
                'quantity' => 2004, 'list_price' => 495_000, 'unit_price' => 495_000, 'line_total' => 991_980_000,
                'cost_total' => 991_980_000, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => $store->id, 'sale_id' => $sale, 'product_id' => $product, 'unit_id' => $unit, 'factor' => 1,
                'quantity' => 258, 'list_price' => 495_000, 'unit_price' => 370_000, 'line_total' => 95_460_000,
                'cost_total' => 127_710_000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $row = collect($this->getJson('/api/v1/analytics?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())
            ->assertOk()->json('profit_lines'))->firstWhere('id', $product);

        $this->assertSame(2262, $row['quantity']);
        $this->assertSame(495_000, $row['cost_price'], 'the products page says 4,950 is what one costs');
        $this->assertSame(495_000, $row['sell_price'], 'the products page says 4,950 is what one sells for');
        $this->assertSame(0, $row['sell_price'] - $row['cost_price'], 'bought and sold at the same price is no margin');
        $this->assertSame(32_250_000, $row['discount'], 'the 322,500 given away is shown on its own');
        // Spreading that back over every bottle is what used to read as the selling price: 4,807.43, not 4,950.
        $this->assertSame(480_743, (int) round($row['revenue'] / $row['quantity']), 'the old figure, now shown as a discount instead');
        // And the profit still reflects the money actually taken, so nothing is flattered.
        $this->assertSame($row['revenue'] - $row['cost'], $row['profit']);
        $this->assertTrue($row['profit'] < 0, 'giving a discount on a product sold at cost is a loss, and it shows');
    }

    /**
     * The two price columns must be the very same figures the products page prints, whatever else happened.
     *
     * This sells the product through a second price list at a different price, which is what pulled the selling
     * price away from the products page: the sale remembers what it charged, and that is not the standard list.
     * Rather than trusting either page's arithmetic, the test reads the products page itself and compares.
     */
    public function test_both_prices_are_the_same_figures_the_products_page_shows(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $unit = DB::table('units')->where('store_id', $store->id)->value('id');
        $product = DB::table('products')->insertGetId(['store_id' => $store->id, 'sku' => 'PETCOKE50', 'name' => 'Pet Coke 50cl',
            'category_id' => DB::table('product_categories')->where('store_id', $store->id)->value('id'),
            'base_unit_id' => $unit, 'created_at' => now(), 'updated_at' => now()]);
        $pu = DB::table('product_units')->insertGetId(['store_id' => $store->id, 'product_id' => $product, 'unit_id' => $unit,
            'factor' => 1, 'is_base' => true, 'is_active' => true, 'cost_price' => 4800, 'created_at' => now(), 'updated_at' => now()]);

        // 4,950 on the standard list — this is the figure the products page prints.
        $standard = DB::table('price_lists')->where('store_id', $store->id)->where('is_default', true)->value('id');
        DB::table('product_prices')->insert(['store_id' => $store->id, 'price_list_id' => $standard, 'product_unit_id' => $pu,
            'price' => 4950, 'created_at' => now(), 'updated_at' => now()]);

        // A wholesale list at 4,700, and the sale went out on that list.
        $wholesale = DB::table('price_lists')->insertGetId(['store_id' => $store->id, 'name' => 'Wholesale', 'is_default' => false,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_prices')->insert(['store_id' => $store->id, 'price_list_id' => $wholesale, 'product_unit_id' => $pu,
            'price' => 4700, 'created_at' => now(), 'updated_at' => now()]);

        $sale = DB::table('sales')->insertGetId([
            'store_id' => $store->id, 'branch_id' => DB::table('branches')->where('store_id', $store->id)->value('id'),
            'warehouse_id' => DB::table('warehouses')->where('store_id', $store->id)->value('id'),
            'number' => 'SAL-PC50B', 'status' => 'completed', 'payment_status' => 'paid', 'channel' => 'counter',
            'sold_at' => now()->subDay(), 'subtotal' => 47_000_000, 'discount_total' => 0, 'total' => 47_000_000,
            'deposit_total' => 0, 'amount_paid' => 47_000_000, 'balance_due' => 0, 'cogs_total' => 44_000_000,
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sale_lines')->insert(['store_id' => $store->id, 'sale_id' => $sale, 'product_id' => $product, 'unit_id' => $unit,
            'factor' => 1, 'quantity' => 100, 'list_price' => 470_000, 'unit_price' => 470_000,
            'line_total' => 47_000_000, 'cost_total' => 44_000_000, 'created_at' => now(), 'updated_at' => now()]);

        // What the products page itself prints for this product.
        $onProducts = collect($this->getJson('/api/v1/products?per_page=100')->assertOk()->json('data'))->firstWhere('id', $product);
        $pageUnit = collect($onProducts['units'])->firstWhere('id', $pu);
        $this->assertSame(4950.0, (float) $pageUnit['price'], 'the products page prints the standard list price');
        $this->assertSame(4800.0, (float) $pageUnit['cost_price'], 'and the cost price kept on the product');

        $row = collect($this->getJson('/api/v1/analytics?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())
            ->assertOk()->json('profit_lines'))->firstWhere('id', $product);

        // The analytics page must print those same two figures, in kobo.
        $this->assertSame((int) round((float) $pageUnit['cost_price'] * 100), $row['cost_price'], 'cost price must match the products page');
        $this->assertSame((int) round((float) $pageUnit['price'] * 100), $row['sell_price'], 'selling price must match the products page');
        // Selling 100 at 4,700 off a 4,950 list is 25,000 given away, and it shows as that.
        $this->assertSame(2_500_000, $row['discount']);
        $this->assertSame($row['revenue'] - $row['cost'], $row['profit']);
        $this->assertSame(($row['sell_price'] - $row['cost_price']) * $row['quantity'] - $row['discount'], $row['profit'],
            'the row reads across: difference times quantity, less what was given away');
    }

    /**
     * The two tables on the analytics page have to agree with each other and with the products page.
     *
     * Product performance used to fetch its own copy of the lines and cost them at the running average, so it could
     * report a different quantity from the profit table right below it, and show a profit on a product bought and
     * sold at the same price.
     */
    public function test_product_performance_agrees_with_the_profit_table(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $unit = DB::table('units')->where('store_id', $store->id)->value('id');
        $product = DB::table('products')->insertGetId(['store_id' => $store->id, 'sku' => 'RGBFANTA', 'name' => 'RGB Fanta 50cl',
            'category_id' => DB::table('product_categories')->where('store_id', $store->id)->value('id'),
            'base_unit_id' => $unit, 'created_at' => now(), 'updated_at' => now()]);
        // Bought at 6,000 and sold at 6,000: the products page shows the same figure twice.
        $pu = DB::table('product_units')->insertGetId(['store_id' => $store->id, 'product_id' => $product, 'unit_id' => $unit,
            'factor' => 1, 'is_base' => true, 'is_active' => true, 'cost_price' => 6000, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_prices')->insert(['store_id' => $store->id, 'product_unit_id' => $pu, 'price' => 6000,
            'price_list_id' => DB::table('price_lists')->where('store_id', $store->id)->where('is_default', true)->value('id'),
            'created_at' => now(), 'updated_at' => now()]);

        $sale = DB::table('sales')->insertGetId([
            'store_id' => $store->id, 'branch_id' => DB::table('branches')->where('store_id', $store->id)->value('id'),
            'warehouse_id' => DB::table('warehouses')->where('store_id', $store->id)->value('id'),
            'number' => 'SAL-FANTA', 'status' => 'completed', 'payment_status' => 'paid', 'channel' => 'counter',
            'sold_at' => now()->subDay(), 'subtotal' => 27_750_000, 'discount_total' => 0, 'total' => 27_750_000,
            'deposit_total' => 0, 'amount_paid' => 27_750_000, 'balance_due' => 0, 'cogs_total' => 0,
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // 47 crates: 44 at the list 6,000 and 3 discounted by 1,500 each — 4,500 given away, as on Victor's screen.
        // The stock was costed low on the books, which is exactly what used to show up as profit.
        DB::table('sale_lines')->insert([
            ['store_id' => $store->id, 'sale_id' => $sale, 'product_id' => $product, 'unit_id' => $unit, 'factor' => 1,
                'quantity' => 44, 'list_price' => 600_000, 'unit_price' => 600_000, 'line_total' => 26_400_000,
                'cost_total' => 26_260_431, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => $store->id, 'sale_id' => $sale, 'product_id' => $product, 'unit_id' => $unit, 'factor' => 1,
                'quantity' => 3, 'list_price' => 600_000, 'unit_price' => 450_000, 'line_total' => 1_350_000,
                'cost_total' => 1_789_569, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $d = $this->getJson('/api/v1/analytics?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())->assertOk()->json();
        $perf = collect($d['products'])->firstWhere('id', $product);
        $profit = collect($d['profit_lines'])->firstWhere('id', $product);

        // Both tables count the same goods.
        $this->assertSame(47, $perf['units']);
        $this->assertSame($profit['quantity'], $perf['units'], 'the two tables must not disagree on how many were sold');

        // Bought and sold at 6,000, so 47 crates cost 282,000 whatever the books say the stock cost.
        $this->assertSame(28_200_000, $perf['cost']);
        $this->assertSame(27_750_000, $perf['revenue'], 'revenue is the money actually taken');
        $this->assertSame(-450_000, $perf['profit'], 'selling at cost and giving 4,500 away is a loss, not a profit');
        $this->assertSame($profit['profit'], $perf['profit'], 'and both tables must say the same thing');
    }

    /**
     * Victor's RGB Coke: 191 crates, a half crate and a six-pack, all of the same product.
     *
     * Product performance added those three quantities together and printed 193. Multiplied by the crate price that
     * matched nothing, and the depot lost confidence in every figure on the page. Counted in bottles and written
     * back out in whole variations, the quantity and the revenue agree exactly.
     */
    public function test_a_product_sold_in_several_variations_is_not_counted_as_one_pile(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $bottle = DB::table('units')->where('store_id', $store->id)->value('id');
        $mk = fn (string $name) => DB::table('units')->insertGetId(['store_id' => $store->id, 'name' => $name,
            'abbreviation' => strtolower(substr(str_replace(' ', '', $name), 0, 6)), 'created_at' => now(), 'updated_at' => now()]);
        $crate = $mk('FULL CRATE');
        $half = $mk('HALF CRATE');
        $six = $mk('SIXBOTTLES');

        $product = DB::table('products')->insertGetId(['store_id' => $store->id, 'sku' => 'RGBCOKE', 'name' => 'RGB Coke 50cl',
            'category_id' => DB::table('product_categories')->where('store_id', $store->id)->value('id'),
            'base_unit_id' => $bottle, 'kind' => 'regular', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$bottle, 1, true, 250], [$crate, 24, false, 6000], [$half, 12, false, 3000], [$six, 6, false, 1500]] as [$u, $f, $isBase, $price]) {
            $pu = DB::table('product_units')->insertGetId(['store_id' => $store->id, 'product_id' => $product, 'unit_id' => $u,
                'factor' => $f, 'is_base' => $isBase, 'is_active' => true, 'cost_price' => $price, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_prices')->insert(['store_id' => $store->id, 'product_unit_id' => $pu, 'price' => $price,
                'price_list_id' => DB::table('price_lists')->where('store_id', $store->id)->where('is_default', true)->value('id'),
                'created_at' => now(), 'updated_at' => now()]);
        }

        $sale = DB::table('sales')->insertGetId([
            'store_id' => $store->id, 'branch_id' => DB::table('branches')->where('store_id', $store->id)->value('id'),
            'warehouse_id' => DB::table('warehouses')->where('store_id', $store->id)->value('id'),
            'number' => 'SAL-RGB', 'status' => 'completed', 'payment_status' => 'paid', 'channel' => 'counter',
            'sold_at' => now()->subDay(), 'subtotal' => 115_050_000, 'discount_total' => 0, 'total' => 115_050_000,
            'deposit_total' => 0, 'amount_paid' => 115_050_000, 'balance_due' => 0, 'cogs_total' => 0,
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([[$crate, 24, 191, 600_000], [$half, 12, 1, 300_000], [$six, 6, 1, 150_000]] as [$u, $f, $qty, $price]) {
            DB::table('sale_lines')->insert(['store_id' => $store->id, 'sale_id' => $sale, 'product_id' => $product,
                'unit_id' => $u, 'factor' => $f, 'quantity' => $qty, 'list_price' => $price, 'unit_price' => $price,
                'line_total' => $qty * $price, 'cost_total' => $qty * $price, 'created_at' => now(), 'updated_at' => now()]);
        }

        $row = collect($this->getJson('/api/v1/analytics?from='.now()->subDays(30)->toDateString().'&to='.now()->toDateString())
            ->assertOk()->json('products'))->firstWhere('id', $product);

        $this->assertSame(115_050_000, $row['revenue'], 'the revenue was never the problem');
        $this->assertNotSame(193, $row['units'], 'crates, half crates and six-packs are not 193 of anything');
        $this->assertSame(191 * 24 + 12 + 6, $row['units'], 'counted in the bottles themselves');

        // Written back out the way the depot counts, every part of it multiplies out to the revenue.
        $this->assertStringContainsString('191', $row['units_text']);
        $this->assertStringContainsString('HALF CRATE', $row['units_text']);
        $this->assertStringContainsString('SIXBOTTLES', $row['units_text']);
        $this->assertSame(191 * 600_000 + 300_000 + 150_000, $row['revenue'], 'and it reconciles to the last naira');
    }
}
