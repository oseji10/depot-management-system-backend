<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Rebates\Models\RebateCalculation;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Models\Customer;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SaleLine;
use App\Modules\Sales\Models\SalePayment;
use App\Modules\Sales\Models\SaleReturn;
use App\Support\Qty;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One call that feeds the whole Analytics page: totals, a time series, and breakdowns by channel, payment method, product,
 * customer, branch, weekday and hour, for a date range and the equal-length period before it. Money is in kobo.
 * Branch users see their own branch only, through the usual scopes.
 */
class AnalyticsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();
        abort_if($from->diffInDays($to) > 800, 422, 'Pick a range of at most about two years.');

        // Whole calendar days (Carbon 3 counts 00:00 to 23:59:59 as 0.99999 of a day).
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();
        $branch = $data['branch_id'] ?? null;

        $cur = $this->period($from, $to, $branch);
        $prev = $this->period($prevFrom, $prevTo, $branch);
        $granularity = $days <= 62 ? 'day' : 'month';

        return response()->json([
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days, 'granularity' => $granularity],
            'previous' => ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString(), 'totals' => $prev['totals'], 'series' => $this->series($prev, $prevFrom, $prevTo, $granularity)],
            'totals' => $cur['totals'],
            'series' => $this->series($cur, $from, $to, $granularity),
            'by_channel' => $this->group($cur['sales'], 'channel'),
            'by_payment_status' => $this->group($cur['sales'], 'payment_status'),
            'by_method' => $cur['payments']->groupBy('method')->map(fn ($g, $k) => ['key' => $k, 'amount' => (int) $g->sum('amount'), 'count' => $g->count()])->sortByDesc('amount')->values(),
            'by_weekday' => $this->weekdays($cur['sales']),
            'by_hour' => $this->hours($cur['sales']),
            'by_branch' => $this->branches($cur['sales'], $cur['expenses']),
            'products' => $this->products($cur['lines']),
            'profit_lines' => $this->profitLines($cur['lines']),
            'customers' => $this->customers($cur['sales'], $from, $to),
            'expenses_by_category' => $this->expenseCategories($cur['expenses']),
            'basket' => $this->basket($cur['sales']),
            'receivables' => $this->receivables($branch),
            'missing_cost' => $this->missingCost($cur['sales']),
            // Items sold with no cost recorded: their whole price counts as profit, so profit is overstated by that much.
            'cost_gaps' => ['lines' => $cur['lines']->filter(fn ($l) => (int) $l->cost_total <= 0)->count(),
                'sales_value' => (int) $cur['lines']->filter(fn ($l) => (int) $l->cost_total <= 0)->sum('line_total')],
            'transactions' => $this->transactions($from, $to, $branch),
            'catalogue' => $this->catalogue($cur, $branch),
            'discounts' => $this->discounts($cur, $from, $to),
        ]);
    }

    private function period(Carbon $from, Carbon $to, ?int $branch): array
    {
        $sales = Sale::query()
            ->where('status', 'completed')->whereBetween('sold_at', [$from, $to])
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->get(['id', 'branch_id', 'customer_id', 'channel', 'payment_status', 'sold_at', 'subtotal', 'discount_total', 'total', 'amount_paid', 'balance_due', 'cogs_total']);

        $payments = SalePayment::query()->whereNull('voided_at')->whereBetween('paid_at', [$from, $to])
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))->get(['method', 'amount', 'paid_at']);

        $expenses = Expense::query()->where('status', 'posted')->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))->get(['branch_id', 'category_id', 'expense_date', 'amount']);

        $returns = SaleReturn::query()->whereBetween('returned_at', [$from, $to])
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))->get(['id', 'total', 'cogs_back', 'returned_at']);

        $lines = $sales->isEmpty() ? collect() : SaleLine::query()->whereIn('sale_id', $sales->pluck('id'))->get(['sale_id', 'product_id', 'unit_id', 'quantity', 'factor', 'list_price', 'unit_price', 'line_total', 'cost_total']);
        $newCustomers = Customer::whereBetween('created_at', [$from, $to])->get(['created_at']);
        $named = $sales->whereNotNull('customer_id');
        $buyerCount = $named->pluck('customer_id')->unique()->count();

        $revenue = (int) $sales->sum('total');
        $count = $sales->count();

        // Goods are priced at what the depot buys them for, so every figure on this page agrees with the products
        // page and with the breakdown lower down.
        $buy = $this->buyPrices($lines);
        $costBySale = $lines->groupBy('sale_id')->map(fn ($g) => (int) $g->sum(fn ($l) => $this->atBuyPrice($l, $buy)));
        $cogs = (int) $costBySale->sum();

        // Goods brought back in the period take their price off sales and their cost off cost of goods.
        $returned = (int) $returns->sum('total');
        $returnLines = $returns->isEmpty() ? collect()
            : DB::table('sale_return_lines')->whereIn('sale_return_id', $returns->pluck('id'))
                ->get(['sale_return_id', 'product_id', 'unit_id', 'quantity', 'cost_total']);
        $backBuy = $this->buyPrices($returnLines);
        $backBySale = $returnLines->groupBy('sale_return_id')->map(fn ($g) => (int) $g->sum(fn ($l) => $this->atBuyPrice($l, $backBuy)));
        $costBack = $returnLines->isEmpty() ? (int) $returns->sum('cogs_back') : (int) $backBySale->sum();
        $gross = ($revenue - $returned) - ($cogs - $costBack);

        return [
            'sales' => $sales, 'payments' => $payments, 'expenses' => $expenses, 'returns' => $returns, 'lines' => $lines, 'new_customers' => $newCustomers,
            'cost_by_sale' => $costBySale, 'cost_back_by_return' => $backBySale,
            'totals' => [
                'sales' => $revenue,
                'orders' => $count,
                'average_order' => $count ? intdiv($revenue, $count) : 0,
                'discount' => (int) $sales->sum('discount_total'),
                'collected' => (int) $payments->sum('amount'),
                'owed' => (int) $sales->sum('balance_due'),
                'cogs' => $cogs - $costBack,
                'net_sales' => $revenue - $returned,
                'gross_profit' => $gross,
                'expenses' => (int) $expenses->sum('amount'),
                'net_profit' => $gross - (int) $expenses->sum('amount'),
                'returns' => $returned,
                'return_count' => $returns->count(),
                'customers' => $buyerCount,
                // Counted in base units across every product, so a crate and a bottle are not treated as one
                // thing apiece. It is a volume figure for comparing one period with another, not a stock count.
                'units' => (int) $lines->sum(fn ($l) => (int) $l->quantity * max(1, (int) $l->factor)),
                'avg_spend' => $buyerCount ? intdiv((int) $named->sum('total'), $buyerCount) : 0,
                'new_customers' => $newCustomers->count(),
            ],
        ];
    }

    private function bucket($date, string $granularity): string
    {
        return $granularity === 'day' ? Carbon::parse($date)->format('Y-m-d') : Carbon::parse($date)->format('Y-m');
    }

    private function series(array $p, Carbon $from, Carbon $to, string $granularity): array
    {
        $keys = [];
        for ($d = $from->copy(); $d <= $to; $granularity === 'day' ? $d->addDay() : $d->addMonthNoOverflow()) {
            $keys[$this->bucket($d, $granularity)] = ['date' => $this->bucket($d, $granularity), 'sales' => 0, 'orders' => 0, 'discount' => 0, 'expenses' => 0, 'collected' => 0, 'gross_profit' => 0, 'returns' => 0, 'units' => 0, 'buyers' => 0, 'new_customers' => 0, 'avg_spend' => 0, '_b' => [], '_named' => 0];
        }

        foreach ($p['sales'] as $s) {
            $k = $this->bucket($s->sold_at, $granularity);
            if (isset($keys[$k])) {
                $keys[$k]['sales'] += $s->total; $keys[$k]['orders']++; $keys[$k]['discount'] += $s->discount_total;
                $keys[$k]['gross_profit'] += $s->total - ($p['cost_by_sale'][$s->id] ?? $s->cogs_total);
            }
        }
        $saleBucket = [];
        foreach ($p['sales'] as $s) {
            $k = $this->bucket($s->sold_at, $granularity);
            $saleBucket[$s->id] = $k;
            if (isset($keys[$k]) && $s->customer_id) { $keys[$k]['_b'][$s->customer_id] = true; $keys[$k]['_named'] += $s->total; }
        }
        foreach ($p['lines'] as $l) {
            $k = $saleBucket[$l->sale_id] ?? null;
            if ($k !== null && isset($keys[$k])) { $keys[$k]['units'] += $l->quantity; }
        }
        foreach ($p['new_customers'] as $c) {
            $k = $this->bucket($c->created_at, $granularity);
            if (isset($keys[$k])) { $keys[$k]['new_customers']++; }
        }
        foreach ($p['expenses'] as $e) {
            $k = $this->bucket($e->expense_date, $granularity);
            if (isset($keys[$k])) { $keys[$k]['expenses'] += $e->amount; }
        }
        foreach ($p['payments'] as $x) {
            $k = $this->bucket($x->paid_at, $granularity);
            if (isset($keys[$k])) { $keys[$k]['collected'] += $x->amount; }
        }
        foreach ($p['returns'] as $r) {
            $k = $this->bucket($r->returned_at, $granularity);
            if (isset($keys[$k])) { $keys[$k]['returns'] += $r->total; $keys[$k]['gross_profit'] -= $r->total - (int) ($p['cost_back_by_return'][$r->id] ?? $r->cogs_back); }
        }

        foreach ($keys as &$row) {
            $row['buyers'] = count($row['_b']);
            $row['avg_spend'] = $row['buyers'] ? intdiv($row['_named'], $row['buyers']) : 0;
            unset($row['_b'], $row['_named']);
        }
        unset($row);

        return array_values($keys);
    }

    private function group($sales, string $field): array
    {
        return $sales->groupBy($field)->map(fn ($g, $k) => ['key' => (string) $k, 'amount' => (int) $g->sum('total'), 'count' => $g->count()])->sortByDesc('amount')->values()->all();
    }

    private function weekdays($sales): array
    {
        $out = collect(range(0, 6))->mapWithKeys(fn ($i) => [$i => ['day' => $i, 'amount' => 0, 'count' => 0]])->all();
        foreach ($sales as $s) { $d = (int) $s->sold_at->dayOfWeek; $out[$d]['amount'] += $s->total; $out[$d]['count']++; }

        return array_values($out);
    }

    private function hours($sales): array
    {
        $out = array_fill(0, 24, ['amount' => 0, 'count' => 0]);
        foreach ($sales as $s) { $h = (int) $s->sold_at->format('G'); $out[$h]['amount'] += $s->total; $out[$h]['count']++; }

        return collect($out)->map(fn ($v, $h) => ['hour' => $h, ...$v])->values()->all();
    }

    private function branches($sales, $expenses): array
    {
        $names = Branch::pluck('name', 'id');

        return $sales->groupBy('branch_id')->map(fn ($g, $id) => [
            'id' => (int) $id, 'name' => $names[$id] ?? 'Branch', 'amount' => (int) $g->sum('total'), 'count' => $g->count(),
            'expenses' => (int) $expenses->where('branch_id', $id)->sum('amount'),
        ])->sortByDesc('amount')->values()->all();
    }

    /**
     * How the gross profit was made, a line at a time: a row for each product in the variation it was sold in, with
     * what one of them cost, what one of them sold for, and the two multiplied out. The figures are meant to be
     * checked by eye: quantity x cost price = cost of goods, quantity x selling price = sales, and the difference
     * is the profit.
     *
     * `carried_at` is what one of the same variation is worth in stock right now. When it is far above the cost
     * price the sale was charged, the profit on that row is not real: the stock was costed too low when it was sold
     * (goods received without their cost price, or a receipt corrected after the sale).
     */
    /**
     * What the depot pays for one of each product, by variation, in kobo. This is the figure the products page
     * shows, and what every profit figure here is worked out from.
     *
     * Goods are costed in the books at a running average of what the stock actually cost, which is only as good as
     * the deliveries behind it. Pricing the goods at what they are bought for gives the trading margin the depot
     * can check against its own price list. The books are unchanged: the accounting profit and loss is in Reports.
     *
     * @param  \Illuminate\Support\Collection<int, mixed>  $rows  anything with product_id and unit_id
     * @return \Illuminate\Support\Collection<string, int>
     */
    private function buyPrices($rows)
    {
        if ($rows->isEmpty() || ! \Illuminate\Support\Facades\Schema::hasColumn('product_units', 'cost_price')) {
            return collect();
        }

        return DB::table('product_units')->whereIn('product_id', $rows->pluck('product_id')->unique())
            ->whereNotNull('cost_price')->get(['product_id', 'unit_id', 'cost_price'])
            ->mapWithKeys(fn ($u) => [$u->product_id.'|'.$u->unit_id => (int) round(((float) $u->cost_price) * 100)]);
    }

    /** What a line's goods cost at the buying price, falling back to what the sale was costed at. */
    private function atBuyPrice($line, $buy): int
    {
        $key = $line->product_id.'|'.$line->unit_id;

        return isset($buy[$key]) ? $buy[$key] * (int) $line->quantity : (int) $line->cost_total;
    }

    private function profitLines($lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        $names = Product::whereIn('id', $lines->pluck('product_id')->unique())->pluck('name', 'id');
        $units = DB::table('units')->whereIn('id', $lines->pluck('unit_id')->filter()->unique())->pluck('name', 'id');
        $costs = DB::table('product_costs')->where('store_id', app(\App\Support\Tenancy\AccessScope::class)->requireStoreId())
            ->whereIn('product_id', $lines->pluck('product_id')->unique())->get()->keyBy('product_id');

        // Both prices come from where the products page gets them, so the two pages can never disagree: the cost of
        // one is product_units.cost_price, and what one sells for is its price in the standard price list. Neither
        // is what a sale was costed or charged at — those are shown separately when they differ.
        $hasCost = \Illuminate\Support\Facades\Schema::hasColumn('product_units', 'cost_price');
        $productIds = $lines->pluck('product_id')->unique();
        $pu = DB::table('product_units')->whereIn('product_id', $productIds)
            ->get(array_merge(['id', 'product_id', 'unit_id'], $hasCost ? ['cost_price'] : []));

        $default = DB::table('price_lists')->where('is_default', true)->value('id');
        $listed = $default
            ? DB::table('product_prices')->where('price_list_id', $default)
                ->whereIn('product_unit_id', $pu->pluck('id'))->pluck('price', 'product_unit_id')
            : collect();

        // Keyed the way the rows are grouped: one product sold one way.
        $buy = $pu->keyBy(fn ($u) => $u->product_id.'|'.$u->unit_id)
            ->map(fn ($u) => (object) [
                'cost_price' => $hasCost ? $u->cost_price : null,
                'price' => $listed[$u->id] ?? null,
            ]);

        return $lines->groupBy(fn ($l) => $l->product_id.'|'.$l->unit_id)->map(function ($g) use ($names, $units, $costs, $buy) {
            $first = $g->first();
            $qty = (int) $g->sum('quantity');
            $revenue = (int) $g->sum('line_total');
            $cost = (int) $g->sum('cost_total');
            $prices = $buy[$first->product_id.'|'.$first->unit_id] ?? null;
            $now = $costs[$first->product_id] ?? null;
            $perBase = $now && $now->quantity > 0 ? $now->value / $now->quantity : null;
            $unit = $units[$first->unit_id] ?? null;

            // What the depot pays for one, and what it asks for one: the two figures on the products page.
            $buyPrice = $prices && $prices->cost_price !== null ? (int) round(((float) $prices->cost_price) * 100) : null;
            $askPrice = $prices && $prices->price !== null ? (int) round(((float) $prices->price) * 100) : null;

            // Where the product carries no price of its own there is nothing better to go on, so what the sale was
            // costed and charged at stands in, and the row says so.
            $costPrice = $buyPrice ?? ($qty > 0 ? (int) round($cost / $qty) : 0);
            $sellPrice = $askPrice ?? ($qty > 0 ? (int) round($revenue / $qty) : 0);

            // Asking price times quantity is what the goods would have fetched; anything less was given away at
            // the counter. Shown on its own rather than folded into the price, which made a product sold at the
            // list price look as though it had been sold below it.
            $given = max(0, $sellPrice * $qty - $revenue);

            return [
                'id' => (int) $first->product_id,
                'name' => $names[$first->product_id] ?? 'Product',
                'unit' => Qty::isPiece($unit) ? null : $unit,
                'quantity' => $qty,
                'cost_price' => $costPrice,
                'sell_price' => $sellPrice,
                'cost' => $costPrice * $qty,
                'revenue' => $revenue,
                // Discounts given come off the profit, so the total still matches the money actually taken.
                'discount' => $given,
                'profit' => $revenue - $costPrice * $qty,
                'priced' => $buyPrice !== null && $askPrice !== null,
                // What the sale was actually costed at in the books, when that is not the buying price.
                'costed_at' => $qty > 0 ? (int) round($cost / $qty) : 0,
                'costed_total' => $cost,
                'carried_at' => $perBase === null ? null : (int) round($perBase * max(1, (int) $first->factor)),
                // How many were sold with no cost against them at all.
                'free_quantity' => (int) $g->filter(fn ($l) => (int) $l->cost_total <= 0)->sum('quantity'),
            ];
        })->sortByDesc('profit')->values()->take(50)->all();
    }

    /**
     * How each product moved in the period.
     *
     * It is given the very same lines the profit table is given, because the two sit on one page and used to be
     * counted separately: this one fetched its own copy, so the quantities could disagree with the table below it.
     *
     * Profit is worked out from what the depot pays for one, the figure on the products page — not from the running
     * average the stock happened to be costed at. A product bought and sold at the same price makes nothing, and
     * that is what it now says; where it was discounted at the counter it shows the loss rather than a profit.
     */
    private function products($lines): array
    {
        if ($lines->isEmpty()) { return []; }

        $products = Product::with('units.unit')->whereIn('id', $lines->pluck('product_id')->unique())->get()->keyBy('id');
        $names = $products->map(fn ($p) => $p->name);
        $buy = $this->buyPrices($lines);

        return $lines->groupBy('product_id')->map(function ($g, $id) use ($names, $products, $buy) {
            $revenue = (int) $g->sum('line_total');
            // Each way the product is sold is costed at its own buying price; where none is set, what the sale was
            // costed at stands in, so a product with no price on it is not reported as pure profit.
            $cost = (int) $g->sum(fn ($l) => $this->atBuyPrice($l, $buy));

            // Counted in the bottles themselves and then written back out in whole variations. Adding the
            // quantities as they were sold put 191 crates, a half crate and a six-pack together and called it 193,
            // which multiplied by the crate price matched nothing and made the whole table look wrong.
            $base = (int) $g->sum(fn ($l) => (int) $l->quantity * max(1, (int) $l->factor));

            return ['id' => (int) $id, 'name' => $names[$id] ?? 'Product',
                'units' => $base, 'units_text' => isset($products[$id]) ? Qty::variations($products[$id], $base) : (string) $base,
                'revenue' => $revenue, 'cost' => $cost, 'profit' => $revenue - $cost];
        })->sortByDesc('revenue')->values()->take(25)->all();
    }

    private function customers($sales, Carbon $from, Carbon $to): array
    {
        $names = Customer::whereIn('id', $sales->pluck('customer_id')->filter()->unique())->pluck('name', 'id');
        $with = $sales->whereNotNull('customer_id');
        $walkIn = $sales->whereNull('customer_id');

        $firstEver = Sale::query()->where('status', 'completed')->whereIn('customer_id', $with->pluck('customer_id')->unique())->where('sold_at', '<', $from)->distinct()->pluck('customer_id');
        $buyers = $with->pluck('customer_id')->unique();

        return [
            'top' => $with->groupBy('customer_id')->map(fn ($g, $id) => ['id' => (int) $id, 'name' => $names[$id] ?? 'Customer', 'amount' => (int) $g->sum('total'), 'orders' => $g->count(), 'owes' => (int) $g->sum('balance_due')])->sortByDesc('amount')->values()->take(15)->all(),
            'top_orders' => $with->groupBy('customer_id')->map(fn ($g, $id) => ['id' => (int) $id, 'name' => $names[$id] ?? 'Customer', 'amount' => (int) $g->sum('total'), 'orders' => $g->count(), 'owes' => (int) $g->sum('balance_due')])->sortByDesc('orders')->values()->take(15)->all(),
            'on_file' => Customer::count(),
            'buyers' => $buyers->count(),
            'returning' => $buyers->intersect($firstEver)->count(),
            'new_buyers' => $buyers->diff($firstEver)->count(),
            'new_on_file' => Customer::whereBetween('created_at', [$from, $to])->count(),
            'walk_in_sales' => $walkIn->count(),
            'walk_in_amount' => (int) $walkIn->sum('total'),
        ];
    }

    private function expenseCategories($expenses): array
    {
        $names = ExpenseCategory::withTrashed()->pluck('name', 'id');

        return $expenses->groupBy('category_id')->map(fn ($g, $id) => ['name' => $names[$id] ?? 'Other', 'amount' => (int) $g->sum('amount'), 'count' => $g->count()])->sortByDesc('amount')->values()->all();
    }

    private function basket($sales): array
    {
        if ($sales->isEmpty()) { return ['items_per_sale' => 0, 'units_per_sale' => 0]; }

        $lines = SaleLine::query()->whereIn('sale_id', $sales->pluck('id'))->get(['sale_id', 'quantity', 'factor']);

        return ['items_per_sale' => round($lines->count() / $sales->count(), 1), 'units_per_sale' => round($lines->sum('quantity') / $sales->count(), 1)];
    }

    /** Money still owed to the depot on completed sales, whatever the date range. */
    private function receivables(?int $branch): array
    {
        $q = Sale::query()->where('status', 'completed')->where('balance_due', '>', 0)->when($branch, fn ($q) => $q->where('branch_id', $branch));

        return ['amount' => (int) $q->sum('balance_due'), 'sales' => (clone $q)->count(), 'customers' => (clone $q)->whereNotNull('customer_id')->distinct()->count('customer_id')];
    }

    /** True when sales exist but no cost was recorded, so profit figures would overstate. */
    private function missingCost($sales): bool
    {
        return $sales->isNotEmpty() && $sales->sum('cogs_total') === 0;
    }

    /** Payments received in the period, newest first (capped), for the transaction history table. */
    private function transactions(Carbon $from, Carbon $to, ?int $branch): array
    {
        $q = SalePayment::query()->whereBetween('paid_at', [$from, $to])->when($branch, fn ($q) => $q->where('branch_id', $branch));
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('paid_at')->limit(200)->get(['id', 'sale_id', 'method', 'amount', 'reference', 'paid_at', 'voided_at']);
        $sales = Sale::withoutGlobalScopes()->whereIn('id', $rows->pluck('sale_id')->unique())->get(['id', 'number', 'customer_id', 'channel'])->keyBy('id');
        $names = Customer::whereIn('id', $sales->pluck('customer_id')->filter()->unique())->pluck('name', 'id');

        return [
            'total' => $total,
            'rows' => $rows->map(fn ($p) => [
                'id' => $p->id, 'date' => $p->paid_at?->toIso8601String(), 'number' => $sales[$p->sale_id]->number ?? null,
                'customer' => ($sales[$p->sale_id]->customer_id ?? null) ? ($names[$sales[$p->sale_id]->customer_id] ?? 'Customer') : null,
                'amount' => (int) $p->amount, 'method' => $p->method, 'channel' => $sales[$p->sale_id]->channel ?? null,
                'status' => $p->voided_at ? 'voided' : 'completed', 'reference' => $p->reference,
            ])->values()->all(),
        ];
    }

    /** What is on the shelf today (stock is a snapshot, not tied to the date range) and how products moved in the period. */
    private function catalogue(array $cur, ?int $branch): array
    {
        $products = Product::query()->where('is_active', true)->get(['id', 'name', 'category_id']);
        $stock = StockBalance::query()->where('status', 'saleable')
            ->when($branch, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('branch_id', $branch)))
            ->get(['product_id', 'quantity'])->groupBy('product_id')->map(fn ($g) => (int) $g->sum('quantity'));

        // What the stock is worth, the same way as on the Products page (average cost of what was received, else the cost
        // price; selling price of the ways each product is sold), for the stock in view (all branches, or the chosen one).
        $withUnits = Product::query()->where('is_active', true)->with(['units' => fn ($q) => $q->where('is_active', true), 'units.unit:id,name'])->get();
        $valuation = app(\App\Modules\Catalogue\Services\StockValuation::class)->value($withUnits, $stock, app(\App\Support\Tenancy\AccessScope::class)->requireStoreId());

        $soldUnits = $cur['lines']->groupBy('product_id')->map(fn ($g) => (int) $g->sum('quantity'));
        $catNames = ProductCategory::pluck('name', 'id');
        $byCat = $products->groupBy('category_id')->map(fn ($g, $cid) => [
            'name' => $catNames[$cid] ?? 'Uncategorised',
            'units' => (int) $g->sum(fn ($p) => $soldUnits[$p->id] ?? 0),
        ])->filter(fn ($c) => $c['units'] > 0)->sortByDesc('units')->values()->take(8)->all();

        // Bundles use their products' stock, so they are never "out of stock" themselves.
        $out = $withUnits->filter(fn ($p) => ! $p->is_bundle && ($stock[$p->id] ?? 0) <= 0);
        // Slow movers: in stock, not sold in the period. Their stock is written the way it is sold ("20 Full crates"), and
        // ranked by what it is worth at cost (stock of different products cannot be compared in pieces).
        $worth = collect($valuation['rows'])->keyBy('id');
        $slow = $withUnits->filter(fn ($p) => ($stock[$p->id] ?? 0) > 0 && ! isset($soldUnits[$p->id]))
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'stock' => \App\Support\Qty::text($p, (int) $stock[$p->id]),
                'value' => (int) ($worth[$p->id]['inventory'] ?? 0) ?: (int) ($worth[$p->id]['retail'] ?? 0)])
            ->sortByDesc('value')->values()->take(10)->all();

        return [
            'total_products' => $products->count(),
            // (Stock of different products is not added up in pieces; see in_stock and stock_value.)
            'in_stock' => $withUnits->filter(fn ($p) => ! $p->is_bundle && ($stock[$p->id] ?? 0) > 0)->count(),
            'stock_value' => $valuation['inventory'],
            'stock_value_products' => count($valuation['rows']) - $valuation['without_cost'],
            'stock_without_cost' => $valuation['without_cost'],
            'retail_value' => $valuation['retail'],
            'out_of_stock' => $out->count(),
            'out_of_stock_names' => $out->pluck('name')->take(10)->values()->all(),
            // Categories that hold at least one active product.
            'categories' => $products->pluck('category_id')->filter()->unique()->count(),
            // The ways products are sold (Full crate, Half crate, Pack…): distinct variation names in use on active
            // products, not counting hidden counting units or switched-off variations.
            'pack_sizes' => $withUnits->flatMap(fn ($p) => $p->units->filter(fn ($u) => ! ($u->is_group ?? false) && $p->sells($u))->map(fn ($u) => mb_strtolower((string) $u->unit?->name)))
                ->filter(fn ($n) => $n !== '' && ! \App\Support\Qty::isPiece($n))->unique()->count(),
            'top_categories' => $byCat,
            'slow_movers' => $slow,
        ];
    }

    /** Discounts and price promotions given in the period, plus rebates the depot earned from the manufacturer. */
    private function discounts(array $cur, Carbon $from, Carbon $to): array
    {
        $sales = $cur['sales'];
        $names = Product::whereIn('id', $cur['lines']->pluck('product_id')->unique())->pluck('name', 'id');
        $perProduct = $cur['lines']->groupBy('product_id')->map(function ($g, $id) use ($names) {
            return ['id' => (int) $id, 'name' => $names[$id] ?? 'Product', 'discount' => (int) $g->sum(fn ($l) => max(0, $l->list_price - $l->unit_price) * $l->quantity), 'units' => (int) $g->sum('quantity')];
        })->filter(fn ($r) => $r['discount'] > 0)->sortByDesc('discount')->values()->take(10)->all();

        $withDiscount = $sales->where('discount_total', '>', 0);
        $rebates = RebateCalculation::query()->whereNull('voided_at')->whereBetween('period_end', [$from->toDateString(), $to->toDateString()])->get(['status', 'total_rebate']);

        return [
            'sales_with_discount' => $withDiscount->count(),
            'share_of_sales' => $sales->count() ? round($withDiscount->count() / $sales->count() * 100) : 0,
            'average_discount' => $withDiscount->count() ? intdiv((int) $withDiscount->sum('discount_total'), $withDiscount->count()) : 0,
            'by_channel' => $sales->groupBy('channel')->map(fn ($g, $k) => ['key' => (string) $k, 'amount' => (int) $g->sum('discount_total'), 'count' => $g->where('discount_total', '>', 0)->count()])->filter(fn ($r) => $r['amount'] > 0)->sortByDesc('amount')->values()->all(),
            'top_products' => $perProduct,
            'rebates' => ['count' => $rebates->count(), 'amount' => (int) $rebates->sum('total_rebate'), 'by_status' => $rebates->groupBy('status')->map(fn ($g, $k) => ['key' => (string) $k, 'amount' => (int) $g->sum('total_rebate'), 'count' => $g->count()])->values()->all()],
        ];
    }
}
