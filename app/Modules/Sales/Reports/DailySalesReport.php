<?php

namespace App\Modules\Sales\Reports;

use App\Support\Qty;
use App\Modules\Catalogue\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Everything in the daily sales report for one business and one day, worked out in the business's own time zone.
 * Plain queries filtered by store, so it runs the same from the scheduler (no signed-in user) as from the app.
 * Amounts are kobo.
 */
class DailySalesReport
{
    public function build(int $storeId, string $date): array
    {
        $store = DB::table('stores')->where('id', $storeId)->first();
        abort_unless($store, 404);

        $tz = $store->timezone ?: 'Africa/Lagos';
        $day = CarbonImmutable::parse($date, $tz)->startOfDay();

        $today = $this->totals($storeId, $day, $tz);
        $yesterday = $this->totals($storeId, $day->subDay(), $tz);
        $lastWeek = $this->totals($storeId, $day->subWeek(), $tz);
        [$from, $to] = $this->range($day, $tz);

        return [
            'store' => ['name' => $store->name, 'address' => $store->address, 'phone' => $store->phone, 'email' => $store->email, 'logo' => $this->logo($store)],
            'date' => $day->toDateString(),
            'date_label' => $day->format('l, j F Y'),
            'generated_at' => CarbonImmutable::now($tz)->format('j M Y, g:i A'),
            'today' => $today,
            'yesterday' => $yesterday,
            'last_week' => $lastWeek,
            'payments' => $this->payments($storeId, $from, $to, $day->subDay(), $tz),
            'origins' => $this->origins($storeId, $from, $to),
            'branches' => $this->branches($storeId, $from, $to),
            'staff' => $this->staff($storeId, $from, $to),
            'products' => $this->products($storeId, $from, $to),
            'customers' => $this->customers($storeId, $from, $to),
            'returns' => $this->returns($storeId, $from, $to),
            'expenses' => $this->expenses($storeId, $day),
            'voids' => $this->voids($storeId, $from, $to),
            'receivables' => (int) DB::table('sales')->where('store_id', $storeId)->where('status', 'completed')->sum('balance_due'),
            'low_stock' => $this->lowStock($storeId),
            'trend' => $this->trend($storeId, $day, $tz),
        ];
    }

    /** The day as a [from, to) range in the database's time zone. */
    private function range(CarbonImmutable $day, string $tz): array
    {
        $db = config('app.timezone', 'UTC');

        return [$day->setTimezone($db)->toDateTimeString(), $day->addDay()->setTimezone($db)->toDateTimeString()];
    }

    private function sales(int $storeId, string $from, string $to)
    {
        return DB::table('sales')->where('sales.store_id', $storeId)->where('sales.status', 'completed')
            ->where('sales.sold_at', '>=', $from)->where('sales.sold_at', '<', $to)
            ->when(Schema::hasColumn('sales', 'deleted_at'), fn ($q) => $q->whereNull('sales.deleted_at'));
    }

