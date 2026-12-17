<?php

namespace App\Console\Commands;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SaleLine;
use App\Modules\Sales\Models\SaleReturn;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Shows where the gross profit on the Analytics page came from, product by product, so a figure that looks wrong can
 * be traced to the sales behind it. Nothing is changed.
 *
 * Gross profit is what was sold less what it cost: (sales - returns) - (cost of goods - cost of goods returned).
 * Cost comes off the running average cost of the stock at the moment of each sale, so a product bought cheaper
 * earlier, or received without its cost price, shows up here as profit even when today's price is the same.
 *
 *   php artisan profit:explain                                (the last 30 days)
 *   php artisan profit:explain --from=2026-11-16 --to=2026-12-16
 *   php artisan profit:explain --days=1                       (today)
 *   php artisan profit:explain --branch=2
 */
class ExplainProfit extends Command
{
    protected $signature = 'profit:explain
        {--from= : First day, YYYY-MM-DD (default: 30 days ago)}
        {--to= : Last day, YYYY-MM-DD (default: today)}
        {--days= : Instead of dates, the last N days including today}
        {--branch= : Only this branch id (default: the whole business)}
        {--store= : The store id, when the system holds more than one business}';

    protected $description = 'Explain the gross profit figure for a period, product by product';

    public function handle(): int
    {
        $storeId = (int) ($this->option('store') ?: DB::table('stores')->orderBy('id')->value('id'));

        if (! $storeId) {
            $this->error('No business found.');

            return self::FAILURE;
        }

        [$from, $to] = $this->period();
        $branch = $this->option('branch') ? (int) $this->option('branch') : null;

        $sales = Sale::withoutGlobalScopes()->where('store_id', $storeId)->where('status', 'completed')
            ->whereBetween('sold_at', [$from, $to])
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))
            ->get(['id', 'number', 'total', 'cogs_total', 'sold_at']);

        $this->line('');
        $this->info('Gross profit for '.$from->toDateString().' to '.$to->toDateString().($branch ? " (branch {$branch})" : ' (whole business)'));
        $this->line('');

        if ($sales->isEmpty()) {
            $this->warn('No completed sales in this period.');

            return self::SUCCESS;
        }

        $returns = SaleReturn::withoutGlobalScopes()->where('store_id', $storeId)->whereBetween('returned_at', [$from, $to])
            ->when($branch, fn ($q) => $q->where('branch_id', $branch))->get(['total', 'cogs_back']);

        $lines = SaleLine::withoutGlobalScopes()->whereIn('sale_id', $sales->pluck('id'))
            ->get(['sale_id', 'product_id', 'unit_id', 'quantity', 'factor', 'line_total', 'cost_total']);
        $names = Product::withoutGlobalScopes()->whereIn('id', $lines->pluck('product_id')->unique())->pluck('name', 'id');

        // What the same goods would cost at the average the stock is carried at now. A big gap means the cost
        // the sale was charged is not what the product costs today.
        $costs = DB::table('product_costs')->where('store_id', $storeId)
            ->whereIn('product_id', $lines->pluck('product_id')->unique())->get()->keyBy('product_id');

        $rows = $lines->groupBy('product_id')->map(function ($g, $id) use ($names, $costs) {
            $revenue = (int) $g->sum('line_total');
            $cost = (int) $g->sum('cost_total');
            $base = (int) $g->sum(fn ($l) => $l->quantity * $l->factor);
            $now = $costs[$id] ?? null;
            $nowPer = $now && $now->quantity > 0 ? $now->value / $now->quantity : null;

            return [
                'name' => $names[$id] ?? ('Product #'.$id),
                'units' => (int) $g->sum('quantity'),
                'base' => $base,
                'revenue' => $revenue,
                'cost' => $cost,
                'profit' => $revenue - $cost,
                'charged_per' => $base > 0 ? $cost / $base : null,
                'now_per' => $nowPer,
                'free' => $g->filter(fn ($l) => (int) $l->cost_total <= 0)->count(),
                'free_value' => (int) $g->filter(fn ($l) => (int) $l->cost_total <= 0)->sum('line_total'),
            ];
        })->sortByDesc(fn ($r) => abs($r['profit']))->values();

        $this->table(
            ['Product', 'Sold (as sold)', 'Sales', 'Cost of goods', 'Profit', 'Margin', 'Cost/item charged', 'Cost/item now'],
            $rows->map(fn ($r) => [
                $r['name'],
                number_format($r['units']),
                $this->money($r['revenue']),
                $this->money($r['cost']),
                $this->money($r['profit']),
                $r['revenue'] ? round($r['profit'] * 100 / $r['revenue'], 1).'%' : '-',
                $r['charged_per'] === null ? '-' : $this->money((int) round($r['charged_per'])),
                $r['now_per'] === null ? 'no cost held' : $this->money((int) round($r['now_per'])),
            ])->all(),
        );

        $revenue = (int) $sales->sum('total');
        $cogs = (int) $sales->sum('cogs_total');
        $returned = (int) $returns->sum('total');
        $costBack = (int) $returns->sum('cogs_back');
        $gross = ($revenue - $returned) - ($cogs - $costBack);

        $this->line('');
        $this->line('  Sales                '.$this->money($revenue).'   ('.$sales->count().' sales)');
        $this->line('  Less returns         '.$this->money(-$returned).($returns->count() ? '   ('.$returns->count().' returns)' : ''));
        $this->line('  Less cost of goods   '.$this->money(-($cogs - $costBack)));
        $this->line('  ------------------------------------');
        $this->line('  GROSS PROFIT         '.$this->money($gross));
        $this->line('');

        $noCost = $rows->sum('free_value');
        if ($noCost > 0) {
            $this->line('  No cost recorded: '.$this->money($noCost));
            $this->line('  Those sales count their whole price as profit. Receive that stock with its cost price, or');
            $this->line('  correct the receipt, and the profit comes down.');
        }

        $drift = $rows->filter(fn ($r) => $r['charged_per'] !== null && $r['now_per'] !== null && $r['now_per'] > 0
            && abs($r['charged_per'] - $r['now_per']) > max(1, $r['now_per'] * 0.02));

        if ($drift->isNotEmpty()) {
            $this->line('');
            $this->line('  Costed differently from what the stock is carried at now:');
            foreach ($drift as $r) {
                $this->line(sprintf('    %s: charged %s an item, carried at %s an item', $r['name'],
                    $this->money((int) round($r['charged_per'])), $this->money((int) round($r['now_per']))));
            }
            $this->line('  This is normal after a price change or a receipt correction: sales made before it keep the cost they were given.');
        }

        $this->line('');
        $this->line('  Cost is the average the stock was carried at when each sale was made, not today\'s buying price.');

        return self::SUCCESS;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(): array
    {
        if ($days = (int) $this->option('days')) {
            return [now()->subDays(max(0, $days - 1))->startOfDay(), now()->endOfDay()];
        }

        $from = $this->option('from') ? Carbon::parse($this->option('from'))->startOfDay() : now()->subDays(30)->startOfDay();
        $to = $this->option('to') ? Carbon::parse($this->option('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }

    private function money(int $kobo): string
    {
        return ($kobo < 0 ? '-' : '').'N'.number_format(abs($kobo) / 100, 2);
    }
}
