<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Models\Customer;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Modules\Sales\Models\CustomerGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function __construct(private AccessScope $access)
    {
    }

    public function index(Request $request): JsonResponse
    {
        // Everyone sees the whole customer book. Routes used to narrow this list for the van salesmen who had one,
        // so two men on the same depot saw different customers and the one with a route could not sell to a customer
        // standing in front of him. Routes still say who a rep normally calls on; they no longer hide anybody.
        $paginator = Customer::query()
            ->when($request->query('route'), fn ($q, $id) => $q->whereIn('id', DB::table('customer_group_members')
                ->where('customer_group_id', (int) $id)->select('customer_id')))
            ->when($request->query('search'), fn ($q, $s) => $q->where(
                fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('phone', 'like', "%{$s}%")
                    ->orWhere('first_name', 'like', "%{$s}%")->orWhere('last_name', 'like', "%{$s}%")->orWhere('business_name', 'like', "%{$s}%")
                    ->orWhereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", ["%{$s}%"])
            ))
            ->when($request->query('type'), fn ($q, $v) => $q->where('type', $v))
            ->when($request->has('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->when($request->boolean('owing'), fn ($q) => $q->whereIn('id', DB::table('sales')
                ->where('store_id', $this->access->requireStoreId())->where('status', 'completed')->where('balance_due', '>', 0)->select('customer_id')))
            ->orderBy('name')
            ->paginate(min((int) $request->query('per_page', 25), 100));

        $ids = $paginator->getCollection()->pluck('id')->all();
        $owing = Customer::outstanding($ids);
        $stats = $ids === [] ? collect() : DB::table('sales')->whereIn('customer_id', $ids)->where('status', 'completed')
            ->groupBy('customer_id')->selectRaw('customer_id, COUNT(*) AS orders, MAX(sold_at) AS last_sale_at, SUM(total) - SUM(returned_total) AS spent')->get()->keyBy('customer_id');

        $paginator->setCollection($paginator->getCollection()->map(fn ($c) => [
            ...$c->toArray(),
            'outstanding' => $owing[$c->id] ?? 0,
            'orders_count' => (int) ($stats[$c->id]->orders ?? 0),
            'last_sale_at' => $stats[$c->id]->last_sale_at ?? null,
            'spent' => (int) ($stats[$c->id]->spent ?? 0),
        ]));

        return response()->json($paginator);
    }

    public function show(int $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);
        // What they have bought with us so far, less what they brought back on credit notes.
        $bought = DB::table('sales')->where('customer_id', $customer->id)->where('status', 'completed')
            ->selectRaw('COALESCE(SUM(total), 0) AS total, COALESCE(SUM(returned_total), 0) AS returned, MIN(sold_at) AS first_at, MAX(sold_at) AS last_at')->first();

        return response()->json([
            ...$customer->toArray(),
            'outstanding' => Customer::outstanding([$customer->id])[$customer->id] ?? 0,
            'spent' => (int) $bought->total - (int) $bought->returned,
            'first_sale_at' => $bought->first_at, 'last_sale_at' => $bought->last_at,
            'group_ids' => DB::table('customer_group_members')->where('customer_id', $customer->id)->pluck('customer_group_id')->map(fn ($v) => (int) $v)->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $this->splitLegacyName($request);
        $data = $request->validate($this->rules($storeId));
        $data['empties_mode'] ??= ($data['type'] ?? 'retail') === 'wholesale' ? 'balance' : 'deposit';
        $groupIds = $data['group_ids'] ?? [];
        unset($data['group_ids']);

        $customer = DB::transaction(function () use ($data, $storeId, $groupIds) {
            $customer = Customer::create([...$data, 'store_id' => $storeId]);

            // Put the new customer straight into the groups (route, area, segment) picked on the form.
            foreach (CustomerGroup::whereIn('id', $groupIds)->pluck('id') as $groupId) {
                DB::table('customer_group_members')->insert(['customer_group_id' => $groupId, 'customer_id' => $customer->id, 'created_at' => now()]);
            }

            return $customer;
        });

        return response()->json($customer, 201);
    }

    /** Deleting hides the customer (it can be restored). It is refused once anything has used it. */
    public function destroy(int $id): JsonResponse
    {
        \App\Support\Deletion::remove(\App\Modules\Sales\Models\Customer::findOrFail($id), ['sales' => 'customer_id', 'sale_returns' => 'customer_id'], 'This customer');

        return response()->json(null, 204);
    }

    /** Customers are never deleted (sales reference them). Disable them instead. */
    public function update(Request $request, int $id): JsonResponse
    {
        $customer = Customer::findOrFail($id);
        $this->splitLegacyName($request);
        $data = $request->validate($this->rules($customer->store_id, $customer));

        DB::transaction(function () use ($customer, $data, $request) {
            $customer->update(collect($data)->except('group_ids')->all());

            // The route, area or segment picked on the form replaces the ones they were in (only when the form sends them).
            if ($request->has('group_ids')) {
                DB::table('customer_group_members')->where('customer_id', $customer->id)->delete();
                foreach (CustomerGroup::whereIn('id', $data['group_ids'] ?? [])->pluck('id') as $groupId) {
                    DB::table('customer_group_members')->insert(['customer_group_id' => $groupId, 'customer_id' => $customer->id, 'created_at' => now()]);
                }
            }
        });

        return response()->json($customer);
    }

    /** Older apps (and the offline van app) still send one `name`: split it into the new fields. */
    private function splitLegacyName(Request $request): void
    {
        if ($request->filled('name') && ! $request->hasAny(['first_name', 'last_name', 'business_name'])) {
            $request->merge(Customer::splitName((string) $request->input('name')));
        }
    }

    private function rules(int $storeId, ?Customer $customer = null): array
    {
        return [
            // A person needs a first name; a business can go by its business name alone.
            'first_name' => [...($customer ? ['sometimes'] : []), 'required_without:business_name', 'nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'business_name' => ['nullable', 'string', 'max:150'],
            'type' => ['sometimes', Rule::in(Customer::TYPES)],
            // Required for every customer. Editing an old customer who has none only forces it when the form sends the field.
            // One customer per number, however it is written: 08030001111, +2348030001111 and 0803 000 1111 are one
            // person. The number is still stored exactly as typed.
            'phone' => [$customer ? 'sometimes' : 'required', 'string', 'max:30',
                function (string $attribute, mixed $value, \Closure $fail) use ($storeId, $customer) {
                    $key = \App\Support\Phone::key(is_string($value) ? $value : null);

                    if ($key === null) {
                        return;
                    }

                    $taken = Customer::withoutGlobalScopes()->where('store_id', $storeId)->whereNull('deleted_at')
                        ->where('phone_key', $key)->when($customer, fn ($q) => $q->whereKeyNot($customer->id))
                        ->first(['id', 'name', 'phone']);

                    if ($taken) {
                        $fail("This phone number is already on file for {$taken->name} ({$taken->phone}). Each customer needs their own number.");
                    }
                }],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => [$customer ? 'sometimes' : 'required', 'string', 'max:255'],
            'group_ids' => ['sometimes', 'array', 'max:50'], 'group_ids.*' => ['integer'],
            'empties_mode' => ['sometimes', Rule::in(Customer::EMPTIES_MODES)],
            'credit_limit' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