    /** The headline numbers for one day. */
    private function totals(int $storeId, CarbonImmutable $day, string $tz): array
    {
        [$from, $to] = $this->range($day, $tz);
        $deposits = Schema::hasColumn('sales', 'deposit_total') ? 'SUM(deposit_total)' : '0';

        $s = $this->sales($storeId, $from, $to)
            ->selectRaw("COUNT(*) AS n, COALESCE(SUM(total),0) AS total, COALESCE(SUM(discount_total),0) AS discount, COALESCE(SUM(cogs_total),0) AS cogs,
                COALESCE(SUM(balance_due),0) AS credit, COALESCE({$deposits},0) AS deposits, COUNT(DISTINCT customer_id) AS customers")->first();

        $items = (int) DB::table('sale_lines')->joinSub($this->sales($storeId, $from, $to)->select('sales.id'), 's', 's.id', '=', 'sale_lines.sale_id')
            ->sum('sale_lines.quantity'); // as sold, never pieces

        $collected = (int) DB::table('sale_payments')->where('store_id', $storeId)->whereNull('voided_at')
            ->where('paid_at', '>=', $from)->where('paid_at', '<', $to)->sum('amount');

        $total = (int) $s->total;

        return [
            'orders' => (int) $s->n, 'sales' => $total, 'discount' => (int) $s->discount, 'cogs' => (int) $s->cogs,
            'profit' => $total - (int) $s->cogs, 'margin' => $total > 0 ? round(($total - (int) $s->cogs) / $total * 100, 1) : 0.0,
            'average' => $s->n > 0 ? intdiv($total, (int) $s->n) : 0, 'items' => $items, 'credit' => (int) $s->credit,
            'deposits' => (int) $s->deposits, 'collected' => $collected, 'customers' => (int) $s->customers,
        ];
    }

    /** Money received today by method, with yesterday's for comparison, and how much of it paid off older sales. */
    private function payments(int $storeId, string $from, string $to, CarbonImmutable $prevDay, string $tz): array
    {
        [$pFrom, $pTo] = $this->range($prevDay, $tz);
        $base = fn ($a, $b) => DB::table('sale_payments')->where('sale_payments.store_id', $storeId)->whereNull('sale_payments.voided_at')
            ->where('sale_payments.paid_at', '>=', $a)->where('sale_payments.paid_at', '<', $b);

        $now = $base($from, $to)->selectRaw('method, SUM(amount) AS amount, COUNT(*) AS n')->groupBy('method')->get()->keyBy('method');
        $prev = $base($pFrom, $pTo)->selectRaw('method, SUM(amount) AS amount')->groupBy('method')->pluck('amount', 'method');

        $old = (int) $base($from, $to)->join('sales', 'sales.id', '=', 'sale_payments.sale_id')->where('sales.sold_at', '<', $from)->sum('sale_payments.amount');

        $labels = ['cash' => 'Cash', 'transfer' => 'Bank transfer', 'pos' => 'POS card'];
        $methods = collect(array_unique([...array_keys($labels), ...$now->keys()->all()]))->map(fn ($m) => [
            'label' => $labels[$m] ?? ucfirst($m), 'amount' => (int) ($now[$m]->amount ?? 0), 'count' => (int) ($now[$m]->n ?? 0), 'previous' => (int) ($prev[$m] ?? 0),
        ])->values()->all();

        return ['methods' => $methods, 'debt_collected' => $old];
    }

    /** Where the sales were made: each shop floor and each van. */
    private function origins(int $storeId, string $from, string $to): array
    {
        $rows = $this->sales($storeId, $from, $to)->join('warehouses as w', 'w.id', '=', 'sales.warehouse_id')
            ->selectRaw('w.name, w.type, COUNT(*) AS n, SUM(sales.total) AS total')->groupBy('w.id', 'w.name', 'w.type')->orderByDesc('total')->get();
        $sum = max(1, (int) $rows->sum('total'));

        return $rows->map(fn ($r) => ['name' => $r->name, 'van' => $r->type === 'van', 'orders' => (int) $r->n, 'total' => (int) $r->total, 'share' => round($r->total / $sum * 100, 1)])->all();
    }

    private function branches(int $storeId, string $from, string $to): array
    {
        return $this->sales($storeId, $from, $to)->join('branches as b', 'b.id', '=', 'sales.branch_id')
            ->selectRaw('b.name, COUNT(*) AS n, SUM(sales.total) AS total, SUM(CAST(sales.total AS SIGNED) - CAST(sales.cogs_total AS SIGNED)) AS profit')->groupBy('b.id', 'b.name')->orderByDesc('total')->get()
            ->map(fn ($r) => ['name' => $r->name, 'orders' => (int) $r->n, 'total' => (int) $r->total, 'profit' => (int) $r->profit])->all();
    }

    /** Who sold what: cashiers at the counter and van salesmen, their share of the day's sales and the products each sold. */
    private function staff(int $storeId, string $from, string $to): array
    {
        return array_map(fn ($s) => [
            'name' => $s['name'], 'orders' => $s['orders'], 'total' => $s['sales'], 'credit' => $s['credit'], 'share' => $s['share'],
            'van' => $s['van_share'] >= 50, 'products' => $s['products'],
        ], app(StaffPerformance::class)->build($storeId, $from, $to)['staff']);
    }

    /**
     * Every product sold today, biggest earner first, with how much was sold written the way the product is sold
     * ("20 Full crates + 3 Half crates", or a plain number), never in the pieces stock is counted in.
     */
    private function products(int $storeId, string $from, string $to): array
    {
        $rows = DB::table('sale_lines as l')->joinSub($this->sales($storeId, $from, $to)->select('sales.id'), 's', 's.id', '=', 'l.sale_id')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->selectRaw('p.id, p.name, SUM(l.quantity * l.factor) AS base, SUM(l.line_total) AS revenue, SUM(CAST(l.line_total AS SIGNED) - CAST(l.cost_total AS SIGNED)) AS profit')
            ->groupBy('p.id', 'p.name')->orderByDesc('revenue')->get();
        $sum = max(1, (int) $rows->sum('revenue'));
        $qty = $this->quantities($rows->map(fn ($r) => [(int) $r->id, (int) $r->base])->all());

        return $rows->map(fn ($r, $i) => [
            'name' => $r->name, 'qty' => $qty[$i],
            'revenue' => (int) $r->revenue, 'profit' => (int) $r->profit, 'share' => round($r->revenue / $sum * 100, 1),
        ])->all();
    }

    /**
     * Stock counts written the way each product is sold.
     *
     * @param  list<array{0: int, 1: int}>  $pairs  product id, quantity in stock-counting units
     * @return list<string>
     */
    private function quantities(array $pairs): array
    {
        $products = Product::withoutGlobalScopes()->with('units.unit')->whereIn('id', array_unique(array_column($pairs, 0)))->get()->keyBy('id');

        // Whole variations only: "7 Crates", never "7.75 Crates" for a few loose bottles.
        return array_map(fn ($p) => ($product = $products->get($p[0])) ? Qty::text($product, $p[1], true) : number_format($p[1]), $pairs);
    }

    private function customers(int $storeId, string $from, string $to): array
    {
        $buyers = $this->sales($storeId, $from, $to)->whereNotNull('customer_id')->distinct()->pluck('customer_id');
        $returning = $buyers->isEmpty() ? 0 : DB::table('sales')->where('store_id', $storeId)->where('status', 'completed')->whereIn('customer_id', $buyers)
            ->where('sold_at', '<', $from)->distinct()->count('customer_id');

        $top = $this->sales($storeId, $from, $to)->join('customers as c', 'c.id', '=', 'sales.customer_id')
            ->selectRaw('c.name, COUNT(*) AS n, SUM(sales.total) AS total, SUM(sales.balance_due) AS owing')->groupBy('c.id', 'c.name')->orderByDesc('total')->limit(10)->get()
            ->map(fn ($r) => ['name' => $r->name, 'orders' => (int) $r->n, 'total' => (int) $r->total, 'owing' => (int) $r->owing])->all();

        return [
            'buyers' => $buyers->count(),
            'new' => (int) DB::table('customers')->where('store_id', $storeId)->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
            'returning' => $returning,
            'walk_in' => (int) $this->sales($storeId, $from, $to)->whereNull('customer_id')->count(),
            'top' => $top,
        ];
    }

    private function returns(int $storeId, string $from, string $to): array
    {
        if (! Schema::hasTable('sale_returns')) {
            return ['count' => 0, 'total' => 0, 'refunded' => 0];
        }

        $r = DB::table('sale_returns')->where('store_id', $storeId)->where('returned_at', '>=', $from)->where('returned_at', '<', $to)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(total),0) AS total, COALESCE(SUM(refunded),0) AS refunded')->first();

        return ['count' => (int) $r->n, 'total' => (int) $r->total, 'refunded' => (int) $r->refunded];
    }

