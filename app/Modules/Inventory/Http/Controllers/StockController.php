<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Inventory\Models\ReorderLevel;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Organization\Models\Warehouse;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StockController extends Controller
{
    public function __construct(private AccessScope $access)
    {
    }

    /** One row per warehouse and product, with the saleable / damaged / expired split. */
    public function onHand(Request $request): JsonResponse
    {
        $paginator = StockBalance::query()
            ->selectRaw("stock_balances.warehouse_id, stock_balances.product_id,
                SUM(CASE WHEN stock_balances.status = 'saleable' THEN stock_balances.quantity ELSE 0 END) AS saleable,
                SUM(CASE WHEN stock_balances.status = 'damaged' THEN stock_balances.quantity ELSE 0 END) AS damaged,
                SUM(CASE WHEN stock_balances.status = 'expired' THEN stock_balances.quantity ELSE 0 END) AS expired,
                SUM(stock_balances.quantity) AS total")
            ->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->groupBy('stock_balances.warehouse_id', 'stock_balances.product_id', 'products.name')
            ->orderBy('products.name')
            ->when($request->query('warehouse_id'), fn ($q, $v) => $q->where('stock_balances.warehouse_id', $v))
            // One product (the stock shown beside a line on the adjustment / transfer forms).
            ->when($request->query('product_id'), fn ($q, $v) => $q->where('stock_balances.product_id', $v))
            ->when($request->query('category_id'), fn ($q, $v) => $q->where('products.category_id', $v))
            ->when($request->query('search'), fn ($q, $s) => $q->where(
                fn ($w) => $w->where('products.name', 'like', "%{$s}%")->orWhere('products.sku', 'like', "%{$s}%")
            ))
            ->when(! $request->boolean('include_zero'), fn ($q) => $q->havingRaw('SUM(stock_balances.quantity) <> 0'))
            ->paginate(min((int) $request->query('per_page', 25), 100));

        $rows = $paginator->getCollection();
        $products = Product::with(['category:id,name', 'baseUnit:id,name'])->whereIn('id', $rows->pluck('product_id'))->get()->keyBy('id');
        $warehouses = Warehouse::whereIn('id', $rows->pluck('warehouse_id'))->get(['id', 'name'])->keyBy('id');
        $packs = $this->largestPacks($rows->pluck('product_id')->all());
        $allPacks = $this->allPacks($rows->pluck('product_id')->all());
        $regular = \App\Support\Qty::regularIds($rows->pluck('product_id')->all());
        $levels = ReorderLevel::whereIn('product_id', $rows->pluck('product_id'))->get()->keyBy(fn ($r) => "{$r->warehouse_id}:{$r->product_id}");

        $paginator->setCollection($rows->map(function ($r) use ($products, $warehouses, $packs, $allPacks, $levels, $regular) {
            $p = $products[$r->product_id];
            $level = $levels["{$r->warehouse_id}:{$r->product_id}"]->min_quantity ?? null;

            return [
                'warehouse' => $warehouses[$r->warehouse_id],
                'product' => [
                    'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'size_label' => $p->size_label,
                    'category' => $p->category?->name, 'base_unit' => isset($regular[$p->id]) ? null : $p->baseUnit?->name, 'pack' => $packs[$p->id] ?? null, 'packs' => $allPacks[$p->id] ?? [],
                ],
                'saleable' => (int) $r->saleable, 'damaged' => (int) $r->damaged, 'expired' => (int) $r->expired, 'total' => (int) $r->total,
                'reorder_level' => $level,
                'is_low' => $level !== null && (int) $r->saleable < $level,
            ];
        }));

        return response()->json($paginator);
    }

    /**
     * What to buy. For every product with a reorder level: stock now, how fast it has been selling from that warehouse over the
     * last 30 days, how many days it will last, and how much to order to get back above the level with `cover` days of selling on top.
     * Listed when stock is under the level or will run out within `within` days.
     */
    public function reorderSuggestions(Request $request): JsonResponse
    {
        $data = $request->validate(['cover' => ['nullable', 'integer', 'min:1', 'max:120'], 'within' => ['nullable', 'integer', 'min:1', 'max:60']]);
        $cover = (int) ($data['cover'] ?? 14);
        $within = (int) ($data['within'] ?? 7);
        $storeId = $this->access->requireStoreId();
        $since = now()->subDays(30)->startOfDay();

        $levels = ReorderLevel::query()->with(['product:id,name,sku,is_active', 'warehouse:id,name'])->get()->filter(fn ($l) => $l->product?->is_active);
        $stock = StockBalance::query()->where('status', 'saleable')->groupBy('warehouse_id', 'product_id')->selectRaw('warehouse_id, product_id, SUM(quantity) AS qty')->get()
            ->keyBy(fn ($r) => "{$r->warehouse_id}:{$r->product_id}");

        $sold = DB::table('sale_lines as l')->join('sales as s', 's.id', '=', 'l.sale_id')
            ->where('s.store_id', $storeId)->where('s.status', 'completed')->where('s.sold_at', '>=', $since)->where('s.client_ref', 'not like', 'import:%')
            ->groupBy('s.warehouse_id', 'l.product_id')->selectRaw('s.warehouse_id, l.product_id, SUM(l.quantity * l.factor) AS qty')->get()
            ->keyBy(fn ($r) => "{$r->warehouse_id}:{$r->product_id}");

        $packs = $this->largestPacks($levels->pluck('product_id')->unique()->all());
        // So quantities read "20 Larges", never pieces.
        $allPacks = $this->allPacks($levels->pluck('product_id')->unique()->all());
        $reorderRegular = \App\Support\Qty::regularIds($levels->pluck('product_id')->unique()->all());
        $bases = ProductUnit::with('unit:id,name')->whereIn('product_id', $levels->pluck('product_id')->unique())->where('is_base', true)->get()->mapWithKeys(fn ($u) => [$u->product_id => isset($reorderRegular[$u->product_id]) ? null : $u->unit?->name]);

        $rows = $levels->map(function ($l) use ($stock, $sold, $packs, $allPacks, $bases, $cover) {
            $key = "{$l->warehouse_id}:{$l->product_id}";
            $onHand = (int) ($stock[$key]->qty ?? 0);
            $daily = round(((float) ($sold[$key]->qty ?? 0)) / 30, 2);
            $need = max((int) ceil($l->min_quantity + $daily * $cover - $onHand), 0);
            $pack = $packs[$l->product_id] ?? null;

            return [
                'product' => $l->product, 'base_unit' => $bases[$l->product_id] ?? null, 'packs' => $allPacks[$l->product_id] ?? [], 'warehouse' => $l->warehouse, 'saleable' => $onHand, 'min_quantity' => $l->min_quantity,
                'daily' => $daily, 'days_left' => $daily > 0 ? round($onHand / $daily, 1) : null, 'below_level' => $onHand < $l->min_quantity,
                'suggested' => $need, 'pack' => $pack, 'suggested_packs' => $pack ? (int) ceil($need / max($pack['factor'], 1)) : null,
            ];
        })->filter(fn ($r) => $r['below_level'] || ($r['days_left'] !== null && $r['days_left'] <= $within))
            ->sortBy(fn ($r) => $r['days_left'] ?? 9999)->values();

        return response()->json(['cover' => $cover, 'within' => $within, 'data' => $rows]);
    }

    /** Reorder levels that saleable stock has fallen below, including products with no stock at all. */
    public function lowStock(): JsonResponse
    {
        $saleable = StockBalance::query()->selectRaw('COALESCE(SUM(stock_balances.quantity), 0)')
            ->whereColumn('stock_balances.warehouse_id', 'reorder_levels.warehouse_id')
            ->whereColumn('stock_balances.product_id', 'reorder_levels.product_id')
            ->where('stock_balances.status', 'saleable');

        $rows = ReorderLevel::query()
            ->select('reorder_levels.*')->addSelect(['saleable' => $saleable])
            ->with(['product:id,name,sku', 'warehouse:id,name'])
            ->get()
            ->filter(fn ($r) => (int) $r->saleable < $r->min_quantity)->values();

        // So the figures read "20 Larges", never pieces.
        $ids = $rows->pluck('product_id')->unique()->all();
        $packs = $this->largestPacks($ids);
        $allPacks = $this->allPacks($ids);
        $regular = \App\Support\Qty::regularIds($ids);
        $bases = ProductUnit::with('unit:id,name')->whereIn('product_id', $ids)->where('is_base', true)->get()->mapWithKeys(fn ($u) => [$u->product_id => isset($regular[$u->product_id]) ? null : $u->unit?->name]);

        $rows = $rows->map(fn ($r) => [
            'warehouse' => $r->warehouse,
            'product' => [...($r->product?->only(['id', 'name', 'sku']) ?? []), 'base_unit' => $bases[$r->product_id] ?? null, 'pack' => $packs[$r->product_id] ?? null, 'packs' => $allPacks[$r->product_id] ?? []],
            'saleable' => (int) $r->saleable, 'min_quantity' => $r->min_quantity,
            'shortfall' => $r->min_quantity - (int) $r->saleable,
        ])->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * One product on the Stock on hand page: what is where (saleable, damaged, expired), every delivery of it (supply
     * history: when, which receipt, from which supplier, how much and at what cost), and its latest stock movements.
     */
    public function product(Request $request, int $id): JsonResponse
    {
        $product = Product::with(['category:id,name', 'baseUnit:id,name'])->findOrFail($id);
        $regular = \App\Support\Qty::regularIds([$product->id]);

        $where = StockBalance::query()->where('product_id', $product->id)->with('warehouse:id,name')->get()->groupBy('warehouse_id')->map(fn ($g) => [
            'warehouse' => $g->first()->warehouse?->name, 'saleable' => (int) $g->where('status', 'saleable')->sum('quantity'),
            'damaged' => (int) $g->where('status', 'damaged')->sum('quantity'), 'expired' => (int) $g->where('status', 'expired')->sum('quantity'),
        ])->filter(fn ($r) => $r['saleable'] || $r['damaged'] || $r['expired'])->values();

        // Receipts this person may see (branch rules apply through the model), posted or reversed.
        $receipts = \App\Modules\Procurement\Models\GoodsReceipt::query()->whereIn('status', ['posted', 'reversed'])
            ->whereIn('id', DB::table('goods_receipt_lines')->where('product_id', $product->id)->select('goods_receipt_id'))
            ->with(['supplier:id,name', 'warehouse:id,name'])->orderByDesc('received_on')->orderByDesc('id')->limit(200)->get()->keyBy('id');
        $lines = DB::table('goods_receipt_lines as l')->leftJoin('units as u', 'u.id', '=', 'l.unit_id')
            ->where('l.product_id', $product->id)->whereIn('l.goods_receipt_id', $receipts->keys())
            ->get(['l.id', 'l.goods_receipt_id', 'l.factor', 'l.delivered', 'l.accepted', 'l.damaged', 'l.rejected', 'l.unit_cost', 'u.name as unit']);
        $showCost = (bool) $request->user()?->can('goods-receipts.view');

        $supply = $lines->map(function ($l) use ($receipts, $showCost) {
            $r = $receipts[$l->goods_receipt_id];

            return [
                'receipt_id' => $r->id, 'number' => $r->number, 'received_on' => $r->received_on?->toDateString(), 'status' => $r->status,
                'supplier' => $r->supplier?->name, 'supplier_reference' => $r->supplier_reference, 'warehouse' => $r->warehouse?->name,
                'unit' => \App\Support\Qty::isPiece($l->unit) ? null : $l->unit, 'factor' => (int) $l->factor,
                'delivered' => (int) $l->delivered, 'accepted' => (int) $l->accepted, 'damaged' => (int) $l->damaged, 'rejected' => (int) $l->rejected,
                // In the hidden count, so the page can write it the same way as stock ("20 Full crates").
                'accepted_base' => (int) $l->accepted * (int) $l->factor,
                'unit_cost' => $showCost ? (float) $l->unit_cost : null, 'value' => $showCost ? round($l->accepted * (float) $l->unit_cost, 2) : null,
            ];
        })->sortByDesc(fn ($x) => $x['received_on'].sprintf('%010d', $x['receipt_id']))->values();
        $posted = $supply->where('status', 'posted');

        $moves = StockMovement::query()->where('product_id', $product->id)->with(['warehouse:id,name', 'user:id,name'])
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(25)->get()->map(fn ($m) => [
                'id' => $m->id, 'at' => $m->occurred_at?->toIso8601String(), 'type' => $m->movement_type, 'status' => $m->status, 'quantity' => (int) $m->quantity,
                'reference' => $m->reference, 'warehouse' => $m->warehouse?->name, 'user' => $m->user?->name,
            ]);

        return response()->json([
            'product' => [
                'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku, 'size_label' => $product->size_label, 'category' => $product->category?->name,
                'base_unit' => isset($regular[$product->id]) ? null : $product->baseUnit?->name,
                'pack' => $this->largestPacks([$product->id])[$product->id] ?? null, 'packs' => $this->allPacks([$product->id])[$product->id] ?? [],
            ],
            'where' => $where,
            'supply' => $supply,
            'supply_summary' => [
                'deliveries' => $posted->count(), 'received_base' => (int) $posted->sum('accepted_base'),
                'value' => $showCost ? round((float) $posted->sum('value'), 2) : null,
                'last_received_on' => $posted->max('received_on'), 'suppliers' => $posted->pluck('supplier')->filter()->unique()->values(),
            ],
            'movements' => $moves,
        ]);
    }

    public function movements(Request $request): JsonResponse
    {
        $rows = StockMovement::query()
            ->with(['product:id,name,sku', 'warehouse:id,name', 'user:id,name'])
            ->when($request->query('warehouse_id'), fn ($q, $v) => $q->where('warehouse_id', $v))
            ->when($request->query('product_id'), fn ($q, $v) => $q->where('product_id', $v))
            ->when($request->query('movement_type'), fn ($q, $v) => $q->where('movement_type', $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('from'), fn ($q, $v) => $q->where('occurred_at', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->where('occurred_at', '<=', $v.' 23:59:59'))
            ->when($request->query('search'), fn ($q, $s) => $q->where(
                fn ($w) => $w->where('reference', 'like', "%{$s}%")
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"))
            ))
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        // So quantities read "10 Crates", never pieces. Whole variations, unless that would hide part of the movement.
        $products = \App\Modules\Catalogue\Models\Product::withoutGlobalScopes()->with('units.unit')
            ->whereIn('id', $rows->getCollection()->pluck('product_id')->unique()->all())->get()->keyBy('id');
        $rows->setCollection($rows->getCollection()->map(function ($m) use ($products) {
            $row = $m->toArray();
            $p = $products[$m->product_id] ?? null;
            $row['quantity_text'] = $p ? \App\Support\Qty::exact($p, abs((int) $m->quantity)) : number_format(abs((int) $m->quantity));

            return $row;
        }));

        return response()->json($rows);
    }

    /** Set (or clear, with null/0) the saleable-stock level that triggers a low-stock alert. */
    public function setReorderLevel(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('store_id', $storeId)],
            'min_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        $warehouse = Warehouse::findOrFail($data['warehouse_id']); // scoped: 404 outside your access
        $keys = ['warehouse_id' => $warehouse->id, 'product_id' => $data['product_id']];

        if (! $data['min_quantity']) {
            ReorderLevel::where($keys)->get()->each->delete();

            return response()->json(['min_quantity' => null]);
        }

        $level = ReorderLevel::updateOrCreate($keys, [
            'store_id' => $warehouse->store_id, 'branch_id' => $warehouse->branch_id, 'min_quantity' => $data['min_quantity'],
        ]);

        return response()->json($level);
    }

    /** Largest active pack per product, for showing "5 crates 3 bottles" instead of 63. */
    private function largestPacks(array $productIds): array
    {
        $regular = \App\Support\Qty::regularIds($productIds);

        return ProductUnit::query()
            ->whereIn('product_id', $productIds)->where('is_active', true)->where('is_base', false)
            ->with('unit:id,name')->get()
            ->groupBy('product_id')
            ->map(fn ($units) => $units->sortByDesc('factor')->first())
            ->map(fn ($u) => \App\Support\Qty::pack(['name' => $u->unit->name, 'factor' => $u->factor], isset($regular[$u->product_id])))
            ->all();
    }

    /** Every active variation bigger than one bottle/can, biggest first, so stock can read "2 crates + 1 half pack + 3 bottles". */
    private function allPacks(array $productIds): array
    {
        $regular = \App\Support\Qty::regularIds($productIds);

        return ProductUnit::query()
            ->whereIn('product_id', $productIds)->where('is_active', true)->where('is_base', false)
            ->with('unit:id,name')->get()
            ->groupBy('product_id')
            ->map(fn ($units) => $units->sortByDesc('factor')->map(fn ($u) => \App\Support\Qty::pack(['name' => $u->unit->name, 'factor' => $u->factor], isset($regular[$u->product_id])))->values()->all())
            ->all();
    }
}
