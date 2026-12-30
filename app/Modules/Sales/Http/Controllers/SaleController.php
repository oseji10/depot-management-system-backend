<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SalePayment;
use App\Modules\Sales\Services\SaleService;
use App\Support\Tenancy\AccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SaleController extends Controller
{
    private const WITH = ['customer:id,name,first_name,last_name,business_name,phone,address', 'warehouse:id,name', 'branch:id,name', 'creator:id,name'];

    public function __construct(private AccessScope $access, private SaleService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = $this->filtered($request)
            ->with(self::WITH)->withCount(['lines', 'returns', 'returns as open_credit_notes' => fn ($q) => $q->where('credit_status', 'issued')->whereRaw('(total - applied_to_balance - refunded - settled) > 0'), 'returns as awaiting_credit' => fn ($q) => $q->where('credit_status', 'pending'),
                // So a sale that took goods back without crediting anything is not labelled as having a credit note.
                'returns as issued_credit_notes' => fn ($q) => $q->where('credit_status', 'issued')])
            ->orderByDesc('sold_at')->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json($rows);
    }

    /** Staff who have made sales, for the "Sold by" filter. */
    public function sellers(): JsonResponse
    {
        $ids = $this->visible()->whereNotNull('created_by')->distinct()->pluck('created_by');
        $users = \App\Models\User::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => $users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()]);
    }

    /** Headline figures for the same filters as the list, ignoring status so voids are counted separately. */
    public function summary(Request $request): JsonResponse
    {
        $base = $this->filtered($request, withStatus: false);

        $done = (clone $base)->where('status', 'completed');

        return response()->json([
            'orders' => (clone $base)->count(),
            'completed' => (clone $done)->count(),
            'voided' => (clone $base)->where('status', 'void')->count(),
            'unpaid' => (clone $done)->where('balance_due', '>', 0)->count(),
            'sales' => (int) (clone $done)->sum('total'),
            'collected' => (int) (clone $done)->sum('amount_paid'),
            'outstanding' => (int) (clone $done)->sum('balance_due'),
            'discounts' => (int) (clone $done)->sum('discount_total'),
            // Goods brought back on these sales (credit notes): "Total sales" less this is what the customers kept.
            'returned' => (int) (clone $done)->sum('returned_total'),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->load($id));
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $data = $request->validate(['warehouse_id' => ['required', 'integer'], ...$this->saleRules($storeId)]);

        $sale = $this->service->create($data, $request->user());

        return response()->json($this->load($sale->id), 201);
    }

    public function pay(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(SalePayment::METHODS)],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'reference' => ['nullable', 'string', 'max:80'],
            'pos_terminal_id' => ['nullable', 'integer'],
            'transfer_to' => ['nullable', Rule::in(['pos', 'account'])], 'account_id' => ['nullable', 'integer'],
        ]);

        $this->visible()->findOrFail($id);
        $this->service->addPayment($id, $data, $request->user());

        return response()->json($this->load($id));
    }

    public function void(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $this->visible()->findOrFail($id);
        $this->service->void($id, $data['reason'], $request->user());

        return response()->json($this->load($id));
    }

    /**
     * Put a sale on the right customer when the wrong one (or none) was picked. What the sale still owes, its container
     * deposits and any returns move with it. The new customer must be able to carry what is still owed.
     */
    public function changeCustomer(Request $request, int $id): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('store_id', $storeId)],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $this->visible()->findOrFail($id);

        \Illuminate\Support\Facades\DB::transaction(function () use ($id, $data, $request) {
            $sale = Sale::lockForUpdate()->findOrFail($id);
            $to = $data['customer_id'] ?? null;

            abort_if($sale->status !== 'completed', 422, 'Only a completed sale can be moved to another customer.');
            if ((int) $sale->customer_id === (int) $to) {
                return;
            }

            if ($to === null) {
                abort_if($sale->balance_due > 0, 422, 'This sale is still owed. It needs a named customer; pick one instead of walk-in.');
            } else {
                $customer = \App\Modules\Sales\Models\Customer::lockForUpdate()->findOrFail($to);
                abort_unless($customer->is_active, 422, 'That customer is not active.');
                if ($sale->balance_due > 0) {
                    $owing = \App\Modules\Sales\Models\Customer::outstanding([$customer->id])[$customer->id] ?? 0;
                    abort_if($owing + $sale->balance_due > $customer->credit_limit, 422, sprintf(
                        '%s owes %s and the credit limit is %s, so they cannot take on the %s still owed on this sale. Raise the limit first.',
                        $customer->name, number_format($owing / 100, 2), number_format($customer->credit_limit / 100, 2), number_format($sale->balance_due / 100, 2),
                    ));
                }
            }

            $from = $sale->customer_id;
            $sale->forceFill(['customer_id' => $to])->save();

            // Containers the customer took on this sale, and credit notes already raised on it, follow the sale.
            \App\Modules\Containers\Models\ContainerMovement::withoutGlobalScopes()->where('store_id', $sale->store_id)
                ->where('source_type', $sale->getMorphClass())->where('source_id', $sale->id)->where('party_type', 'customer')
                ->update(['party_id' => $to]);
            \App\Modules\Sales\Models\SaleReturn::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['customer_id' => $to]);

            \App\Support\Auditing\AuditLogger::record('sale.customer_changed', $sale, ['customer_id' => $from], ['customer_id' => $to, 'reason' => $data['reason'] ?? null], $request->user());
        });

        return response()->json($this->load($id));
    }

    /** What a sale's lines, payments and empties may look like (a new sale, or one entered for a van salesman). */
    private function saleRules(int $storeId): array
    {
        return [
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('store_id', $storeId)],
            'channel' => ['sometimes', Rule::in(Sale::CHANNELS)],
            'note' => ['nullable', 'string', 'max:500'],
            'client_ref' => ['nullable', 'string', 'max:64'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.unit_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'lines.*.unit_price' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'lines.*.mix_layout_id' => ['nullable', 'integer', 'required_with:lines.*.mix_group'], 'lines.*.mix_group' => ['nullable', 'string', 'max:20'],
            // Kobo off the whole purchase, on top of anything taken off a single product.
            'discount' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'payments' => ['sometimes', 'array', 'max:5'],
            'empties_returned' => ['sometimes', 'array', 'max:20'],
            'empties_returned.*.container_type_id' => ['required', 'integer'],
            'empties_returned.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'payments.*.method' => ['required', Rule::in(SalePayment::METHODS)],
            'payments.*.amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'payments.*.reference' => ['nullable', 'string', 'max:80'], 'payments.*.pos_terminal_id' => ['nullable', 'integer'],
            'payments.*.transfer_to' => ['nullable', Rule::in(['pos', 'account'])], 'payments.*.account_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * Items left off a sale, added afterwards (accountants and cashiers). Stock comes from the sale's warehouse or van;
     * what is not paid now is owed by the customer.
     */
    public function addLines(Request $request, int $id): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $rules = $this->saleRules($storeId);
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
            ...array_filter($rules, fn ($k) => str_starts_with($k, 'lines') || str_starts_with($k, 'payments'), ARRAY_FILTER_USE_KEY),
        ]);
        $this->visible()->findOrFail($id);
        $this->service->addLines($id, $data, $request->user());

        return response()->json($this->load($id));
    }

    /** Products and prices for adding to a sale: from the sale's own warehouse (a van's stock, with the van salesman's machine). */
    public function catalogueFor(int $id, \App\Modules\Sales\Services\PosCatalogue $catalogue): JsonResponse
    {
        $sale = $this->visible()->findOrFail($id);
        $warehouse = Warehouse::withoutGlobalScopes()->findOrFail($sale->warehouse_id);

        return response()->json($catalogue->build($warehouse, $warehouse->isVan() ? $warehouse->assigned_user_id : null));
    }

    /** Van salesmen out on the road now, for entering a sale one of them forgot. */
    public function vanTrips(): JsonResponse
    {
        $trips = \App\Modules\FieldSales\Models\Trip::with(['rep:id,name', 'van:id,name'])->where('status', 'open')->orderByDesc('opened_at')->get();

        return response()->json(['data' => $trips->map(fn ($t) => ['id' => $t->id, 'number' => $t->number, 'opened_at' => $t->opened_at, 'rep' => $t->rep, 'van' => $t->van])->values()]);
    }

    public function tripCatalogue(int $tripId, \App\Modules\Sales\Services\PosCatalogue $catalogue): JsonResponse
    {
        $trip = \App\Modules\FieldSales\Models\Trip::where('status', 'open')->findOrFail($tripId);

        return response()->json($catalogue->build(Warehouse::withoutGlobalScopes()->findOrFail($trip->van_warehouse_id), $trip->rep_id));
    }

    /**
     * A sale the van salesman made but forgot to enter, recorded for him at the depot before he is checked in. It is his
     * sale on his trip: the stock comes off his van and cash he took counts in what he must hand in.
     */
    public function storeForTrip(Request $request, int $tripId): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $data = $request->validate($this->saleRules($storeId));
        $trip = \App\Modules\FieldSales\Models\Trip::findOrFail($tripId);
        abort_unless($trip->isOpen(), 422, 'This van has already been checked in. Correct its stock with an adjustment instead.');
        $rep = \App\Models\User::withoutGlobalScopes()->findOrFail($trip->rep_id);

        $sale = $this->service->create([...$data, 'warehouse_id' => $trip->van_warehouse_id, 'channel' => $data['channel'] ?? 'delivery'], $request->user(), ['as' => $rep]);

        return response()->json(Sale::with([...self::WITH, 'lines.product:id,name,sku,size_label', 'lines.unit:id,name', 'payments'])->findOrFail($sale->id), 201);
    }

    private function load(int $id): Sale
    {
        return $this->visible(reading: true)->with([
            ...self::WITH, 'lines.product:id,name,sku,size_label', 'lines.unit:id,name',
            'payments.receiver:id,name', 'payments.terminal:id,name', 'payments.account:id,code,name', 'returns:id,sale_id,number,returned_at,total,applied_to_balance,refunded,exchange_credit,refund_method,settled,credit_status,credit_number', 'returns.lines:id,sale_return_id,sale_line_id,quantity,line_total',
        ])->findOrFail($id);
    }

    /**
     * Van salesmen work from their own sales: their sales list, and anything they can change, is what they sold.
     *
     * Reading a customer's receipt is the exception. A salesman standing in front of a customer has to be able to
     * show what that customer bought and print the receipt again, whoever served them. A receipt belongs to the
     * customer it was made out to, so that is where the exception stops: a walk-in sale another salesman rang up
     * stays his own, and the branch the viewer belongs to applies throughout, so none of this leaves their depot.
     */
    /**
     * Agree to the credit on a sale, or turn it down.
     *
     * The goods are already gone and the books are already posted, so this records the depot's decision rather
     * than moving anything. Turning one down marks it and says why; voiding the sale, if it comes to that, is a
     * separate deliberate act so nobody reverses stock by accident while reviewing a list.
     */
    public function decideCredit(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $sale = $this->visible(reading: true)->findOrFail($id);

        abort_if($sale->status === 'void', 422, 'That sale has been voided.');
        abort_if($sale->approval_status !== 'pending', 422, 'That sale is not waiting for a decision.');

        $sale->forceFill([
            'approval_status' => $data['decision'],
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'approval_note' => $data['note'] ?? null,
        ])->save();

        return response()->json($this->load($sale->id));
    }

    private function visible(bool $reading = false): Builder
    {
        $user = request()->user();
        if (! Warehouse::vanOf($user->id)) {
            return Sale::query();
        }

        return Sale::query()->where(fn ($q) => $reading
            ? $q->where('created_by', $user->id)->orWhereNotNull('customer_id')
            : $q->where('created_by', $user->id));
    }

    private function filtered(Request $request, bool $withStatus = true): Builder
    {
        // Asking for one customer's orders is reading their history, so a van salesman sees all of it.
        return $this->visible(reading: (bool) $request->query('customer_id'))
            ->when($withStatus && $request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('payment_status'), fn ($q, $v) => $q->where('payment_status', $v)->where('status', 'completed'))
            // So the people who sign off on credit can pull up just what is waiting for them.
            ->when($request->query('approval_status'), fn ($q, $v) => $q->where('approval_status', $v)->where('status', 'completed'))
            ->when($request->query('customer_id'), fn ($q, $v) => $q->where('customer_id', $v))
            // One member of staff: the sales they made (a van salesman's sales entered for him count as his).
            ->when($request->query('created_by'), fn ($q, $v) => $q->where('created_by', $v))
            ->when($request->query('warehouse_id'), fn ($q, $v) => $q->where('warehouse_id', $v))
            ->when($request->query('branch_id'), fn ($q, $v) => $q->where('branch_id', $v))
            ->when($request->query('channel'), fn ($q, $v) => $q->where('channel', $v))
            ->when($request->query('from'), fn ($q, $v) => $q->where('sold_at', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->where('sold_at', '<=', $v.' 23:59:59'))
            ->when($request->query('search'), fn ($q, $s) => $q->where(
                fn ($w) => $w->where('number', 'like', "%{$s}%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%"))
            ));
    }
}
