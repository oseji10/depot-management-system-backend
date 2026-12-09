<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\VariationType;
use App\Modules\Catalogue\Models\VariationTypeItem;
use App\Modules\Catalogue\Services\UnitNames;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Variation types: a general name ("Coke-Fanta-Sprite variation") with its sub-variations (Small, Medium, Large), each with
 * a value and a usual quantity. A product picks a type and gets its sub-variations, and can still change the quantities.
 */
class VariationTypeController extends Controller
{
    public function __construct(private AccessScope $access)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $rows = VariationType::query()->with(['items.unit:id,name'])->withCount('products')
            ->when($request->query('search'), fn ($q, $s) => $q->where('name', 'like', "%{$s}%"))
            ->when($request->query('status') === 'active', fn ($q) => $q->where('is_active', true))
            ->orderBy('name')->paginate(min((int) $request->query('per_page', 50), 200));

        $rows->getCollection()->transform(fn (VariationType $t) => $this->present($t));

        return response()->json($rows);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->present(VariationType::with('items.unit:id,name')->withCount('products')->findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $data = $request->validate($this->rules($storeId));

        $type = DB::transaction(function () use ($data, $storeId) {
            $type = VariationType::create(['store_id' => $storeId, 'name' => trim($data['name']), 'is_active' => $data['is_active'] ?? true]);
            $this->syncItems($type, $data['items']);

            return $type;
        });

        return response()->json($this->present($type->load('items.unit:id,name')->loadCount('products')), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $type = VariationType::findOrFail($id);
        $data = $request->validate($this->rules($type->store_id, $type));

        DB::transaction(function () use ($type, $data) {
            $type->update(collect($data)->only(['name', 'is_active'])->all());
            if (array_key_exists('items', $data)) {
                $this->syncItems($type, $data['items']);
            }
        });

        return response()->json($this->present($type->fresh('items.unit:id,name')->loadCount('products')));
    }

    /** Deleting is refused while products use the type; their variations stay either way (switch the type off instead). */
    /**
     * Deleting a type its products still use turns those products into Regular products: they keep their stock and
     * history, and are sold one way only. That is their single item, or, when the single item is only the hidden unit
     * stock is counted in (e.g. pieces), their biggest variation, so nothing is ever sold in pieces.
     */
    public function destroy(int $id): JsonResponse
    {
        $type = VariationType::findOrFail($id);
        $changed = 0;

        DB::transaction(function () use ($type, &$changed) {
            foreach ($type->products()->with('units.unit')->get() as $product) {
                $base = $product->units->firstWhere('is_base', true);
                $packs = $product->units->where('is_active', true)->where('is_base', false)->where('is_group', false);
                // Pieces are never what a product is sold in: then it keeps its biggest variation instead.
                if (($product->sells_single && ! \App\Support\Qty::isPiece($base?->unit?->name)) || $packs->isEmpty()) {
                    // Sold as its single item from now on; the variations are switched off.
                    $packs->each(fn ($u) => $u->update(['is_active' => false]));
                    $product->update(['variation_type_id' => null, 'sells_single' => true, 'sells_variations' => false]);
                } else {
                    // The single item is a counting unit nobody buys: keep only the biggest variation.
                    $keep = $packs->sortByDesc('factor')->first();
                    $packs->where('id', '!=', $keep->id)->each(fn ($u) => $u->update(['is_active' => false]));
                    $product->update(['variation_type_id' => null, 'sells_single' => false, 'sells_variations' => true]);
                }
                $base?->is_active || $base?->update(['is_active' => true]);
                $changed++;
            }
            $type->items()->delete();
            $type->delete();
        });

        return response()->json(['deleted' => true, 'products_changed' => $changed]);
    }

    /** @param  array<int, array{name: string, value?: ?string, quantity?: ?int}>  $items */
    private function syncItems(VariationType $type, array $items): void
    {
        $seen = [];
        $keep = [];
        foreach (array_values($items) as $i => $item) {
            $unitId = UnitNames::find($type->store_id, trim($item['name']));
            if (isset($seen[$unitId])) {
                throw ValidationException::withMessages(["items.$i.name" => "{$item['name']} is listed twice."]);
            }
            $seen[$unitId] = true;

            $row = VariationTypeItem::updateOrCreate(
                ['variation_type_id' => $type->id, 'unit_id' => $unitId],
                ['store_id' => $type->store_id, 'value' => ($item['value'] ?? null) ?: null, 'quantity' => ($item['quantity'] ?? null) ?: null, 'sort_order' => $i],
            );
            $keep[] = $row->id;
        }

        VariationTypeItem::where('variation_type_id', $type->id)->whereNotIn('id', $keep)->delete();
    }

    private function present(VariationType $t): array
    {
        return [
            'id' => $t->id, 'name' => $t->name, 'is_active' => $t->is_active, 'products_count' => (int) ($t->products_count ?? 0),
            'items' => $t->items->map(fn (VariationTypeItem $i) => [
                'id' => $i->id, 'unit_id' => $i->unit_id, 'name' => $i->unit?->name, 'value' => $i->value, 'quantity' => $i->quantity,
            ])->values(),
        ];
    }

    private function rules(int $storeId, ?VariationType $type = null): array
    {
        return [
            'name' => [$type ? 'sometimes' : 'required', 'string', 'max:120', Rule::unique('variation_types', 'name')->where('store_id', $storeId)->ignore($type?->id)],
            'is_active' => ['sometimes', 'boolean'],
            'items' => [$type ? 'sometimes' : 'required', 'array', 'min:1', 'max:12'],
            'items.*.name' => ['required', 'string', 'max:50'],
            'items.*.value' => ['nullable', 'string', 'max:60'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
