<?php

namespace App\Modules\FieldSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\FieldSales\Services\RepRoutes;
use App\Modules\FieldSales\Services\SyncService;
use App\Modules\FieldSales\Services\TripService;
use App\Modules\Organization\Models\Store;
use App\Modules\Sales\Models\Customer;
use App\Modules\Sales\Services\PosCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Modules\Organization\Models\Warehouse;

/** The three calls a van salesman's phone makes: download everything for the day, send what was queued, say what is left. */
class FieldSyncController extends Controller
{
    public function __construct(private PosCatalogue $catalogue, private SyncService $sync, private TripService $trips)
    {
    }

    /** One download with everything needed to sell and log expenses with no signal. */
    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user();
        $van = Warehouse::vanOf($user->id);
        abort_unless($van, 403, 'This account has no van.');

        // Auto sync first, so the stock this download carries already counts sales that have just gone through.
        $this->sync->retryOpen($user->id, 10);
        $trip = $this->trips->openTripFor($user);
        // Every van salesman carries the whole customer book. Downloading only his own routes' customers meant two
        // men on the same depot had different lists, and the one with a route could not sell to a customer standing
        // in front of him because that customer was on somebody else's round. Routes still say who he normally calls
        // on — they pick the order of his day, not who he is allowed to serve.
        $customers = Customer::where('is_active', true)->orderBy('name')->limit(3000)->get(['id', 'name', 'first_name', 'last_name', 'business_name', 'phone', 'address', 'type', 'credit_limit', 'empties_mode']);
        $owing = Customer::outstanding($customers->pluck('id')->all());

        return response()->json([
            'snapshot_at' => now()->toIso8601String(),
            'store' => Store::find($user->store_id)?->only(['name']),
            'user' => ['id' => $user->id, 'name' => $user->name],
            'van' => ['id' => $van->id, 'name' => $van->name],
            'trip' => $trip ? ['id' => $trip->id, 'number' => $trip->number, 'opened_at' => $trip->opened_at] : null,
            'catalogue' => $this->catalogue->build($van),
            'customers' => $customers->map(fn ($c) => [...$c->only(['id', 'name', 'first_name', 'last_name', 'business_name', 'phone', 'address', 'type', 'credit_limit', 'empties_mode']), 'owing' => (int) ($owing[$c->id] ?? 0)])->values(),
            'routes' => RepRoutes::routesOf($user->id),
            // Nothing left to fetch: the whole book already came down above, so there is no "load another round's
            // customers" left to offer.
            'other_routes' => [],
            'expense_categories' => ExpenseCategory::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'can_discount' => $user->can('sales.discount'),
            // Turned-down items that have since gone through (auto sync), so the device stops showing them as turned down.
            'resolved' => $this->sync->resolvedFor($user->id), 'open' => $this->sync->openFor($user->id),
        ]);
    }

    /** Routes this van salesman does not cover, with how many customers each has, for the "load other customers" choice. */
    private function otherRoutes(int $userId): array
    {
        $mine = RepRoutes::routeIds($userId);

        return \App\Modules\Sales\Models\CustomerGroup::where('kind', 'route')->where('is_active', true)->whereNotIn('id', $mine)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'customers' => \Illuminate\Support\Facades\DB::table('customer_group_members')->where('customer_group_id', $g->id)->count()])->values()->all();
    }

    /** Customers of another route (route_id = its id), of everyone (all), or of nobody's route (none). */
    public function customers(Request $request): JsonResponse
    {
        $data = $request->validate(['route_id' => ['required', 'string', 'max:20']]);
        $user = $request->user();
        abort_unless(Warehouse::vanOf($user->id), 403, 'This account has no van.');

        $q = Customer::where('is_active', true);

        if ($data['route_id'] === 'none') {
            $q->whereNotIn('id', \Illuminate\Support\Facades\DB::table('customer_group_members')->join('customer_groups', 'customer_groups.id', '=', 'customer_group_members.customer_group_id')->where('customer_groups.kind', 'route')->select('customer_id'));
        } elseif ($data['route_id'] !== 'all') {
            $q->whereIn('id', \Illuminate\Support\Facades\DB::table('customer_group_members')->where('customer_group_id', (int) $data['route_id'])->select('customer_id'));
        }

        $customers = $q->orderBy('name')->limit(3000)->get(['id', 'name', 'first_name', 'last_name', 'business_name', 'phone', 'address', 'type', 'credit_limit', 'empties_mode']);
        $owing = Customer::outstanding($customers->pluck('id')->all());

        return response()->json(['customers' => $customers->map(fn ($c) => [...$c->only(['id', 'name', 'first_name', 'last_name', 'business_name', 'phone', 'address', 'type', 'credit_limit', 'empties_mode']), 'owing' => (int) ($owing[$c->id] ?? 0)])->values()]);
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'snapshot_at' => ['nullable', 'date'],
            'pending' => ['sometimes', 'integer', 'min:0', 'max:100000'],   // how many are still queued after this batch
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.type' => ['required', 'in:customer,sale,expense'],
            'items.*.client_ref' => ['required', 'string', 'max:64'],
            'items.*.data' => ['required', 'array'],
        ]);

        $user = $request->user();
        abort_unless(Warehouse::vanOf($user->id), 403, 'This account has no van.');

        $results = $this->sync->process($data['items'], $user, $data['snapshot_at'] ?? null);
        $this->note($user->id, $data['pending'] ?? 0);
        // Auto sync: anything of his turned down earlier is tried again now (the cause may have been put right).
        $this->sync->retryOpen($user->id, 10, minAgeSeconds: 30);

        return response()->json(['results' => $results, 'server_time' => now()->toIso8601String(), 'resolved' => $this->sync->resolvedFor($user->id), 'open' => $this->sync->openFor($user->id)]);
    }

    /** A heartbeat: lets the depot see the phone is alive and how many items it is still holding. */
    public function ping(Request $request): JsonResponse
    {
        $data = $request->validate(['pending' => ['required', 'integer', 'min:0', 'max:100000']]);
        $this->note($request->user()->id, $data['pending']);
        $this->sync->retryOpen($request->user()->id, 10, minAgeSeconds: 30);

        return response()->json(['ok' => true, 'server_time' => now()->toIso8601String(), 'resolved' => $this->sync->resolvedFor($request->user()->id), 'open' => $this->sync->openFor($request->user()->id)]);
    }

    private function note(int $userId, int $pending): void
    {
        $van = Warehouse::vanOf($userId);

        if ($van) {
            Trip::withoutGlobalScopes()->where('van_warehouse_id', $van->id)->where('status', 'open')
                ->update(['device_pending' => $pending, 'device_seen_at' => now()]);
        }
    }
}