    private function expenses(int $storeId, CarbonImmutable $day): array
    {
        if (! Schema::hasTable('expenses')) {
            return ['total' => 0, 'cash' => 0, 'items' => []];
        }

        $q = DB::table('expenses as e')->where('e.store_id', $storeId)->where('e.status', 'posted')->whereDate('e.expense_date', $day->toDateString())
            ->when(Schema::hasColumn('expenses', 'deleted_at'), fn ($q) => $q->whereNull('e.deleted_at'));

        $items = (clone $q)->join('expense_categories as c', 'c.id', '=', 'e.category_id')->selectRaw('c.name, SUM(e.amount) AS amount, COUNT(*) AS n')
            ->groupBy('c.id', 'c.name')->orderByDesc('amount')->get()->map(fn ($r) => ['name' => $r->name, 'amount' => (int) $r->amount, 'count' => (int) $r->n])->all();

        return ['total' => (int) (clone $q)->sum('e.amount'), 'cash' => (int) (clone $q)->where('e.method', 'cash')->sum('e.amount'), 'items' => $items];
    }

    private function voids(int $storeId, string $from, string $to): array
    {
        $r = DB::table('sales')->where('store_id', $storeId)->where('status', 'void')->where('sold_at', '>=', $from)->where('sold_at', '<', $to)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(total),0) AS total')->first();

