<?php

namespace App\Modules\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\Branch;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    public function __construct(private AccessScope $access)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $branches = Branch::query()
            ->with('store:id,name')
            // A van is a warehouse in the books, which is how a branch with one store came to say it had nine:
            // the drivers' vans were being counted as depot warehouses. The page counts the depot's own, and the
            // vans are counted beside them. Users are counted the same way the rest of the app counts them, so the
            // branches page and the dashboard cannot disagree.
            ->withCount([
                'warehouses as warehouses_count' => fn ($q) => $q->where('type', 'standard')->where('is_active', true),
                'warehouses as vans_count' => fn ($q) => $q->where('type', 'van')->where('is_active', true),
                'users as users_count' => fn ($q) => $q->where('users.is_active', true),
            ])
            ->when($request->query('search'), fn ($q, $s) => $q->where(
                fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")
            ))
            ->orderByDesc('is_head_office')->orderBy('name')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json($branches);
    }

    /**
     * Every branch the signed-in person may put things in (e.g. move a van salesman to), whatever branch is picked in the
     * switcher: the whole business for head office, their own branches for a login tied to branches.
     */
    public function choices(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $rows = Branch::withoutGlobalScope(\App\Support\Tenancy\BranchScope::class)->where('store_id', $storeId)->where('is_active', true)
            ->when($this->access->isBranchLocked(), fn ($q) => $q->whereIn('id', $this->access->allowedBranches($request->user())))
            ->orderByDesc('is_head_office')->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => $rows]);
    }

    public function show(Branch $branch): JsonResponse
    {
        return response()->json($branch->load('warehouses'));
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertStoreLevel();
        $storeId = $this->access->requireStoreId();

        $data = $request->validate($this->rules($storeId));

        return response()->json(Branch::create([...$data, 'store_id' => $storeId]), 201);
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $data = $request->validate($this->rules($branch->store_id, $branch));

        // The head office cannot be disabled; there must always be one active branch.
        if ($branch->is_head_office && ($data['is_active'] ?? true) === false) {
            abort(422, 'The head office cannot be disabled.');
        }

        $branch->update($data);

        return response()->json($branch);
    }

    public function destroy(Branch $branch): JsonResponse
    {
        $this->assertStoreLevel();

        abort_if($branch->is_head_office, 422, 'The head office cannot be deleted.');
        abort_if($branch->users()->exists() || $branch->warehouses()->exists(), 422,
            'Move or remove this branch\'s users and warehouses first.');

        $branch->delete();

        return response()->json(null, 204);
    }

    /** Branch-level users may edit their own branch but never create or delete branches. */
    private function assertStoreLevel(): void
    {
        abort_if($this->access->isBranchLocked(), 403, 'Only head-office users can do this.');
    }

    private function rules(int $storeId, ?Branch $branch = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20', Rule::unique('branches', 'code')
                ->where('store_id', $storeId)->ignore($branch?->id)],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
