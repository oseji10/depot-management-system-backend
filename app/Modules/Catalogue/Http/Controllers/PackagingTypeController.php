<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\PackagingType;
use App\Modules\Catalogue\Support\PackagingTypes;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Settings → Packaging types: the list products choose from (RGB, PET, Can... and any the business adds). */
class PackagingTypeController extends Controller
{
    public function __construct(private AccessScope $access)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        PackagingTypes::ensure($storeId);

        $used = DB::table('products')->where('store_id', $storeId)->groupBy('packaging')->selectRaw('packaging, COUNT(*) AS n')->pluck('n', 'packaging');
        $rows = PackagingType::query()
            ->when($request->query('search'), fn ($q, $s) => $q->where('name', 'like', "%{$s}%"))
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (PackagingType $p) => [...$p->toArray(), 'products_count' => (int) ($used[$p->code] ?? 0)]);

        // Shaped like a one-page list so the settings table shows "Page 1 of 1".
        return response()->json(['data' => $rows, 'current_page' => 1, 'last_page' => 1, 'total' => $rows->count(), 'per_page' => max(1, $rows->count())]);
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        PackagingTypes::ensure($storeId);
        $data = $request->validate($this->rules($storeId));

        return response()->json(PackagingType::create([...$data, 'store_id' => $storeId, 'code' => PackagingTypes::codeFor($storeId, $data['name'])]), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $type = PackagingType::findOrFail($id);
        $type->update($request->validate($this->rules($type->store_id, $type)));

        return response()->json($type);
    }

    public function destroy(int $id): JsonResponse
    {
        $type = PackagingType::findOrFail($id);
        $count = DB::table('products')->where('store_id', $type->store_id)->where('packaging', $type->code)->count();
        abort_if($count > 0, 422, "{$count} product(s) use {$type->name}. Change their packaging first, or switch this type off instead.");

        $type->delete();

        return response()->json(null, 204);
    }

    private function rules(int $storeId, ?PackagingType $type = null): array
    {
        return [
            'name' => [$type ? 'sometimes' : 'required', 'string', 'max:60', Rule::unique('packaging_types', 'name')->where('store_id', $storeId)->ignore($type?->id)],
            'is_returnable' => ['sometimes', 'boolean'],
            'usual_unit' => ['nullable', 'string', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65000'],
        ];
    }
}
