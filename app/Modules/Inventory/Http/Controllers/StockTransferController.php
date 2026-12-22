<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Services\InventoryPosting;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Services\DocumentNumber;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Inventory\Support\StockStatus;
use App\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\FieldSales\Services\TripService;
use App\Modules\Organization\Models\Warehouse;
use App\Support\Packaging;
use App\Support\Tenancy\AccessScope;
use App\Support\Tenancy\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** A transfer posts immediately: stock leaves one warehouse and arrives in the other in a single transaction. */
class StockTransferController extends Controller
{
    use Packaging;

    /**
     * Both warehouses are named whatever branch is picked. A transfer crosses branches by its nature, so the branch
     * filter must not hide the end it came from: it would read "undefined -> JEJE".
     */
    /** @return array<string, \Closure|string> */
    private static function withEnds(): array
    {
        $open = fn ($q) => $q->withoutGlobalScope(BranchScope::class)->select('id', 'name', 'branch_id');

        return ['fromWarehouse' => $open, 'toWarehouse' => $open, 'creator:id,name'];
    }

    public function __construct(private AccessScope $access, private StockService $stock, private InventoryPosting $posting)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = StockTransfer::query()
            ->with(self::withEnds())->withCount('lines')
            ->when($this->access->branchId(), fn ($q, $b) => $q->where(
                fn ($w) => $w->where('from_branch_id', $b)->orWhere('to_branch_id', $b)
            ))
            ->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json($rows);
    }

    /** Where stock can be sent: every active warehouse of the business, each branch's included (vans are loaded through trips). */
    public function destinations(): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $names = DB::table('branches')->where('store_id', $storeId)->pluck('name', 'id');

        return response()->json(['data' => $this->destinationQuery($storeId)->orderBy('branch_id')->orderBy('name')->get(['id', 'name', 'branch_id', 'type'])
            ->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'branch_id' => $w->branch_id, 'branch' => $names[$w->branch_id] ?? null])]);
    }

    private function destinationQuery(int $storeId)
    {
        return Warehouse::withoutGlobalScopes()->where('store_id', $storeId)->where('is_active', true)->whereNull('deleted_at')->where('type', '<>', 'van');
    }

    public function show(int $id): JsonResponse
    {
        $transfer = $this->visible()->with([...self::withEnds(), 'lines.product:id,name,sku'])->findOrFail($id);

        // Lines are stored in pieces. Send the variations with them so the screen can write "30 Crates", not "720".
        $ids = $transfer->lines->pluck('product_id')->unique()->all();
        $packs = $this->packsOf($ids);
        $bases = $this->baseUnitsOf($ids);
        $transfer->lines->each(function ($l) use ($packs, $bases) {
            $l->setAttribute('base_unit', $bases[$l->product_id] ?? null);
            $l->setAttribute('packs', $packs[$l->product_id] ?? []);
        });

        return response()->json($transfer);
    }

    /**
     * Put everything on a transfer straight onto a van salesman, in one go.
     *
     * The depot's stock reaches the other branch on a van: the store keeper sends it from the main warehouse, the
     * driver carries it over, and the branch then has to load the same goods onto that same driver line by line.
     * This does the whole transfer at once, so nobody ticks off twenty products to get back where they started.
     */
    public function loadVan(Request $request, int $id): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $data = $request->validate([
            'rep_id' => ['required', 'integer'],
            'vehicle_id' => ['nullable', 'integer', Rule::exists('vehicles', 'id')->where('store_id', $storeId)],
            'pos_terminal_id' => ['nullable', 'integer', Rule::exists('pos_terminals', 'id')->where('store_id', $storeId)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $transfer = $this->visible()->with('lines')->findOrFail($id);

        abort_if($transfer->van_loaded_at !== null, 422,
            'This transfer has already gone onto a van. Load anything else from the warehouse itself.');

        $rep = User::query()->visibleToActor()->findOrFail($data['rep_id']);
        $to = Warehouse::findOrFail($transfer->to_warehouse_id);

        // Transfer lines are kept in pieces with no variation, so each goes out in the product's own base unit:
        // the same goods, written the way the product is counted.
        $bases = Product::whereIn('id', $transfer->lines->pluck('product_id')->unique())->pluck('base_unit_id', 'id');
        $lines = $transfer->lines
            ->filter(fn ($l) => (int) $l->quantity > 0 && ($bases[$l->product_id] ?? null) !== null)
            ->map(fn ($l) => ['product_id' => (int) $l->product_id, 'unit_id' => (int) $bases[$l->product_id], 'quantity' => (int) $l->quantity])
            ->values()->all();

        abort_if($lines === [], 422, 'There is nothing on this transfer to load.');

        $trip = app(TripService::class)->issue($rep, $to, $lines, $data['note'] ?? "From transfer {$transfer->number}",
            $request->user(), $data['vehicle_id'] ?? null, $data['pos_terminal_id'] ?? null);

        $transfer->forceFill(['van_trip_id' => $trip->id, 'van_loaded_at' => now()])->save();

        return response()->json(app(TripService::class)->report($trip), 201);
    }

    public function store(Request $request, DocumentNumber $numbers): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $data = $request->validate([
            'from_warehouse_id' => ['required', 'integer'],
            'to_warehouse_id' => ['required', 'integer', 'different:from_warehouse_id'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('store_id', $storeId)],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        // Stock leaves a warehouse the person works in (scoped), and may go to any warehouse of the business, including
        // another branch's: the receiving branch sees the transfer on its own list.
        $from = Warehouse::findOrFail($data['from_warehouse_id']);
        $to = Warehouse::findOr($data['to_warehouse_id'], fn () => $this->destinationQuery($storeId)->find($data['to_warehouse_id']))
            ?? throw ValidationException::withMessages(['to_warehouse_id' => 'Choose a warehouse of this business to send the stock to.']);

        if (! $from->is_active || ! $to->is_active) {
            throw ValidationException::withMessages(['to_warehouse_id' => 'Both warehouses must be active.']);
        }

        $transfer = DB::transaction(function () use ($data, $from, $to, $numbers, $request) {
            $transfer = StockTransfer::create([
                'store_id' => $from->store_id, 'number' => $numbers->next($from->store_id, 'TRF'),
                'from_branch_id' => $from->branch_id, 'to_branch_id' => $to->branch_id,
                'from_warehouse_id' => $from->id, 'to_warehouse_id' => $to->id,
                'note' => $data['note'] ?? null, 'created_by' => $request->user()->id, 'posted_at' => now(),
            ]);

            foreach ($data['lines'] as $line) {
                $transfer->lines()->create(['store_id' => $from->store_id, 'product_id' => $line['product_id'], 'quantity' => $line['quantity']]);

                $meta = ['source' => $transfer, 'reference' => $transfer->number, 'note' => $transfer->note];

                $this->stock->move($from, $line['product_id'], StockStatus::SALEABLE, -$line['quantity'], 'transfer_out',
                    [...$meta, 'idempotency_key' => "trf:{$transfer->id}:{$line['product_id']}:out"]);
                // Arriving in another branch's warehouse is a write into that branch: allowed here, for the receiving side only.
                $in = fn () => $this->stock->move($to, $line['product_id'], StockStatus::SALEABLE, $line['quantity'], 'transfer_in',
                    [...$meta, 'idempotency_key' => "trf:{$transfer->id}:{$line['product_id']}:in", 'user_id' => $request->user()->id]);
                $to->branch_id === $from->branch_id ? $in() : $this->access->withoutScope($in);
            }

            $post = fn () => $this->posting->transfer($transfer->load('lines'), $from, $to, $request->user());
            $to->branch_id === $from->branch_id ? $post() : $this->access->withoutScope($post);

            return $transfer;
        });

        return response()->json($transfer->load(self::withEnds()), 201);
    }

    private function visible()
    {
        return StockTransfer::query()->when($this->access->branchId(), fn ($q, $b) => $q->where(
            fn ($w) => $w->where('from_branch_id', $b)->orWhere('to_branch_id', $b)
        ));
    }
}
