<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Models\CreditNoteSettlement;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SaleReturn;
use App\Modules\Sales\Models\SaleReturnLine;
use App\Modules\Sales\Services\ReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SaleReturnController extends Controller
{
    /** What is still owed to the customer on a credit note, as SQL (see SaleReturn::open_amount). */
    private const OPEN = "(CASE WHEN credit_status = 'issued' THEN total - applied_to_balance - refunded - settled ELSE 0 END)";

    private const WITH = ['sale:id,number,sold_at,balance_due,status', 'customer:id,name,phone', 'creator:id,name', 'creditor:id,name', 'lines.product:id,name,sku', 'lines.unit:id,name', 'warehouse:id,name,type'];

    public function __construct(private ReturnService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = SaleReturn::query()->with(['sale:id,number', 'customer:id,name,phone', 'creator:id,name'])
            ->when($request->query('sale_id'), fn ($q, $v) => $q->where('sale_id', $v))
            // Credit notes page: only returns whose credit note was issued. Returns page: ?credit=pending|issued|none.
            ->when($request->boolean('credit_notes'), fn ($q) => $q->where('credit_status', 'issued'))
            ->when(in_array($request->query('credit'), ['pending', 'issued', 'none'], true), fn ($q) => $q->where('credit_status', $request->query('credit')))
            ->when($request->query('customer_id'), fn ($q, $v) => $q->where('customer_id', $v))
            // open: the business still owes the customer something on it; settled: nothing left to hand back.
            ->when($request->query('status') === 'open', fn ($q) => $q->whereRaw(self::OPEN.' > 0'))
            ->when($request->query('status') === 'settled', fn ($q) => $q->whereRaw(self::OPEN.' <= 0'))
            ->when($request->query('search'), fn ($q, $s) => $q->where(fn ($w) => $w->where('number', 'like', "%{$s}%")->orWhere('credit_number', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%"))
                ->orWhereHas('sale', fn ($c) => $c->where('number', 'like', "%{$s}%"))))
            // On the Credit notes page, the ones still owing the customer come first.
            ->when($request->query('sort') === 'open_first', fn ($q) => $q->orderByRaw('CASE WHEN '.self::OPEN.' > 0 THEN 0 ELSE 1 END'))
            ->orderByDesc('returned_at')->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json($rows);
    }

    /** Open credit notes: how many, and how much the business owes customers on them. */
    public function summary(): JsonResponse
    {
        $open = SaleReturn::query()->whereRaw(self::OPEN.' > 0');

        return response()->json([
            'awaiting_credit' => SaleReturn::query()->where('credit_status', 'pending')->count(),
            'open' => (clone $open)->count(),
            'owed' => (int) (clone $open)->sum(DB::raw(self::OPEN)),
            // Everything given back this month: paid back at the counter, taken off what customers owed, and settled later.
            'settled_this_month' => $this->settledSince(now($this->tz())->startOfMonth()->setTimezone(config('app.timezone', 'UTC'))),
        ]);
    }

    private function settledSince(\DateTimeInterface $from): int
    {
        $atIssue = SaleReturn::query()->where('credit_status', 'issued')->where('credited_at', '>=', $from)->selectRaw('COALESCE(SUM(refunded + applied_to_balance), 0) AS v')->value('v');

        return (int) $atIssue + (int) CreditNoteSettlement::where('settled_at', '>=', $from)->sum('amount');
    }

    private function tz(): string
    {
        return DB::table('stores')->where('id', app(\App\Support\Tenancy\AccessScope::class)->requireStoreId())->value('timezone') ?: 'Africa/Lagos';
    }

    /**
     * Returns over a period: how many and how much, against the period before and against sales; how the value went back
     * to customers; and which products, reasons, customers and staff they come from. Money in kobo.
     */
    public function analytics(Request $request): JsonResponse
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $tz = $this->tz();
        $db = config('app.timezone', 'UTC');
        $today = \Carbon\CarbonImmutable::now($tz)->startOfDay();
        $start = isset($data['from']) ? \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay() : $today->startOfMonth();
        $end = isset($data['to']) ? \Carbon\CarbonImmutable::createFromFormat('Y-m-d', $data['to'], $tz)->startOfDay() : $today;
        $days = (int) $start->diffInDays($end) + 1;
        abort_if($days > 400, 422, 'Pick a period of about a year or less.');
        [$from, $to] = [$start->setTimezone($db), $end->addDay()->setTimezone($db)];
        [$pFrom, $pTo] = [$start->subDays($days)->setTimezone($db), $from];

        $notes = fn ($a, $b) => SaleReturn::query()->where('returned_at', '>=', $a)->where('returned_at', '<', $b);
        $now = $notes($from, $to)->selectRaw('COUNT(*) AS n, COALESCE(SUM(total),0) AS value, COALESCE(SUM(refunded),0) AS refunded, COALESCE(SUM(applied_to_balance),0) AS applied, COALESCE(SUM(exchange_credit),0) AS exchange, COALESCE(SUM('.self::OPEN.'),0) AS open, COALESCE(SUM(CASE WHEN credit_status = \'pending\' THEN total ELSE 0 END),0) AS pending')->first();
        $before = $notes($pFrom, $pTo)->selectRaw('COUNT(*) AS n, COALESCE(SUM(total),0) AS value')->first();
        $ids = $notes($from, $to)->pluck('id');
        $later = CreditNoteSettlement::whereIn('sale_return_id', $ids)->groupBy('method')->selectRaw('method, SUM(amount) AS v')->pluck('v', 'method');
        $sales = (int) \App\Modules\Sales\Models\Sale::query()->where('status', 'completed')->where('sold_at', '>=', $from)->where('sold_at', '<', $to)->sum('total');

        // Value per day, or per month for long periods.
        $monthly = $days > 62;
        $series = [];
        for ($d = $start; $d <= $end; $d = $monthly ? $d->addMonth()->startOfMonth() : $d->addDay()) {
            $series[$monthly ? $d->format('Y-m') : $d->toDateString()] = 0;
        }
        foreach ($notes($from, $to)->get(['returned_at', 'total']) as $r) {
            $k = \Carbon\CarbonImmutable::parse($r->returned_at)->setTimezone($tz)->format($monthly ? 'Y-m' : 'Y-m-d');
            if (isset($series[$k])) {
                $series[$k] += (int) $r->total;
            }
        }

        $lines = DB::table('sale_return_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->whereIn('l.sale_return_id', $ids)
            ->groupBy('p.id', 'p.name')->selectRaw('p.id, p.name, SUM(l.quantity * l.factor) AS base, SUM(l.line_total) AS value')->orderByDesc('value')->limit(8)->get();
        $models = \App\Modules\Catalogue\Models\Product::withoutGlobalScopes()->with('units.unit')->whereIn('id', $lines->pluck('id'))->get()->keyBy('id');

        $top = fn ($rows) => $rows->map(fn ($r) => ['label' => $r->label ?: '–', 'value' => (int) $r->value, 'count' => (int) $r->n])->values();

        return response()->json([
            'from' => $start->toDateString(), 'to' => $end->toDateString(), 'days' => $days, 'monthly' => $monthly,
            'issued' => ['count' => (int) $now->n, 'value' => (int) $now->value],
            'previous' => ['count' => (int) $before->n, 'value' => (int) $before->value],
            'sales' => $sales,
            'return_rate' => $sales > 0 ? round((int) $now->value / $sales * 100, 1) : null,
            'given_back' => [
                ['key' => 'refunded', 'label' => 'Refunded', 'value' => (int) $now->refunded],
                ['key' => 'applied', 'label' => 'Off their debt', 'value' => (int) $now->applied],
                ['key' => 'later_money', 'label' => 'Refunded later', 'value' => (int) ($later['cash'] ?? 0) + (int) ($later['transfer'] ?? 0)],
                ['key' => 'later_sale', 'label' => 'Used on a sale', 'value' => (int) ($later['sale'] ?? 0)],
                ['key' => 'open', 'label' => 'Still owed', 'value' => (int) $now->open],
                // Returns whose credit note is not issued yet.
                ['key' => 'pending', 'label' => 'Credit not issued yet', 'value' => (int) $now->pending],
            ],
            'series' => collect($series)->map(fn ($v, $k) => ['date' => $k, 'value' => $v])->values(),
            'products' => $lines->map(fn ($r) => ['name' => $r->name, 'qty' => ($p = $models->get($r->id)) ? \App\Support\Qty::text($p, (int) $r->base, true) : number_format((int) $r->base), 'value' => (int) $r->value])->values(),
            'reasons' => $top($notes($from, $to)->groupByRaw('LOWER(TRIM(reason))')->selectRaw('MIN(reason) AS label, COUNT(*) AS n, SUM(total) AS value')->orderByDesc('value')->limit(6)->get()),
            'customers' => $top($notes($from, $to)->leftJoin('customers as c', 'c.id', '=', 'sale_returns.customer_id')->groupBy('c.id', 'c.name')
                ->selectRaw("COALESCE(c.name, 'Walk-in') AS label, COUNT(*) AS n, SUM(sale_returns.total) AS value")->orderByDesc('value')->limit(6)->get()),
            'staff' => $top($notes($from, $to)->join('users as u', 'u.id', '=', 'sale_returns.created_by')->groupBy('u.id', 'u.name')
                ->selectRaw('u.name AS label, COUNT(*) AS n, SUM(sale_returns.total) AS value')->orderByDesc('value')->limit(6)->get()),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $cn = SaleReturn::with([...self::WITH, 'settlements.sale:id,number', 'settlements.creator:id,name'])->findOrFail($id);

        return response()->json([
            ...$cn->toArray(),
            // The customer's sales that still have money owed, to use the credit on.
            'payable_sales' => $cn->customer_id ? Sale::where('customer_id', $cn->customer_id)->where('status', 'completed')->where('balance_due', '>', 0)
                ->orderBy('sold_at')->get(['id', 'number', 'sold_at', 'total', 'balance_due']) : [],
        ]);
    }

    /** Issue the credit note for a return (or close it with no credit, saying why). */
    public function credit(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'refund_method' => ['nullable', Rule::in(['cash', 'transfer', 'exchange', 'later'])],
            'none' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:255', 'required_if:none,true'],
        ]);
        SaleReturn::findOrFail($id);

        return response()->json($this->service->credit($id, $data, $request->user())->load(self::WITH));
    }

    /** Hand back what a credit note still owes, or use it on a sale the customer owes on. */
    public function settle(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(['cash', 'transfer', 'sale'])],
            'amount' => ['required', 'integer', 'min:1'],
            'account_id' => ['nullable', 'integer'],
            'sale_id' => ['required_if:method,sale', 'nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json($this->service->settle($id, $data, $request->user()));
    }

    /** What is still returnable on each line of a sale. */
    public function returnable(int $saleId): JsonResponse
    {
        $sale = Sale::with(['lines.product:id,name,sku', 'lines.unit:id,name'])->findOrFail($saleId);
        $done = SaleReturnLine::whereIn('sale_line_id', $sale->lines->pluck('id'))->groupBy('sale_line_id')->selectRaw('sale_line_id, SUM(quantity) AS qty')->pluck('qty', 'sale_line_id');

        return response()->json(['data' => $sale->lines->map(fn ($l) => [
            'sale_line_id' => $l->id, 'product' => $l->product?->name, 'unit' => $l->unit?->name, 'factor' => $l->factor,
            'unit_price' => $l->unit_price, 'sold' => $l->quantity, 'returned' => (int) ($done[$l->id] ?? 0), 'left' => $l->quantity - (int) ($done[$l->id] ?? 0),
        ])->values()]);
    }

    public function store(Request $request, int $saleId): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'restock_status' => ['sometimes', Rule::in(['saleable', 'damaged'])],
            'refund_method' => ['nullable', Rule::in(['cash', 'transfer', 'exchange', 'later'])],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.sale_line_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);

        Sale::findOrFail($saleId);
        $return = $this->service->create($saleId, $data, $request->user());

        return response()->json($return->fresh(self::WITH), 201);
    }
}
