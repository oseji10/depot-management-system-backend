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
    private const OPEN = '(total - applied_to_balance - refunded - settled)';

    private const WITH = ['sale:id,number,sold_at', 'customer:id,name,phone', 'creator:id,name', 'lines.product:id,name,sku', 'lines.unit:id,name', 'warehouse:id,name,type'];

    public function __construct(private ReturnService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = SaleReturn::query()->with(['sale:id,number', 'customer:id,name,phone', 'creator:id,name'])
            ->when($request->query('sale_id'), fn ($q, $v) => $q->where('sale_id', $v))
            ->when($request->query('customer_id'), fn ($q, $v) => $q->where('customer_id', $v))
            // open: the business still owes the customer something on it; settled: nothing left to hand back.
            ->when($request->query('status') === 'open', fn ($q) => $q->whereRaw(self::OPEN.' > 0'))
            ->when($request->query('status') === 'settled', fn ($q) => $q->whereRaw(self::OPEN.' <= 0'))
            ->when($request->query('search'), fn ($q, $s) => $q->where(fn ($w) => $w->where('number', 'like', "%{$s}%")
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
            'open' => (clone $open)->count(),
            'owed' => (int) (clone $open)->sum(DB::raw(self::OPEN)),
            'settled_this_month' => (int) CreditNoteSettlement::where('settled_at', '>=', now()->startOfMonth())->sum('amount'),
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

        return response()->json($return->load(self::WITH), 201);
    }
}
