<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\PriceList;
use App\Modules\Catalogue\Models\ProductPrice;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Catalogue\Models\Unit;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use Carbon\Carbon;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    /** Bundles' contents are loaded only once their table exists (code uploaded before migrating must not break the page). */
    private static function with(): array
    {
        $with = \Illuminate\Support\Facades\Schema::hasTable('product_bundle_items')
            ? [...self::WITH, 'bundleItems.product:id,name,sku,base_unit_id', 'bundleItems.product.units.unit:id,name', 'bundleItems.unit:id,name']
            : self::WITH;

        return \Illuminate\Support\Facades\Schema::hasColumn('products', 'variation_type_id') ? [...$with, 'variationType:id,name'] : $with;
    }

    private const WITH = [
        'category:id,name', 'rebateCategory:id,name', 'baseUnit:id,name,abbreviation', 'units.unit:id,name,abbreviation',
    ];

    public function __construct(private AccessScope $access)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = Product::query()
            ->with(self::with())
            ->when($request->query('category_id'), fn ($q, $v) => $q->where('category_id', $v))
            ->when($request->query('rebate_category_id'), fn ($q, $v) => $q->where('rebate_category_id', $v))
            ->when($request->query('packaging'), fn ($q, $v) => $q->where('packaging', $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('is_active', $v === 'active'))
            // Archived products are off the list (and every picker that uses it); ?archived=1 lists only them.
            ->when(self::canArchive(), fn ($q) => $request->boolean('archived') ? $q->whereNotNull('archived_at') : $q->whereNull('archived_at'))
            ->when($request->query('search'), fn ($q, $s) => $q->where(
                fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")->orWhere('brand', 'like', "%{$s}%")
            ))
            ->orderBy('name')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        // What is on the shelf now (saleable, in bottles/cans) across the warehouses this person can see.
        $stock = StockBalance::query()->where('status', 'saleable')->whereIn('product_id', $rows->pluck('id'))
            ->selectRaw('product_id, SUM(quantity) AS qty')->groupBy('product_id')->pluck('qty', 'product_id');
        $bundleIds = $rows->getCollection()->filter(fn ($p) => $p->is_bundle)->pluck('id');
        $made = [];
        if ($bundleIds->isNotEmpty()) {
            // A bundle's "in stock" is how many can be made from its products (counted across the warehouses in view).
            $parts = DB::table('product_bundle_items')->whereIn('bundle_id', $bundleIds)->pluck('product_id')->unique();
            $partStock = StockBalance::query()->where('status', 'saleable')->whereIn('product_id', $parts)
                ->selectRaw('product_id, SUM(quantity) AS qty')->groupBy('product_id')->pluck('qty', 'product_id')->map(fn ($v) => (int) $v)->all();
            $made = app(\App\Modules\Catalogue\Services\BundleStock::class)->available($bundleIds, $partStock);
        }
        $rows->getCollection()->each(fn ($p) => $p->setAttribute('stock_units', $p->is_bundle ? ($made[$p->id] ?? 0) : (int) ($stock[$p->id] ?? 0)));

        // Each way it is sold, with its price in the standard list (naira), for the Price column.
        $default = PriceList::where('is_default', true)->value('id');
        $priced = $default ? ProductPrice::where('price_list_id', $default)->whereIn('product_unit_id', $rows->getCollection()->flatMap(fn ($p) => $p->units->pluck('id')))->pluck('price', 'product_unit_id') : collect();
        $rows->getCollection()->each(fn ($p) => $p->units->each(fn ($u) => $u->setAttribute('price', isset($priced[$u->id]) ? (float) $priced[$u->id] : null)));
        // Cost prices, only for people who may see prices (never van salesmen or cashiers).
        ProductUnit::showCosts($rows->getCollection()->flatMap(fn ($p) => $p->units), $request->user());

        // Products with a Group option: how many groups can be made from what is in stock.
        $groups = $rows->getCollection()->filter(fn ($p) => ! $p->is_bundle && $p->sells_group)
            ->mapWithKeys(fn ($p) => [$p->id => $p->units->firstWhere('is_group', true)?->unit_id])->filter();
        if ($groups->isNotEmpty()) {
            $parts = DB::table('product_bundle_items')->whereIn('bundle_id', $groups->keys())->pluck('product_id')->unique();
            $partStock = StockBalance::query()->where('status', 'saleable')->whereIn('product_id', $parts)
                ->selectRaw('product_id, SUM(quantity) AS qty')->groupBy('product_id')->pluck('qty', 'product_id')->map(fn ($v) => (int) $v)->all();
            $can = app(\App\Modules\Catalogue\Services\BundleStock::class)->available($groups->keys(), $partStock, $groups->all());
            $rows->getCollection()->each(fn ($p) => $groups->has($p->id) ? $p->setAttribute('group_stock', $can[$p->id] ?? 0) : null);
        }

        return response()->json($rows);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $product = Product::with(self::with())->findOrFail($id);
        ProductUnit::showCosts($product->units, $request->user());

        return response()->json($product);
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $this->resolveVariationNames($request, $storeId);
        $data = $request->validate($this->rules($storeId));
        $this->applyKind($data);
        $canCost = (bool) $request->user()?->can('pricing.view');

        $product = DB::transaction(function () use ($data, $storeId, $canCost) {
            $product = Product::create([
                // Sent by the product form; an older caller that does not send them gets what it describes.
                'sells_single' => true, 'sells_variations' => ! empty($data['units']), 'sells_group' => false,
                ...collect($data)->except(['units', 'barcode', 'bundle_items', 'base_quantity', 'group_name', 'prices', 'count_in_singles'])->all(),
                ...(($data['is_bundle'] ?? false) ? ['sells_single' => false, 'sells_variations' => false, 'sells_group' => true] : []),
                'store_id' => $storeId,
            ]);
            $this->syncUnits($product, $data['barcode'] ?? null, ($data['is_bundle'] ?? false) ? [] : ($data['units'] ?? []), $data['base_quantity'] ?? null);

            if ($data['is_bundle'] ?? false) {
                $this->syncBundle($product, $data['bundle_items'] ?? []);
            } else {
                $this->syncGroup($product, $data);
            }
            $this->sellRegularInPack($product);
            $this->assertSellsSomething($product->fresh());
            $this->syncPrices($product, $data['prices'] ?? [], $canCost);

            return $product;
        });

        return response()->json($product->load(self::with()), 201);
    }

    /**
     * A product can only be deleted if nothing ever referenced it (no stock, sales, orders...). Products with history
     * are refused, because the database keeps every reference; switch those off with "Product is active" instead.
     */
    /** Off the Products page and no longer sold; every sale and stock record stays. Restore brings it back. */
    public function archive(Request $request, int $id): JsonResponse
    {
        abort_unless(self::canArchive(), 422, 'Run the latest database update (php artisan migrate) first.');
        $product = Product::findOrFail($id);
        $product->forceFill(['archived_at' => now(), 'archived_by' => $request->user()->id, 'is_active' => false])->save();

        return response()->json($product);
    }

    public function restore(int $id): JsonResponse
    {
        abort_unless(self::canArchive(), 422, 'Run the latest database update (php artisan migrate) first.');
        $product = Product::findOrFail($id);
        $product->forceFill(['archived_at' => null, 'archived_by' => null, 'is_active' => true])->save();

        return response()->json($product);
    }

    private static function canArchive(): bool
    {
        static $has = null;

        return $has ??= \Illuminate\Support\Facades\Schema::hasColumn('products', 'archived_at');
    }

    public function destroy(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        if (\Illuminate\Support\Facades\Schema::hasTable('product_bundle_items')) {
            $in = DB::table('product_bundle_items as i')->join('products as b', 'b.id', '=', 'i.bundle_id')->where('i.product_id', $product->id)->value('b.name');
            abort_if($in, 422, "This product is inside the bundle \"{$in}\". Take it out of the bundle first.");
        }

        try {
            DB::transaction(function () use ($product) {
                if (\Illuminate\Support\Facades\Schema::hasTable('product_bundle_items')) {
                    DB::table('product_bundle_items')->where('bundle_id', $product->id)->delete();
                }

                foreach ($product->units()->get() as $unit) {
                    $unit->prices()->delete();
                }
                $product->units()->delete();
                $product->delete();
            });
        } catch (\Illuminate\Database\QueryException) {
            // The app offers to archive it instead.
            return response()->json([
                'message' => 'This product has stock, sales or purchase history, so it cannot be deleted. Archive it instead: it leaves the Products page and is no longer sold, and its history is kept.',
                'code' => 'has_history',
            ], 422);
        }

        if ($product->image_path) {
            Storage::disk('local')->delete($product->image_path);
        }

        return response()->json(['deleted' => true]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $this->resolveVariationNames($request, $product->store_id);
        $data = $request->validate($this->rules($product->store_id, $product));
        $this->applyKind($data);

        // The base unit is only a label on the smallest variation (stock is counted in it either way), so it can be corrected
        // at any time: everything already recorded in it is relabelled with it.
        $newBase = isset($data['base_unit_id']) ? (int) $data['base_unit_id'] : null;
        unset($data['base_unit_id'], $data['is_bundle']); // a product cannot turn into a bundle or back once made

        $canCost = (bool) $request->user()?->can('pricing.view');
        DB::transaction(function () use ($product, &$data, &$newBase, $canCost) {
            // Variations of any sizes: move the product to counting in single items first (its stock and history are
            // converted so nothing changes in value). Its old smallest variation stays, as a variation of that many items.
            if (($data['count_in_singles'] ?? false) && $newBase !== null && $newBase !== (int) $product->base_unit_id) {
                $oldBase = ProductUnit::where('product_id', $product->id)->where('is_base', true)->first();
                $sent = collect($data['units'] ?? [])->first(fn ($u) => (int) $u['unit_id'] === (int) $product->base_unit_id);
                $size = (int) ($sent['quantity'] ?? 0) ?: (int) ($oldBase?->quantity ?: 0);
                if ($size < 1) {
                    if ($this->hasHistory($product->id)) {
                        throw ValidationException::withMessages(['units' => 'Enter how many single items are in '.($oldBase?->unit?->name ?? 'each variation').'.']);
                    }
                    $size = 1;
                }
                app(\App\Modules\Catalogue\Services\CountInSingles::class)->apply($product, $size, $newBase);
                $product->refresh();
            }

            if ($newBase !== null && $newBase !== (int) $product->base_unit_id) {
                // Stock is counted in the smallest variation. Swapping it for one of a different size would change what
                // every stock number means, so it is only allowed before the product has any stock or sales.
                $oldBase = ProductUnit::where('product_id', $product->id)->where('is_base', true)->first();
                $oldQty = (int) ($oldBase?->quantity ?: 1);
                $newQty = (int) ($data['base_quantity'] ?? 1);
                if ($newQty !== $oldQty && $this->hasHistory($product->id)) {
                    // Its stock and sales are counted in the old smallest variation (e.g. Can). Rather than refuse, that one stays
                    // the counting unit and every variation chosen now is added on top of it, sized in it (a Pack of 6 = 6 Cans).
                    // Untick Regular to stop the old one being sold on its own.
                    $old = $oldBase?->unit?->name ?? 'its smallest variation';
                    $rows = [['unit_id' => $newBase, 'quantity' => $newQty, 'barcode' => $data['barcode'] ?? null],
                        ...array_map(fn ($u) => ['unit_id' => (int) $u['unit_id'], 'quantity' => (int) ($u['quantity'] ?? $u['factor'] * $newQty), 'barcode' => $u['barcode'] ?? null], $data['units'] ?? [])];
                    $units = [];
                    foreach ($rows as $r) {
                        if ((int) $r['unit_id'] === (int) $product->base_unit_id || $r['quantity'] === $oldQty) {
                            continue; // the same size as the counting unit: nothing to add
                        }
                        if ($r['quantity'] < $oldQty || $r['quantity'] % $oldQty !== 0) {
                            // Not a whole number of the counting unit (e.g. Six bottles when stock is counted in Four
                            // bottles): count in single items instead, so any sizes work. Stock and history are converted.
                            $single = \App\Modules\Catalogue\Services\UnitNames::find($product->store_id, 'Pcs');
                            app(\App\Modules\Catalogue\Services\CountInSingles::class)->apply($product, $oldQty, $single);
                            $product->refresh();
                            $data['units'] = array_values(array_map(fn ($x) => ['unit_id' => (int) $x['unit_id'], 'factor' => (int) $x['quantity'], 'quantity' => (int) $x['quantity'], 'barcode' => $x['barcode']],
                                array_filter($rows, fn ($x) => (int) $x['quantity'] > 0 && (int) $x['unit_id'] !== $single)));
                            $data['base_quantity'] = 1;
                            $data['barcode'] = null;
                            $data['sells_single'] = false;
                            $units = null;
                            break;
                        }
                        $units[] = ['unit_id' => $r['unit_id'], 'factor' => intdiv($r['quantity'], $oldQty), 'quantity' => $r['quantity'], 'barcode' => $r['barcode']];
                    }
                    if ($units !== null) {
                    $data['units'] = $units;
                    $data['base_quantity'] = $oldQty;
                    $data['barcode'] = $oldBase?->barcode;
                    // The old counting unit was not chosen this time, so it is no longer sold on its own (it stays only to count stock).
                    $chosen = collect($rows)->contains(fn ($r) => (int) $r['unit_id'] === (int) $product->base_unit_id);
                    if (! $chosen && ($data['sells_variations'] ?? $product->sells_variations)) {
                        $data['sells_single'] = false;
                    }
                    }
                } elseif (ProductUnit::where('product_id', $product->id)->where('unit_id', $newBase)->where('is_base', false)->exists()) {
                    // The smallest variation was removed and the next one up (already a variation) becomes the smallest.
                    // Nothing is counted in the old one yet, so the old one is simply retired.
                    ProductUnit::where('product_id', $product->id)->where('is_base', true)->update(['is_base' => false, 'is_active' => false]);
                    ProductUnit::where('product_id', $product->id)->where('unit_id', $newBase)->update(['is_base' => true, 'factor' => 1]);
                    $product->update(['base_unit_id' => $newBase]);
                } else {
                    $this->relabelBase($product, $newBase);
                }
            }

            if ($product->is_bundle) {
                // An older bundle product has no stock of its own: it is only ever sold as its bundle.
                unset($data['sells_single'], $data['sells_variations'], $data['sells_group']);
            }
            $product->update(collect($data)->except(['units', 'barcode', 'bundle_items', 'base_quantity', 'group_name', 'prices', 'count_in_singles'])->all());

            if ($product->is_bundle && array_key_exists('bundle_items', $data)) {
                $this->syncBundle($product, $data['bundle_items']);
            }

            // Only touch units when the caller sent the list; an omitted key must never deactivate packs.
            if (array_key_exists('units', $data) && ! $product->is_bundle) {
                $this->syncUnits($product, $data['barcode'] ?? null, $data['units'], $data['base_quantity'] ?? null);
            }

            if (! $product->is_bundle && (array_key_exists('sells_group', $data) || array_key_exists('bundle_items', $data) || array_key_exists('units', $data))) {
                $this->syncGroup($product->fresh(), $data);
            }
            $this->sellRegularInPack($product);
            $this->assertSellsSomething($product->fresh());
            $this->syncPrices($product, $data['prices'] ?? [], $canCost);
        });

        return response()->json($product->fresh(self::with()));
    }

    /**
     * Variations are typed by name on the product form ("Crate", "Half pack"), so there is no separate Units list to maintain.
     * A name that does not exist yet becomes a unit here; one that does is reused.
     */
    private function resolveVariationNames(Request $request, int $storeId): void
    {
        $find = fn (string $name): int => \App\Modules\Catalogue\Services\UnitNames::find($storeId, $name);

        if ($request->filled('base_unit_name') && ! $request->filled('base_unit_id')) {
            $request->merge(['base_unit_id' => $find((string) $request->input('base_unit_name'))]);
        }

        if (is_array($request->input('units'))) {
            $units = $request->input('units');

            foreach ($units as $i => $u) {
                if (empty($u['unit_id']) && ! empty($u['name'])) {
                    $units[$i]['unit_id'] = $find((string) $u['name']);
                }
            }

            $request->merge(['units' => $units]);
        }
    }

    /**
     * One product's story: stock now, what came in and went out in a period, and every movement with the balance after it.
     * Balance after is for saleable stock; damaged and expired movements are shown but do not move it.
     */
    /**
     * One ledger across every product (newest first): what moved, when, by whom, and the balance before and after.
     * The balance is per product, warehouse and condition (saleable / damaged / expired), so each line reads on its own.
     * `all=1` returns up to 10,000 rows without paging, for export.
     */
    public function ledger(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'warehouse_id' => ['nullable', 'integer'], 'product_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string', 'max:24'], 'status' => ['nullable', 'in:saleable,damaged,expired'], 'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'], 'all' => ['nullable', 'boolean'],
        ]);

        // The running balance is worked out over everything the person can see, before any date or search filter narrows the rows.
        $inner = StockMovement::query()
            ->when($data['product_id'] ?? null, fn ($q, $v) => $q->where('product_id', $v))
            ->when($data['warehouse_id'] ?? null, fn ($q, $v) => $q->where('warehouse_id', $v))
            ->selectRaw('stock_movements.id, stock_movements.product_id, stock_movements.warehouse_id, stock_movements.user_id, stock_movements.quantity, stock_movements.status, stock_movements.movement_type, stock_movements.source_type, stock_movements.source_id, stock_movements.reference, stock_movements.note, stock_movements.occurred_at, SUM(stock_movements.quantity) OVER (PARTITION BY stock_movements.product_id, stock_movements.warehouse_id, stock_movements.status ORDER BY stock_movements.occurred_at, stock_movements.id) AS qty_after');

        $outer = DB::query()->fromSub($inner, 'm')
            ->when($data['from'] ?? null, fn ($q, $v) => $q->where('m.occurred_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($data['to'] ?? null, fn ($q, $v) => $q->where('m.occurred_at', '<=', Carbon::parse($v)->endOfDay()))
            ->when($data['type'] ?? null, fn ($q, $v) => $q->where('m.movement_type', $v))
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('m.status', $v))
            ->when($data['q'] ?? null, function ($q, $v) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $v).'%';
                $q->where(fn ($w) => $w->whereIn('m.product_id', Product::query()->where(fn ($p) => $p->where('name', 'like', $like)->orWhere('sku', 'like', $like))->select('id'))
                    ->orWhere('m.reference', 'like', $like));
            })
            ->orderByDesc('m.occurred_at')->orderByDesc('m.id');

        $paged = ($data['all'] ?? false) ? null : $outer->paginate(25);
        $rows = $paged ? collect($paged->items()) : $outer->limit(10000)->get();

        $products = Product::query()->with(['baseUnit:id,name', 'units.unit:id,name'])->whereIn('id', $rows->pluck('product_id')->unique())->get()->keyBy('id');
        $warehouses = \App\Modules\Organization\Models\Warehouse::query()->whereIn('id', $rows->pluck('warehouse_id')->unique())->pluck('name', 'id');
        $users = \App\Models\User::query()->whereIn('id', $rows->pluck('user_id')->filter()->unique())->pluck('name', 'id');

        $items = $rows->map(function ($m) use ($products, $warehouses, $users) {
            $p = $products[$m->product_id] ?? null;

            return [
                'id' => $m->id, 'at' => Carbon::parse($m->occurred_at)->toIso8601String(), 'type' => $m->movement_type, 'status' => $m->status,
                'quantity' => (int) $m->quantity, 'before' => (int) $m->qty_after - (int) $m->quantity, 'after' => (int) $m->qty_after,
                'reference' => $m->reference, 'note' => $m->note, 'warehouse' => $warehouses[$m->warehouse_id] ?? null, 'user' => $users[$m->user_id] ?? null,
                'source_type' => $m->source_type ? class_basename($m->source_type) : null, 'source_id' => $m->source_id,
                'product' => $p ? [
                    'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'base_unit' => $p->kind === 'regular' ? null : $p->baseUnit?->name,
                    // A Regular product counted in real singles (bottles) is a plain count of them; only one counted in hidden pieces is shown in its pack.
                    'packs' => $p->kind === 'regular' && ! \App\Support\Qty::isPiece($p->baseUnit?->name) ? [] : $p->units->where('is_active', true)->where('is_base', false)->where('is_group', false)->filter(fn ($u) => $u->unit)->map(fn ($u) => \App\Support\Qty::pack(['name' => $u->unit->name, 'factor' => $u->factor], $p->kind === 'regular'))->values(),
                ] : null,
            ];
        })->values();

        if ($paged) {
            return response()->json(['data' => $items, 'current_page' => $paged->currentPage(), 'last_page' => $paged->lastPage(), 'total' => $paged->total(), 'per_page' => 25]);
        }

        return response()->json(['data' => $items, 'total' => $items->count(), 'truncated' => $items->count() >= 10000]);
    }

    public function history(Request $request, int $id): JsonResponse
    {
        $product = Product::with(self::with())->findOrFail($id);
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'warehouse_id' => ['nullable', 'integer'], 'type' => ['nullable', 'string', 'max:24'],
        ]);

        $from = isset($data['from']) ? Carbon::parse($data['from'])->startOfDay() : now()->subDays(29)->startOfDay();
        $to = isset($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $wh = $data['warehouse_id'] ?? null;

        $scope = fn () => StockMovement::query()->where('product_id', $product->id)->when($wh, fn ($q) => $q->where('warehouse_id', $wh));

        $opening = (int) $scope()->where('status', 'saleable')->where('occurred_at', '<', $from)->sum('quantity');
        $rows = $scope()->with(['warehouse:id,name', 'user:id,name'])->whereBetween('occurred_at', [$from, $to])->orderBy('occurred_at')->orderBy('id')->limit(2000)->get();

        $running = $opening;
        $out = $rows->map(function ($m) use (&$running) {
            if ($m->status === 'saleable') { $running += $m->quantity; }

            return [
                'id' => $m->id, 'at' => $m->occurred_at->toIso8601String(), 'type' => $m->movement_type, 'status' => $m->status, 'quantity' => $m->quantity,
                'balance' => $m->status === 'saleable' ? $running : null, 'reference' => $m->reference, 'note' => $m->note,
                'warehouse' => $m->warehouse?->name, 'user' => $m->user?->name, 'source_type' => $m->source_type ? class_basename($m->source_type) : null, 'source_id' => $m->source_id,
            ];
        });

        $typeCounts = $out->groupBy('type')->map(fn ($g, $t) => ['type' => $t, 'in' => (int) $g->where('quantity', '>', 0)->sum('quantity'), 'out' => (int) -$g->where('quantity', '<', 0)->sum('quantity'), 'count' => $g->count()])->values();

        $byWarehouse = StockBalance::query()->where('product_id', $product->id)->with('warehouse:id,name')->get()->groupBy('warehouse_id')->map(fn ($g) => [
            'warehouse' => $g->first()->warehouse?->name, 'saleable' => (int) $g->where('status', 'saleable')->sum('quantity'),
            'damaged' => (int) $g->where('status', 'damaged')->sum('quantity'), 'expired' => (int) $g->where('status', 'expired')->sum('quantity'),
        ])->values();

        $filtered = isset($data['type']) ? $out->where('type', $data['type'])->values() : $out;

        return response()->json([
            'product' => $product,
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'stock_now' => (int) $byWarehouse->sum('saleable'),
            'by_warehouse' => $byWarehouse,
            'opening' => $opening, 'closing' => $running,
            'received' => (int) $out->where('quantity', '>', 0)->where('status', 'saleable')->sum('quantity'),
            'issued' => (int) -$out->where('quantity', '<', 0)->where('status', 'saleable')->sum('quantity'),
            'by_type' => $typeCounts,
            'truncated' => $rows->count() >= 2000,
            'movements' => $filtered->reverse()->values(),
        ]);
    }

    /** Renames what the smallest variation is called, in place, so prices and past documents keep pointing at it. */
    private function relabelBase(Product $product, int $newUnitId): void
    {
        $old = (int) $product->base_unit_id;

        abort_if(
            ProductUnit::where('product_id', $product->id)->where('unit_id', $newUnitId)->where('is_base', false)->exists(),
            422,
            'That name is already used by one of the bigger variations of this product. Rename or remove that one first.',
        );

        ProductUnit::where('product_id', $product->id)->where('unit_id', $old)->where('is_base', true)->update(['unit_id' => $newUnitId]);
        $product->update(['base_unit_id' => $newUnitId]);

        foreach (['sale_lines', 'sale_return_lines', 'purchase_order_lines', 'goods_receipt_lines', 'proforma_lines', 'sales_targets', 'stock_transfer_lines', 'trip_lines', 'rebate_lines'] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table) && \Illuminate\Support\Facades\Schema::hasColumn($table, 'unit_id') && \Illuminate\Support\Facades\Schema::hasColumn($table, 'product_id')) {
                DB::table($table)->where('product_id', $product->id)->where('unit_id', $old)->update(['unit_id' => $newUnitId]);
            }
        }
    }

    /** Changes what many products are counted in at once, e.g. every PET product to "Plastic bottle". */
    public function bulkUnit(Request $request): JsonResponse
    {
        $data = $request->validate(['product_ids' => ['required', 'array', 'min:1', 'max:500'], 'product_ids.*' => ['integer'], 'base_unit_name' => ['required', 'string', 'max:50']]);
        $storeId = $this->access->requireStoreId();
        $unitId = \App\Modules\Catalogue\Services\UnitNames::find($storeId, $data['base_unit_name']);

        $changed = 0;
        $skipped = [];

        foreach (Product::whereIn('id', $data['product_ids'])->get() as $product) {
            if ((int) $product->base_unit_id === $unitId) {
                continue;
            }

            try {
                DB::transaction(fn () => $this->relabelBase($product, $unitId));
                $changed++;
            } catch (\Illuminate\Http\Exceptions\HttpResponseException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $skipped[] = ['id' => $product->id, 'name' => $product->name, 'reason' => $e->getMessage()];
            }
        }

        return response()->json(['changed' => $changed, 'skipped' => $skipped]);
    }

    /** True once anything has been counted, sold or bought in this product's unit. */
    private function hasHistory(int $productId): bool
    {
        foreach (['stock_movements', 'stock_balances', 'sale_lines', 'purchase_order_lines', 'goods_receipt_lines', 'stock_adjustment_lines', 'trip_lines'] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table) && DB::table($table)->where('product_id', $productId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The base unit always exists with factor 1. Other units are upserted; anything left out is
     * deactivated rather than deleted, so old prices and (later) transactions keep their references.
     */
    /** The quantities as typed on the form are kept (for display) when the column exists. */
    private function syncUnits(Product $product, ?string $baseBarcode, array $units, ?int $baseQty = null): void
    {
        $hasQty = \Illuminate\Support\Facades\Schema::hasColumn('product_units', 'quantity');
        $this->assertUnitsValid($product, $baseBarcode, $units);

        $keep = [$product->base_unit_id];

        ProductUnit::updateOrCreate(
            ['product_id' => $product->id, 'unit_id' => $product->base_unit_id],
            ['store_id' => $product->store_id, 'factor' => 1, 'barcode' => $baseBarcode, 'is_base' => true, 'is_active' => true, ...($hasQty ? ['quantity' => $baseQty] : [])],
        );

        foreach ($units as $u) {
            $keep[] = (int) $u['unit_id'];

            ProductUnit::updateOrCreate(
                ['product_id' => $product->id, 'unit_id' => $u['unit_id']],
                ['store_id' => $product->store_id, 'factor' => $u['factor'], 'barcode' => $u['barcode'] ?? null, 'is_base' => false, 'is_active' => true, ...($hasQty ? ['quantity' => $u['quantity'] ?? null] : [])],
            );
        }

        ProductUnit::where('product_id', $product->id)->whereNotIn('unit_id', $keep)
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('product_units', 'is_group'), fn ($q) => $q->where('is_group', false))
            ->update(['is_active' => false]);
    }

    /**
     * The product's Group option: a "sold as" choice of its own (named e.g. "Group" or "Party pack") whose sale takes stock
     * from each product inside it. Switching Group off keeps what is in it, ready for switching it back on.
     */
    private function syncGroup(Product $product, array $data): void
    {
        $on = (bool) ($data['sells_group'] ?? $product->sells_group);
        $current = ProductUnit::where('product_id', $product->id)->where('is_group', true)->first();

        if (! $on) {
            ProductUnit::where('product_id', $product->id)->where('is_group', true)->update(['is_active' => false]);

            return;
        }

        $name = trim((string) ($data['group_name'] ?? '')) ?: ($current?->unit?->name ?? 'Group');
        $unitId = \App\Modules\Catalogue\Services\UnitNames::find($product->store_id, $name);

        $clash = ProductUnit::where('product_id', $product->id)->where('unit_id', $unitId)->where('is_group', false)->where('is_active', true)->exists();
        if ($clash) {
            throw ValidationException::withMessages(['group_name' => "{$name} is already one of this product's variations. Give the group another name, e.g. {$name} mix."]);
        }

        // Only one group option per product: any older one (another name) is switched off.
        ProductUnit::where('product_id', $product->id)->where('is_group', true)->where('unit_id', '!=', $unitId)->update(['is_active' => false]);
        ProductUnit::updateOrCreate(
            ['product_id' => $product->id, 'unit_id' => $unitId],
            ['store_id' => $product->store_id, 'factor' => 1, 'barcode' => null, 'is_base' => false, 'is_group' => true, 'is_active' => true],
        );

        if (array_key_exists('bundle_items', $data)) {
            $this->syncBundle($product, $data['bundle_items'] ?? [], true);
        } elseif (! DB::table('product_bundle_items')->where('bundle_id', $product->id)->exists()) {
            throw ValidationException::withMessages(['bundle_items' => 'Add the products that go in the group.']);
        }
    }

    /**
     * Prices typed on the product form go into the standard (default) price list, one per way the product is sold.
     * An empty price leaves what is there. Every change is recorded (Price history), like changes made on the Price lists page.
     * Each row may also carry the cost price of that way it is sold (saved on the variation itself, also in Price history);
     * only people who may see prices can set it.
     */
    private function syncPrices(Product $product, array $prices, bool $costs = false): void
    {
        if ($prices === []) {
            return;
        }
        $list = PriceList::where('is_default', true)->first()
            ?? PriceList::create(['store_id' => $product->store_id, 'name' => 'Standard', 'type' => 'standard', 'priority' => 0, 'is_default' => true, 'is_active' => true]);

        foreach ($prices as $i => $row) {
            $hasPrice = isset($row['price']) && $row['price'] !== '' && $row['price'] !== null;
            $hasCost = $costs && isset($row['cost']) && $row['cost'] !== '' && $row['cost'] !== null;
            if (! $hasPrice && ! $hasCost) {
                continue;
            }
            $unitId = \App\Modules\Catalogue\Services\UnitNames::find($product->store_id, $row['name']);
            $pu = ProductUnit::where('product_id', $product->id)->where('unit_id', $unitId)->where('is_active', true)->first()
                ?? throw ValidationException::withMessages(["prices.$i.".($hasPrice ? 'price' : 'cost') => "{$product->name} is not sold as {$row['name']}."]);
            // A Regular product counted in pieces is priced on the pack it is really sold in.
            if ($pu->is_base && ! $product->fresh()->sells_single) {
                $pu = ProductUnit::where('product_id', $product->id)->where('is_base', false)->where('is_group', false)->where('is_active', true)->orderByDesc('factor')->first() ?? $pu;
            }

            if ($hasCost && ($pu->cost_price === null || (float) $pu->cost_price !== (float) $row['cost'])) {
                $pu->update(['cost_price' => $row['cost']]);
            }
            if (! $hasPrice) {
                continue;
            }

            $existing = ProductPrice::where('price_list_id', $list->id)->where('product_unit_id', $pu->id)->first();
            if (! $existing) {
                ProductPrice::create(['store_id' => $product->store_id, 'price_list_id' => $list->id, 'product_unit_id' => $pu->id, 'price' => $row['price']]);
            } elseif ((float) $existing->price !== (float) $row['price']) {
                $existing->update(['price' => $row['price']]);
            }
        }
    }

    /**
     * Price history: every selling price set or changed (on the product form or the Price lists page), and every cost price
     * set or changed on the product form, newest first, with who did it. Read from the audit trail kept for prices.
     * Cost price changes are left out for people who may not see prices.
     */
    public function priceHistory(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $type = (new ProductPrice)->getMorphClass();
        $unitType = (new ProductUnit)->getMorphClass();
        $costs = (bool) $request->user()?->can('pricing.view') && \Illuminate\Support\Facades\Schema::hasColumn('product_units', 'cost_price');

        $logs = DB::table('audit_logs')->where('audit_logs.store_id', $storeId)
            ->where(fn ($w) => $w->where('audit_logs.auditable_type', $type)
                ->when($costs, fn ($o) => $o->orWhere(fn ($c) => $c->where('audit_logs.auditable_type', $unitType)->where('audit_logs.new_values', 'like', '%"cost_price"%'))))
            ->leftJoin('product_prices as pp', fn ($j) => $j->on('pp.id', '=', 'audit_logs.auditable_id')->where('audit_logs.auditable_type', '=', $type))
            ->leftJoin('product_units as pu', fn ($j) => $j->where(fn ($w) => $w->where('audit_logs.auditable_type', '=', $unitType)->whereColumn('pu.id', 'audit_logs.auditable_id'))
                ->orWhereColumn('pu.id', 'pp.product_unit_id'))
            ->when($request->query('product_id'), fn ($q, $v) => $q->where('pu.product_id', $v))
            ->when($request->query('search'), fn ($q, $v) => $q->whereIn('pu.product_id', Product::where('name', 'like', "%{$v}%")->orWhere('sku', 'like', "%{$v}%")->select('id')))
            ->when(in_array($request->query('type'), ['selling', 'cost'], true), fn ($q) => $q->where('audit_logs.auditable_type', $request->query('type') === 'cost' ? $unitType : $type))
            ->orderByDesc('audit_logs.id')
            ->select('audit_logs.id', 'audit_logs.event', 'audit_logs.auditable_type', 'audit_logs.auditable_id', 'audit_logs.old_values', 'audit_logs.new_values', 'audit_logs.user_id', 'audit_logs.created_at', 'pp.product_unit_id', 'pp.price_list_id')
            ->paginate(50);

        $rows = collect($logs->items());
        $decoded = $rows->map(function ($r) use ($unitType) {
            $old = json_decode((string) $r->old_values, true) ?: [];
            $new = json_decode((string) $r->new_values, true) ?: [];
            $isCost = $r->auditable_type === $unitType;

            return ['r' => $r, 'old' => $old, 'new' => $new, 'cost' => $isCost,
                'unit' => $isCost ? (int) $r->auditable_id : (int) ($r->product_unit_id ?? $new['product_unit_id'] ?? $old['product_unit_id'] ?? 0),
                'list' => $isCost ? 0 : (int) ($r->price_list_id ?? $new['price_list_id'] ?? $old['price_list_id'] ?? 0)];
        });
        $units = ProductUnit::with(['unit:id,name', 'product:id,name,sku'])->whereIn('id', $decoded->pluck('unit')->filter())->get()->keyBy('id');
        $lists = PriceList::whereIn('id', $decoded->pluck('list')->filter())->pluck('name', 'id');
        $users = \App\Models\User::whereIn('id', $rows->pluck('user_id')->filter())->pluck('name', 'id');

        $data = $decoded->map(function ($d) use ($units, $lists, $users) {
            $key = $d['cost'] ? 'cost_price' : 'price';
            $old = isset($d['old'][$key]) ? (float) $d['old'][$key] : null;
            $new = $d['r']->event === 'deleted' ? null : (isset($d['new'][$key]) ? (float) $d['new'][$key] : null);

            return [
                'id' => $d['r']->id, 'at' => $d['r']->created_at,
                // A cost price typed for the first time counts as new, like a new selling price.
                'event' => $d['cost'] && $old === null ? 'created' : $d['r']->event,
                'type' => $d['cost'] ? 'cost' : 'selling',
                'product' => $units[$d['unit']]->product ?? null, 'sold_as' => $units[$d['unit']]->unit->name ?? null,
                'price_list' => $d['cost'] ? null : ($lists[$d['list']] ?? null),
                'old_price' => $old, 'new_price' => $new,
                'user' => $users[$d['r']->user_id] ?? null,
            ];
        })->values();

        return response()->json(['data' => $data, 'current_page' => $logs->currentPage(), 'last_page' => $logs->lastPage(), 'total' => $logs->total(), 'per_page' => $logs->perPage()]);
    }

    /**
     * The four figures at the top of the Products page: what the stock would sell for, what it cost, how many items have
     * been sold, and how many products have run out. Follows the branch/warehouse picker.
     */
    public function summary(): JsonResponse
    {
        $stock = StockBalance::query()->where('status', 'saleable')->groupBy('product_id')->selectRaw('product_id, SUM(quantity) AS qty')->pluck('qty', 'product_id');
        $products = Product::with(['units' => fn ($q) => $q->where('is_active', true), 'units.unit:id,name'])->where('is_active', true)->get();
        $v = app(\App\Modules\Catalogue\Services\StockValuation::class)->value($products, $stock, $this->access->requireStoreId());
        $retail = $v['retail'];
        $inventory = $v['inventory'];
        $rows = $v['rows'];
        $noPrice = $v['without_price'];
        $noCost = $v['without_cost'];

        // Counted the way they were sold (2 Larges = 2), never in pieces.
        $sold = (int) \App\Modules\Sales\Models\Sale::query()->where('sales.status', 'completed')->join('sale_lines', 'sale_lines.sale_id', '=', 'sales.id')
            ->sum('sale_lines.quantity');
        $out = $products->filter(fn ($p) => ! $p->is_bundle && (int) ($stock[$p->id] ?? 0) <= 0)->count();

        // Every product in stock with what it adds to each total, biggest first, so the totals can be checked line by line.
        $breakdown = $rows;

        return response()->json([
            'retail_value' => $retail, 'inventory_value' => $inventory, 'units_sold' => $sold, 'out_of_stock' => $out, 'products' => $products->count(),
            'in_stock' => count($rows), 'in_stock_without_price' => $noPrice, 'in_stock_without_cost' => $noCost,
            'breakdown' => $breakdown,
        ]);
    }

    /**
     * A product is ONE of: Regular (sold as its single item), Variation (sold in its sizes/packs, the smallest included) or
     * Group (a mix of products sold as one item). The form sends `kind`; it is stored as the three sell switches.
     */
    private function applyKind(array &$data): void
    {
        $kind = $data['kind'] ?? null;
        if ($kind === null) {
            unset($data['kind']);

            return;
        }
        [$data['sells_single'], $data['sells_variations'], $data['sells_group']] = match ($kind) {
            'regular' => [true, false, false],
            'variation' => [! ($data['count_in_singles'] ?? false), true, false],
            'group' => [false, false, true],
        };
    }

    /**
     * Nothing is sold in pieces. A Regular product whose single item is a piece (Pcs) but which has a pack (e.g. Big
     * of 24) is sold in that pack: the pack stays on, the pieces stay the hidden count. It is still shown as Regular,
     * with plain numbers and no variation names.
     */
    private function sellRegularInPack(Product $product): void
    {
        $product->refresh()->load('units.unit');
        if ($product->is_bundle || $product->kind !== 'regular' || ! \App\Support\Qty::isPiece($product->units->firstWhere('is_base', true)?->unit?->name)) {
            return;
        }
        $packs = $product->units->where('is_base', false)->where('is_group', false)->where('factor', '>', 1);
        $pack = $packs->where('is_active', true)->sortByDesc('factor')->first() ?? $packs->sortByDesc('factor')->first();
        if (! $pack) {
            return;
        }
        $packs->where('id', '!=', $pack->id)->where('is_active', true)->each(fn ($u) => $u->update(['is_active' => false]));
        $pack->is_active || $pack->update(['is_active' => true]);
        $product->update(['sells_single' => false, 'sells_variations' => true, 'sells_group' => false]);
    }

    /** A product must be sellable some way: Regular, Variation or Group. */
    private function assertSellsSomething(Product $product): void
    {
        if ($product->is_bundle) {
            return;
        }
        if (! $product->sells_single && ! $product->sells_variations && ! $product->sells_group) {
            throw ValidationException::withMessages(['sells_single' => 'Choose at least one way to sell this product: Regular, Variation or Group.']);
        }
        if ($product->sells_variations && ! $product->sells_single
            && ! ProductUnit::where('product_id', $product->id)->where('is_base', false)->where('is_group', false)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['units' => 'Add the variations this product is sold in, or switch Variation off.']);
        }
    }

    private function assertUnitsValid(Product $product, ?string $baseBarcode, array $units): void
    {
        $unitIds = array_map(fn ($u) => (int) $u['unit_id'], $units);

        if (in_array($product->base_unit_id, $unitIds, true) || count($unitIds) !== count(array_unique($unitIds))) {
            throw ValidationException::withMessages(['units' => 'Each unit can only be listed once, and the base unit is added automatically.']);
        }

        $barcodes = array_values(array_filter([$baseBarcode, ...array_map(fn ($u) => $u['barcode'] ?? null, $units)]));

        if (count($barcodes) !== count(array_unique($barcodes))) {
            throw ValidationException::withMessages(['units' => 'The same barcode is used twice on this product.']);
        }

        $taken = ProductUnit::whereIn('barcode', $barcodes)->where('product_id', '!=', $product->id)->exists();

        if ($taken) {
            throw ValidationException::withMessages(['units' => 'One of these barcodes already belongs to another product.']);
        }
    }

    /**
     * The browser shrinks the picture and sends it as a data URL (JPEG, PNG or WebP). It is checked as a real image,
     * kept on private storage, and served back only to signed-in users of the same store.
     */
    public function uploadImage(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $data = $request->validate(['image' => ['required', 'string', 'max:3000000']]);

        if (! preg_match('#^data:image/(jpeg|png|webp);base64,(.+)$#s', $data['image'], $m)) {
            throw ValidationException::withMessages(['image' => 'Choose a JPEG, PNG or WebP picture.']);
        }

        $bytes = base64_decode($m[2], true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;

        if (! $bytes || ! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages(['image' => 'That file is not a valid picture.']);
        }

        if (strlen($bytes) > 2_000_000) {
            throw ValidationException::withMessages(['image' => 'The picture is too large. Use one under 2 MB.']);
        }

        $ext = ['jpeg' => 'jpg', 'png' => 'png', 'webp' => 'webp'][$m[1]];
        $path = "product-images/{$product->store_id}/".Str::uuid().".{$ext}";

        Storage::disk('local')->put($path, $bytes);
        $old = $product->image_path;
        $product->update(['image_path' => $path]);

        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return response()->json($product->fresh(self::with()));
    }

    public function removeImage(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        if ($product->image_path) {
            Storage::disk('local')->delete($product->image_path);
            $product->update(['image_path' => null]);
        }

        return response()->json($product->fresh(self::with()));
    }

    public function image(int $id)
    {
        $product = Product::findOrFail($id);
        abort_unless($product->image_path && Storage::disk('local')->exists($product->image_path), 404);

        return Storage::disk('local')->response($product->image_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * Replace what is inside a bundle. Each item is a product in one of its variations (default: its smallest), e.g.
     * 2 crates of Coke 50cl. Bundles cannot hold other bundles, or themselves.
     */
    private function syncBundle(Product $bundle, array $items, bool $group = false): void
    {
        if ($items === []) {
            throw ValidationException::withMessages(['bundle_items' => $group ? 'Add the products that go in the group.' : 'Add at least one product to the bundle.']);
        }

        $rows = [];
        foreach ($items as $i => $item) {
            $part = Product::with('units')->find($item['product_id'])
                ?? throw ValidationException::withMessages(["bundle_items.$i.product_id" => 'That product was not found.']);

            // A group may hold the product itself (e.g. 4 Coke + 4 Fanta in Coke's group); a bundle may not.
            if (($part->id === $bundle->id && ! $group) || $part->is_bundle) {
                throw ValidationException::withMessages(["bundle_items.$i.product_id" => "{$part->name} cannot go inside a ".($group ? 'group' : 'bundle').'.']);
            }

            $unitId = (int) ($item['unit_id'] ?? $part->base_unit_id);
            $variation = $part->units->first(fn ($u) => (int) $u->unit_id === $unitId && $u->is_active && ! ($u->is_group ?? false))
                ?? throw ValidationException::withMessages(["bundle_items.$i.unit_id" => "{$part->name} is not sold that way."]);

            $key = "{$part->id}:{$unitId}";
            $rows[$key] = [
                'bundle_id' => $bundle->id, 'product_id' => $part->id, 'unit_id' => $unitId,
                'quantity' => ($rows[$key]['quantity'] ?? 0) + (int) $item['quantity'],
                'base_quantity' => ($rows[$key]['base_quantity'] ?? 0) + (int) $item['quantity'] * (int) $variation->factor,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }

        DB::table('product_bundle_items')->where('bundle_id', $bundle->id)->delete();
        DB::table('product_bundle_items')->insert(array_values($rows));
    }

    /**
     * Every sale of one product, newest first, voided ones included (marked, with the reason), so the full record can be
     * read, e.g. before archiving it. ?status=completed|void narrows it.
     */
    public function sales(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $status = $request->query('status');

        $base = fn () => DB::table('sale_lines as l')->join('sales as s', 's.id', '=', 'l.sale_id')
            ->where('l.product_id', $product->id)->where('s.store_id', $product->store_id)
            ->when(app(\App\Support\Tenancy\AccessScope::class)->branchId(), fn ($q, $b) => $q->where('s.branch_id', $b));

        $rows = $base()->leftJoin('customers as c', 'c.id', '=', 's.customer_id')->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->leftJoin('units as un', 'un.id', '=', 'l.unit_id')
            ->when(in_array($status, ['completed', 'void'], true), fn ($q) => $q->where('s.status', $status))
            ->orderByDesc('s.sold_at')->orderByDesc('s.id')
            ->select(['s.id as sale_id', 's.number', 's.sold_at', 's.status', 's.voided_at', 's.void_reason', 'c.name as customer', 'u.name as seller',
                'l.quantity', 'l.factor', 'un.name as unit', 'l.unit_price', 'l.line_total'])
            ->paginate(min((int) $request->query('per_page', 25), 100));

        $rows->getCollection()->transform(fn ($r) => [...(array) $r, 'base' => (int) $r->quantity * (int) $r->factor, 'unit' => \App\Support\Qty::isPiece($r->unit) ? null : $r->unit]);

        $sum = fn (string $st) => $base()->where('s.status', $st)->selectRaw('COUNT(DISTINCT s.id) AS n, COALESCE(SUM(l.line_total), 0) AS v')->first();
        [$done, $void] = [$sum('completed'), $sum('void')];

        return response()->json([
            ...$rows->toArray(),
            'counts' => ['completed' => (int) $done->n, 'completed_value' => (int) $done->v, 'void' => (int) $void->n, 'void_value' => (int) $void->v],
        ]);
    }

    /**
     * One product's figures for its statistics page: stock now, what sold over the period (by month, by variation, to whom),
     * what came in, and how profitable it was. Follows the branch picker like the rest of the app.
     */
    public function stats(Request $request, int $id): JsonResponse
    {
        $product = Product::with(['category:id,name', 'baseUnit:id,name', 'units.unit:id,name'])->findOrFail($id);
        $days = max(7, min(366, (int) $request->query('days', 90)));
        $from = now()->subDays($days - 1)->startOfDay();

        $sold = fn () => \App\Modules\Sales\Models\Sale::query()->where('sales.status', 'completed')
            ->join('sale_lines', 'sale_lines.sale_id', '=', 'sales.id')->where('sale_lines.product_id', $product->id);

        $period = $sold()->where('sales.sold_at', '>=', $from)
            ->selectRaw('COALESCE(SUM(sale_lines.quantity * sale_lines.factor), 0) AS units, COALESCE(SUM(sale_lines.line_total), 0) AS revenue,
                COALESCE(SUM(sale_lines.cost_total), 0) AS cost, COUNT(DISTINCT sales.id) AS orders, COUNT(DISTINCT sales.customer_id) AS customers')->first();

        // Per day in SQL (DATE() works on every database), then added up per month here.
        $monthly = $sold()->where('sales.sold_at', '>=', now()->startOfMonth()->subMonths(11))
            ->selectRaw('DATE(sales.sold_at) AS day, SUM(sale_lines.quantity * sale_lines.factor) AS units, SUM(sale_lines.line_total) AS revenue')
            ->groupByRaw('DATE(sales.sold_at)')->get()
            ->groupBy(fn ($r) => substr((string) $r->day, 0, 7))
            ->map(fn ($days) => ['units' => (int) $days->sum('units'), 'revenue' => (int) $days->sum('revenue')]);
        $months = collect(range(11, 0))->map(function ($ago) use ($monthly) {
            $m = now()->startOfMonth()->subMonths($ago)->format('Y-m');

            return ['month' => $m, 'units' => $monthly[$m]['units'] ?? 0, 'revenue' => $monthly[$m]['revenue'] ?? 0];
        })->values();

        $byUnit = $sold()->where('sales.sold_at', '>=', $from)->join('units', 'units.id', '=', 'sale_lines.unit_id')
            ->selectRaw('units.name AS unit, SUM(sale_lines.quantity) AS quantity, SUM(sale_lines.line_total) AS revenue')
            ->groupBy('units.name')->orderByDesc('revenue')->get()
            ->map(fn ($r) => ['unit' => $r->unit, 'quantity' => (int) $r->quantity, 'revenue' => (int) $r->revenue]);

        $customers = $sold()->where('sales.sold_at', '>=', $from)->leftJoin('customers', 'customers.id', '=', 'sales.customer_id')
            ->selectRaw("COALESCE(customers.name, 'Walk-in customers') AS name, sales.customer_id AS id, SUM(sale_lines.quantity * sale_lines.factor) AS units, SUM(sale_lines.line_total) AS revenue")
            ->groupBy('sales.customer_id', 'customers.name')->orderByDesc('revenue')->limit(5)->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'units' => (int) $r->units, 'revenue' => (int) $r->revenue]);

        $lastSold = $sold()->max('sales.sold_at');

        $stock = \App\Modules\Inventory\Models\StockBalance::query()->where('stock_balances.product_id', $product->id)
            ->join('warehouses', 'warehouses.id', '=', 'stock_balances.warehouse_id')
            ->selectRaw('warehouses.id, warehouses.name, warehouses.type, stock_balances.status, SUM(stock_balances.quantity) AS qty')
            ->groupBy('warehouses.id', 'warehouses.name', 'warehouses.type', 'stock_balances.status')->get()
            ->groupBy('id')->map(fn ($rows) => [
                'warehouse' => $rows->first()->name, 'is_van' => $rows->first()->type === 'van',
                'saleable' => (int) $rows->where('status', 'saleable')->sum('qty'), 'other' => (int) $rows->where('status', '!=', 'saleable')->sum('qty'),
            ])->filter(fn ($r) => $r['saleable'] !== 0 || $r['other'] !== 0)->sortByDesc('saleable')->values();

        $moves = \App\Modules\Inventory\Models\StockMovement::query()->where('product_id', $product->id)->where('occurred_at', '>=', $from)
            ->selectRaw('movement_type, SUM(quantity) AS qty')->groupBy('movement_type')->pluck('qty', 'movement_type');
        $lastReceived = \App\Support\Clock::stamp(\App\Modules\Inventory\Models\StockMovement::query()->where('product_id', $product->id)->where('movement_type', 'receipt')->max('occurred_at'));

        $units = (int) $period->units;
        $onHand = (int) $stock->sum('saleable');
        $perDay = $units / $days;

        return response()->json([
            'product' => $product,
            'days' => $days,
            'from' => $from->toDateString(),
            'sales' => [
                'units' => $units, 'revenue' => (int) $period->revenue,
                // Cost and profit only for people who see reports (cost prices are sensitive).
                'cost' => $request->user()->can('reports.view') ? (int) $period->cost : null,
                'profit' => $request->user()->can('reports.view') ? (int) $period->revenue - (int) $period->cost : null,
                'orders' => (int) $period->orders, 'customers' => (int) $period->customers,
                'average_price' => $units > 0 ? intdiv((int) $period->revenue, $units) : null, // per smallest unit
                'last_sold_at' => $lastSold,
            ],
            'months' => $months,
            'by_unit' => $byUnit,
            'top_customers' => $customers,
            'stock' => ['on_hand' => $onHand, 'other' => (int) $stock->sum('other'), 'by_warehouse' => $stock,
                // At the recent selling rate, roughly how many days the saleable stock lasts.
                'days_cover' => $perDay > 0 ? (int) floor($onHand / $perDay) : null],
            'movement' => [
                'received' => (int) (($moves['receipt'] ?? 0) + ($moves['receipt_reversal'] ?? 0)),
                'returned' => (int) ($moves['sale_return'] ?? 0),
                'adjusted' => (int) (($moves['adjustment'] ?? 0) + ($moves['count_variance'] ?? 0)),
                'last_received_at' => $lastReceived,
            ],
        ]);
    }

    private function rules(int $storeId, ?Product $product = null): array
    {
        \App\Modules\Catalogue\Support\PackagingTypes::ensure($storeId);
        $unit = Rule::exists('units', 'id')->where('store_id', $storeId);

        return [
            'name' => ['required', 'string', 'max:150'],
            'sku' => ['required', 'string', 'max:40',
                Rule::unique('products', 'sku')->where('store_id', $storeId)->ignore($product?->id)],
            'brand' => ['nullable', 'string', 'max:60'],
            'size_label' => ['nullable', 'string', 'max:30'],
            'packaging' => ['required', 'string', Rule::exists('packaging_types', 'code')->where('store_id', $storeId)],
            'is_returnable' => ['sometimes', 'boolean'],
            'tracks_expiry' => ['sometimes', 'boolean'],
            'expiry_alert_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'bottle_container_id' => ['nullable', 'integer', Rule::exists('container_types', 'id')->where('store_id', $storeId)->where('kind', 'bottle')],
            'crate_container_id' => ['nullable', 'integer', Rule::exists('container_types', 'id')->where('store_id', $storeId)->where('kind', 'crate')],
            'category_id' => ['required', 'integer', Rule::exists('product_categories', 'id')->where('store_id', $storeId)],
            'rebate_category_id' => ['nullable', 'integer', Rule::exists('rebate_categories', 'id')->where('store_id', $storeId)],
            'base_unit_id' => [$product ? 'sometimes' : 'required', 'integer', $unit],
            'barcode' => ['nullable', 'string', 'max:64'],
            // Base units in one physical case (what Coca-Cola counts for rebates). Empty = use the largest pack.
            'units_per_case' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
            'units' => ['sometimes', 'array', 'max:6'],
            'units.*.unit_id' => ['required', 'integer', $unit],
            'units.*.factor' => ['required', 'integer', 'min:2', 'max:100000'],
            'units.*.quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'base_quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            // The form sends this when its variations are not all whole numbers of the smallest (e.g. 4, 6, 12 and 24
            // bottles): stock is then counted in single items, which are not sold on their own.
            'count_in_singles' => ['sometimes', 'boolean'],
            'units.*.barcode' => ['nullable', 'string', 'max:64'],
            'is_bundle' => ['sometimes', 'boolean'],
            'bundle_items' => ['sometimes', 'array', 'max:20'],
            'bundle_items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('store_id', $storeId)],
            'bundle_items.*.unit_id' => ['nullable', 'integer', $unit],
            'bundle_items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            // Sold three ways, each on or off: Regular (single item), Variation (bigger packs/sizes), Group (a mix sold as one).
            'kind' => ['sometimes', Rule::in(['regular', 'variation', 'group'])],
            // Selling prices (naira) in the standard price list, by the name of the way it is sold (Bottle, Crate, Party pack).
            'prices' => ['sometimes', 'array', 'max:20'],
            'prices.*.name' => ['required', 'string', 'max:50'],
            'prices.*.price' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            // Cost price (naira) of that way it is sold: what the depot pays for one.
            'prices.*.cost' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'sells_single' => ['sometimes', 'boolean'],
            'sells_variations' => ['sometimes', 'boolean'],
            'sells_group' => ['sometimes', 'boolean'],
            'group_name' => ['nullable', 'string', 'max:50'],
            'variation_type_id' => ['nullable', 'integer', Rule::exists('variation_types', 'id')->where('store_id', $storeId)],
        ];
    }
}