        return ['count' => (int) $r->n, 'total' => (int) $r->total];
    }

    /** Products at or below their reorder level right now. */
    private function lowStock(int $storeId): array
    {
        if (! Schema::hasTable('reorder_levels')) {
            return [];
        }

        $rows = DB::table('reorder_levels as r')->where('r.store_id', $storeId)
            ->join('products as p', 'p.id', '=', 'r.product_id')->join('warehouses as w', 'w.id', '=', 'r.warehouse_id')
            ->leftJoin('stock_balances as b', fn ($j) => $j->on('b.product_id', '=', 'r.product_id')->on('b.warehouse_id', '=', 'r.warehouse_id')->where('b.status', '=', 'saleable'))
            ->selectRaw('p.id, p.name, w.name AS warehouse, r.min_quantity AS min, COALESCE(SUM(b.quantity),0) AS qty')
            ->groupBy('r.id', 'p.id', 'p.name', 'w.name', 'r.min_quantity')->havingRaw('COALESCE(SUM(b.quantity),0) <= r.min_quantity')
            ->orderBy('qty')->limit(15)->get();
        // Written the way the product is sold, never in the pieces stock is counted in.
        $text = $this->quantities($rows->flatMap(fn ($r) => [[(int) $r->id, (int) $r->qty], [(int) $r->id, (int) $r->min]])->all());

        return $rows->values()->map(fn ($r, $i) => ['name' => $r->name, 'warehouse' => $r->warehouse, 'qty' => $text[$i * 2], 'min' => $text[$i * 2 + 1]])->all();
    }

    /** Sales for the 7 days ending on the report day, for the small chart. */
    private function trend(int $storeId, CarbonImmutable $day, string $tz): array
    {
        $out = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = $day->subDays($i);
            [$a, $b] = $this->range($d, $tz);
            $out[] = ['label' => $d->format('D'), 'date' => $d->format('j M'), 'total' => (int) $this->sales($storeId, $a, $b)->sum('total')];
        }

        return $out;
    }

    /** The logo as a data URI so the PDF needs no network. */
    private function logo(object $store): ?string
    {
        try {
            if ($store->logo_path && Storage::disk('local')->exists($store->logo_path)) {
                $bytes = Storage::disk('local')->get($store->logo_path);
                if ($small = $this->shrink($bytes)) {
                    return 'data:image/png;base64,'.base64_encode($small);
                }
                $mime = Storage::disk('local')->mimeType($store->logo_path) ?: 'image/png';

                return 'data:'.$mime.';base64,'.base64_encode($bytes);
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * The logo is printed 42px high, but an uploaded logo can be thousands of pixels wide. Opening a picture that big
     * inside the PDF uses a lot of memory, more than a web request is allowed, so the report failed when sent from the
     * page. Shrink it to a small PNG first. Null when it can't be shrunk (the original is used).
     */
    private function shrink(string $bytes): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! ($size = @getimagesizefromstring($bytes))) {
            return null;
        }
        [$w, $h] = $size;
        if ($h <= 160 || $w < 1 || $h < 1 || $w * $h > 40_000_000) {
            return null;
        }
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            return null;
        }
        $nh = 160;
        $nw = max(1, (int) round($w * $nh / $h));
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagepng($out);
        $png = (string) ob_get_clean();
        imagedestroy($img);
        imagedestroy($out);

        return $png !== '' ? $png : null;
    }
}
