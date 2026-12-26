<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Services\InventoryPosting;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Services\DocumentNumber;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Inventory\Support\Approvals;
use App\Modules\Inventory\Support\StockStatus;
use App\Modules\Organization\Models\Warehouse;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockAdjustmentController extends Controller
{
    private const WITH = ['warehouse:id,name', 'creator:id,name', 'approver:id,name'];

    public function __construct(private AccessScope $access, private StockService $stock, private InventoryPosting $posting)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = StockAdjustment::query()
            ->with(self::WITH)->withCount('lines')
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('warehouse_id'), fn ($q, $v) => $q->where('warehouse_id', $v))
            ->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json($rows);
    }

    /**
     * One adjustment. Each line carries its quantity in whole variations ("8 Packs", never 192), and while it waits for
     * approval, what the warehouse holds of what it takes out, so the approver sees a short line before approving.
     */
    public function show(int $id): JsonResponse
    {
        $adjustment = StockAdjustment::with([...self::WITH, 'lines.product:id,name,sku,kind'])->findOrFail($id);
        $data = $adjustment->toArray();
        $short = $adjustment->status === 'pending' ? collect($this->shortages($adjustment))->keyBy(fn ($s) => "{$s['product_id']}:{$s['status']}") : collect();
        foreach ($adjustment->lines as $i => $line) {
            $product = $line->product;
            $data['lines'][$i]['quantity_text'] = $product ? \App\Support\Qty::text($product, abs((int) $line->quantity)) : (string) abs((int) $line->quantity);
            $s = $short["{$line->product_id}:{$line->status}"] ?? null;
            $data['lines'][$i]['short'] = $s ? ['have' => $s['have_text'], 'need' => $s['need_text']] : null;
        }
        // Who can sign it off (anyone with approval rights but the person who asked), so they know whom to ask.
        $data['approvers'] = $adjustment->status === 'pending' ? self::approvers($adjustment->store_id, $adjustment->created_by) : [];

        return response()->json($data);
    }

    public function store(Request $request, DocumentNumber $numbers): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in(array_keys(StockAdjustment::REASONS))],
            'reason' => ['required', 'string'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('store_id', $storeId)],
            'lines.*.status' => ['required', Rule::in(StockStatus::ALL)],
            'lines.*.to_status' => ['nullable', Rule::in(StockStatus::ALL)],
            'lines.*.quantity' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'],
            // Cost per base unit (naira) for stock being added. Required for opening balances.
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            // Expiry tracking: stock being added says which batch it is; stock being removed may name the exact batch.
            'lines.*.batch_no' => ['nullable', 'string', 'max:40'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.stock_batch_id' => ['nullable', 'integer', Rule::exists('stock_batches', 'id')->where('store_id', $storeId)],
        ]);

        $warehouse = Warehouse::findOrFail($data['warehouse_id']);
        $this->assertLinesMakeSense($data);

        // The same request arriving twice is the same adjustment, not two of them. A slow line and an impatient
        // second click were raising two identical write-offs a minute apart, and somebody then had to notice and
        // reject one — and if they did not, the stock came off twice.
        if ($again = $this->sameAgain($data, $warehouse, (int) $request->user()->id)) {
            return response()->json($again->load(self::WITH), 200);
        }

        $adjustment = DB::transaction(function () use ($data, $warehouse, $numbers, $request) {
            $adjustment = StockAdjustment::create([
                'store_id' => $warehouse->store_id, 'branch_id' => $warehouse->branch_id, 'warehouse_id' => $warehouse->id,
                'number' => $numbers->next($warehouse->store_id, 'ADJ'),
                'kind' => $data['kind'], 'reason' => $data['reason'], 'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['lines'] as $line) {
                $adjustment->lines()->create([
                    'store_id' => $warehouse->store_id, 'product_id' => $line['product_id'], 'status' => $line['status'],
                    'to_status' => $line['to_status'] ?? null, 'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'] ?? null, 'batch_no' => $line['batch_no'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null, 'stock_batch_id' => $line['stock_batch_id'] ?? null,
                ]);
            }

            return $adjustment;
        });

        return response()->json($adjustment->load(self::WITH), 201);
    }

    /**
     * The adjustment this request has already raised, if it is the same one coming round again.
     *
     * Same person, same warehouse, same reason and the very same lines, still waiting to be approved and raised
     * moments ago: that is a resend, not a second decision. Anything that has already been approved or rejected is
     * left alone, so a genuine repeat of a write-off that was dealt with still goes through as its own document.
     */
    private function sameAgain(array $data, Warehouse $warehouse, int $userId): ?StockAdjustment
    {
        $shape = fn ($lines) => collect($lines)->map(fn ($l) => implode('|', [
            (int) $l['product_id'], (string) $l['status'], (string) ($l['to_status'] ?? ''), (int) $l['quantity'],
            (string) ($l['batch_no'] ?? ''), (string) ($l['expiry_date'] ?? ''), (int) ($l['stock_batch_id'] ?? 0),
        ]))->sort()->values()->all();

        $mine = $shape($data['lines']);

        return StockAdjustment::with('lines')
            ->where('warehouse_id', $warehouse->id)
            ->where('created_by', $userId)
            ->where('status', 'pending')
            ->where('kind', $data['kind'])
            ->where('reason', $data['reason'])
            ->where('created_at', '>=', now()->subMinutes(2))
            ->latest('id')->limit(5)->get()
            ->first(fn (StockAdjustment $a) => $shape($a->lines->map(fn ($l) => [
                'product_id' => $l->product_id, 'status' => $l->status, 'to_status' => $l->to_status,
                'quantity' => $l->quantity, 'batch_no' => $l->batch_no,
                'expiry_date' => $l->expiry_date?->format('Y-m-d'), 'stock_batch_id' => $l->stock_batch_id,
            ])->all()) === $mine);
    }

    /** Posts the ledger movements. All or nothing: if any line lacks stock, nothing is posted. */
    public function approve(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();

        // Every short line at once, by name, rather than the ledger stopping at the first one.
        $pending = StockAdjustment::with('lines.product')->findOrFail($id);
        if ($pending->status === 'pending' && ($short = $this->shortages($pending))) {
            $where = Warehouse::find($pending->warehouse_id)?->name ?? 'this warehouse';

            return response()->json([
                'message' => "Not enough stock in {$where} to approve this. "
                    .collect($short)->map(fn ($s) => "{$s['product']}: {$s['have_text']} {$s['status']} on the system, this needs {$s['need_text']}")->implode('. ')
                    .'. Count the stock or reject this request so it can be sent again with the right quantities.',
                'code' => 'not_enough_stock',
                'shortages' => collect($short)->map(fn ($s) => collect($s)->only(['product_id', 'product', 'status', 'have', 'need', 'have_text', 'need_text']))->values(),
            ], 422);
        }

        DB::transaction(function () use ($id, $actor) {
            $adjustment = StockAdjustment::with('lines')->lockForUpdate()->findOrFail($id);

            abort_unless($adjustment->status === 'pending', 422, 'This adjustment has already been decided.');
            Approvals::assertCanDecide($actor, $adjustment->created_by);

            $warehouse = Warehouse::findOrFail($adjustment->warehouse_id);
            $type = $adjustment->reason === 'opening_balance' ? 'opening' : $adjustment->kind;

            foreach ($adjustment->lines as $line) {
                $meta = fn (string $part) => [
                    'source' => $adjustment, 'reference' => $adjustment->number, 'note' => $adjustment->note,
                    'idempotency_key' => "adj:{$adjustment->id}:{$line->id}:{$part}", 'user_id' => $actor->id,
                ];

                $out = $line->stock_batch_id ? ['batches' => [['batch_id' => $line->stock_batch_id]]] : [];
                $in = $line->expiry_date ? ['batches' => [['batch_no' => $line->batch_no, 'expiry_date' => $line->expiry_date, 'quantity' => abs($line->quantity)]]] : [];

                if ($adjustment->kind === 'reclassify') {
                    $this->stock->move($warehouse, $line->product_id, $line->status, -$line->quantity, $type, [...$meta('out'), ...$out]);
                    $this->stock->move($warehouse, $line->product_id, $line->to_status, $line->quantity, $type, $meta('in'));
                } else {
                    $this->stock->move($warehouse, $line->product_id, $line->status, $line->quantity, $type, [...$meta('move'), ...($line->quantity < 0 ? $out : $in)]);
                }
            }

            $this->posting->adjustment($adjustment, $actor);

            $adjustment->update(['status' => 'approved', 'approved_by' => $actor->id, 'decided_at' => now()]);
        });

        return $this->show($id);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['decision_note' => ['required', 'string', 'max:255']]);

        DB::transaction(function () use ($id, $request, $data) {
            $adjustment = StockAdjustment::lockForUpdate()->findOrFail($id);

            abort_unless($adjustment->status === 'pending', 422, 'This adjustment has already been decided.');

            $adjustment->update([
                'status' => 'rejected', 'approved_by' => $request->user()->id,
                'decided_at' => now(), 'decision_note' => $data['decision_note'],
            ]);
        });

        return $this->show($id);
    }

    /** Names of the active users of a business who may approve stock requests, leaving out the one who asked. */
    public static function approvers(int $storeId, ?int $except): array
    {
        $ids = DB::table('model_has_roles as mr')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'mr.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.name', 'inventory.approve')->where('mr.store_id', $storeId)
            ->where('mr.model_type', (new \App\Models\User)->getMorphClass())
            ->pluck('mr.model_id')->unique();

        return \App\Models\User::query()->withoutGlobalScopes()->whereIn('id', $ids)->where('is_active', true)
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('users', 'archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->when($except, fn ($q) => $q->where('id', '<>', $except))->orderBy('name')->pluck('name')->all();
    }

    /**
     * Lines that take out more than the warehouse holds, per product and status (several lines of one product added up).
     *
     * @return list<array{product_id:int, product:string, status:string, have:int, need:int, have_text:string, need_text:string}>
     */
    private function shortages(StockAdjustment $adjustment): array
    {
        $need = [];
        foreach ($adjustment->lines as $line) {
            $out = $adjustment->kind === 'reclassify' ? (int) $line->quantity : max(0, -(int) $line->quantity);
            if ($out > 0) {
                $key = "{$line->product_id}:{$line->status}";
                $need[$key] = ['line' => $line, 'need' => ($need[$key]['need'] ?? 0) + $out];
            }
        }

        $short = [];
        foreach ($need as $n) {
            $line = $n['line'];
            $have = (int) DB::table('stock_balances')->where(['warehouse_id' => $adjustment->warehouse_id, 'product_id' => $line->product_id, 'status' => $line->status])->sum('quantity');
            if ($have >= $n['need']) {
                continue;
            }
            $product = $line->product ?? \App\Modules\Catalogue\Models\Product::withoutGlobalScopes()->find($line->product_id);
            $short[] = [
                'product_id' => (int) $line->product_id, 'product' => $product?->name ?? 'A product', 'status' => $line->status,
                'have' => $have, 'need' => $n['need'],
                'have_text' => $product ? \App\Support\Qty::text($product, max(0, $have)) : (string) $have,
                'need_text' => $product ? \App\Support\Qty::text($product, $n['need']) : (string) $n['need'],
            ];
        }

        return $short;
    }

    private function assertLinesMakeSense(array $data): void
    {
        $rule = StockAdjustment::REASONS[$data['kind']][$data['reason']] ?? null;

        if ($rule === null) {
            throw ValidationException::withMessages(['reason' => 'That reason does not apply to this kind of adjustment.']);
        }

        // One product may be on several lines (e.g. 44 Full crates on one, 1 Half crate on another): each line is booked on its own.
        foreach ($data['lines'] as $i => $line) {
            if (! empty($line['stock_batch_id']) && $line['status'] === StockStatus::SALEABLE && $line['quantity'] > 0 && $data['kind'] !== 'reclassify') {
                throw ValidationException::withMessages(["lines.$i.stock_batch_id" => 'A batch can only be named when removing stock.']);
            }

            if ($data['kind'] === 'reclassify') {
                if (empty($line['to_status']) || $line['to_status'] === $line['status'] || $line['quantity'] < 1) {
                    throw ValidationException::withMessages(["lines.$i.to_status" => 'Choose a different status to move stock to, with a positive quantity.']);
                }
            } elseif (! empty($line['to_status'])) {
                throw ValidationException::withMessages(["lines.$i.to_status" => 'Only reclassifications move stock between statuses.']);
            } elseif (($rule === 'positive' && $line['quantity'] < 0) || ($rule === 'negative' && $line['quantity'] > 0)) {
                throw ValidationException::withMessages(["lines.$i.quantity" => 'This reason '.($rule === 'positive' ? 'adds' : 'removes').' stock, so the quantity must be '.($rule === 'positive' ? 'positive' : 'negative').'.']);
            }
        }
    }
}
