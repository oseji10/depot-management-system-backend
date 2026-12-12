<?php

namespace App\Modules\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function __construct(private AccessScope $access)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(
            $user->can('roles.view') || $user->can('users.create') || $user->can('users.update'),
            403
        );

        $storeId = $this->access->storeId();

        $roles = $storeId === null
            ? collect()
            : Role::where('store_id', $storeId)->with('permissions:id,name')->orderBy('name')->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'is_template' => $r->system_key !== null || $r->name === 'Owner', 'is_owner' => ($r->system_key ?? ($r->name === 'Owner' ? 'owner' : null)) === 'owner',
                    'permissions' => $r->permissions->pluck('name')->values(),
                ]);

        return response()->json(['data' => $roles->values()]);
    }

    public function permissions(): JsonResponse
    {
        return response()->json(['data' => Permissions::CATALOGUE]);
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('roles', 'name')->where('store_id', $storeId)],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        $this->assertCanGrant($data['permissions']);

        $role = DB::transaction(function () use ($data, $storeId) {
            $role = Role::create(['name' => $data['name'], 'guard_name' => 'web', 'store_id' => $storeId]);
            $role->syncPermissions($data['permissions']);

            return $role;
        });

        return response()->json($role, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $role = Role::where('store_id', $this->access->requireStoreId())->findOrFail($id);
        $isOwner = ($role->system_key ?? ($role->name === 'Owner' ? 'owner' : null)) === 'owner';

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60',
                Rule::unique('roles', 'name')->where('store_id', $role->store_id)->ignore($role->id)],
            'permissions' => [$isOwner ? 'sometimes' : 'required', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        // The Owner role always has every permission; it can be renamed but not trimmed.
        if (! $isOwner) {
            $this->assertCanGrant($data['permissions']);
        }

        DB::transaction(function () use ($role, $data, $isOwner) {
            if (isset($data['name'])) {
                $role->update(['name' => $data['name']]);
            }

            if (! $isOwner) {
                $role->syncPermissions($data['permissions']);
            }
        });

        return response()->json($role);
    }

    public function destroy(int $id): JsonResponse
    {
        $role = Role::where('store_id', $this->access->requireStoreId())->findOrFail($id);

        abort_if($role->system_key !== null, 422, 'Standard roles cannot be deleted. You can rename them or change what they allow.');
        abort_if(DB::table('model_has_roles')->where('role_id', $role->id)->exists(), 422,
            'Reassign the users in this role first.');

        $role->delete();

        return response()->json(null, 204);
    }

    /** You can only put permissions into a role that you hold yourself. */
    private function assertCanGrant(array $permissions): void
    {
        $actor = request()->user();

        // An owner can do everything in their business, including permissions added after the Owner role was set up.
        if ($actor->is_super_admin || $actor->isOwner()) {
            return;
        }

        $missing = collect($permissions)->diff($actor->getAllPermissions()->pluck('name'));
        abort_if($missing->isNotEmpty(), 403, 'You cannot grant permissions you do not have.');
    }
}
