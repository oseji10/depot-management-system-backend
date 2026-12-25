<?php

namespace App\Modules\FieldSales\Services;

use App\Models\User;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\FieldSales\Models\SyncIssue;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Sales\Models\Customer;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SalePayment;
use App\Modules\Sales\Services\SaleService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Takes what a van salesman's phone queued while it had no signal and records it, oldest first.
 *
 * Every item carries a client_ref chosen on the phone, so sending the same thing twice (a dropped connection, a
 * retry) never records it twice. Each item succeeds or fails on its own:
 *   created    recorded now
 *   duplicate  already recorded earlier; nothing changed
 *   rejected   the rules say no (not enough stock, credit limit, trip closed...). Kept as a sync issue for a manager.
 *   retry      something broke on the server; the phone should send it again later
 */
class SyncService
{
    public function __construct(private SaleService $sales, private ExpenseService $expenses)
    {
    }

    /**
     * @param  array<int, array{type:string, client_ref:string, data:array}>  $items
     * @return array<int, array{type:string, client_ref:string, status:string, id?:int, number?:string, error?:string}>
     */
    public function process(array $items, User $rep, ?string $snapshotAt): array
    {
        $results = [];
        $customers = [];   // client_ref of a customer made on the phone => real id

        foreach ($items as $item) {
            $type = $item['type'];
            $ref = $item['client_ref'];

            try {
                $results[] = ['type' => $type, 'client_ref' => $ref, ...$this->one($type, $ref, $item['data'], $rep, $snapshotAt, $customers)];
            } catch (Throwable $e) {
                if ($this->isRule($e)) {
                    $message = $this->messageOf($e);
                    $this->keep($rep, $type, $ref, [...$item['data'], '_snapshot_at' => $snapshotAt], $message);
                    $results[] = ['type' => $type, 'client_ref' => $ref, 'status' => 'rejected', 'error' => $message];
                } else {
                    report($e);
                    $results[] = ['type' => $type, 'client_ref' => $ref, 'status' => 'retry', 'error' => 'The server could not record this yet.'];
                }
            }
        }

        return $results;
    }

    /**
     * Auto sync: tries the open (turned-down) items again by themselves, oldest first, so a sale that failed for a reason
     * since put right (a price set, stock loaded, a credit limit raised) goes through without anyone pressing Retry.
     * Runs for one van salesman when his device checks in or his van is topped up, and for everyone on a schedule.
     * Items that keep failing are tried less often (after 10 tries, only on the schedule, once an hour).
     *
     * @return array{fixed:int, still:int}
     */
    public function retryOpen(int $userId, int $limit = 25, bool $includeStubborn = false, int $minAgeSeconds = 0): array
    {
        $fixed = 0;
        $still = 0;
        $issues = SyncIssue::withoutGlobalScopes()->where('status', 'open')->where('user_id', $userId)
            // Not one that was turned down a moment ago in this same exchange.
            ->when($minAgeSeconds > 0, fn ($q) => $q->where('updated_at', '<', now()->subSeconds($minAgeSeconds)))
            ->where(fn ($w) => $w->where('attempts', '<', 10)->when($includeStubborn, fn ($o) => $o->orWhere('updated_at', '<', now()->subHour())))
            ->orderBy('id')->limit($limit)->get();

        foreach ($issues as $issue) {
            try {
                $result = $this->retry($issue);
            } catch (Throwable $e) {
                report($e);
                $result = ['status' => 'rejected'];
            }
            ($result['status'] ?? '') === 'rejected' ? $still++ : $fixed++;
        }

        return ['fixed' => $fixed, 'still' => $still];
    }

    /**
     * What is still turned down for this van salesman, and why, as the office sees it now.
     *
     * Every retry rewrites an issue's reason, so after a few hours the office is reading one thing ("not enough
     * saleable stock in his van") while the phone still shows whatever it was told the first time ("choose a
     * customer for this sale"). The same sale with two different stories sends the salesman and the office looking
     * in different places. The phone takes the reason from here on each check-in, so both read the same.
     *
     * @return list<array{client_ref:string, kind:string, error:?string, attempts:int}>
     */
    public function openFor(int $userId): array
    {
        return SyncIssue::withoutGlobalScopes()->where('user_id', $userId)->where('status', 'open')
            ->orderBy('id')->get(['kind', 'client_ref', 'error', 'attempts'])
            ->map(fn ($i) => ['client_ref' => $i->client_ref, 'kind' => $i->kind, 'error' => $i->error, 'attempts' => (int) $i->attempts])
            ->values()->all();
    }

    /**
     * Items of this van salesman that were turned down but have since gone through, so his device can stop showing them
     * as turned down (and stop holding their stock).
     *
     * @return list<array{client_ref:string, kind:string, number:?string}>
     */
    public function resolvedFor(int $userId): array
    {
        return SyncIssue::withoutGlobalScopes()->where('user_id', $userId)->where('status', 'resolved')
            ->where('resolved_at', '>=', now()->subDays(3))->get(['kind', 'client_ref', 'resolution'])
            ->map(fn ($i) => ['client_ref' => $i->client_ref, 'kind' => $i->kind,
                'number' => preg_match('/Recorded as (\S+)/', (string) $i->resolution, $m) && ! str_starts_with($m[1], 'customer') ? $m[1] : null])
            ->values()->all();
    }

    /** Runs a rejected item again as the van salesman who made it. Used by managers. */
    public function retry(SyncIssue $issue, bool $reprice = false, bool $stranded = false): array
    {
        $rep = User::findOrFail($issue->user_id);
        $payload = $issue->payload;

        $customers = [];   // passed by reference below, so it must be a variable, not a literal

        try {
            $result = $this->one($issue->kind, $issue->client_ref, $payload, $rep, $payload['_snapshot_at'] ?? null, $customers, $reprice, $stranded);
        } catch (Throwable $e) {
            // A real fault (not a business rule) is logged, and its message is shown to the manager instead of a bare 500.
            if (! $this->isRule($e)) {
                report($e);
                $issue->update(['error' => 'Server error: '.class_basename($e).': '.mb_substr($this->describe($e), 0, 400), 'attempts' => $issue->attempts + 1]);

                return ['status' => 'rejected', 'error' => $issue->error];
            }

            $issue->update(['error' => $this->messageOf($e), 'attempts' => $issue->attempts + 1]);

            return ['status' => 'rejected', 'error' => $issue->error];
        }

        return $result;
    }

    private function one(string $type, string $ref, array $data, User $rep, ?string $snapshotAt, array &$customers, bool $reprice = false, bool $stranded = false): array
    {
        return match ($type) {
            'customer' => $this->customer($ref, $data, $rep, $customers),
            'sale' => $this->sale($ref, $data, $rep, $snapshotAt, $customers, $reprice, $stranded),
            'expense' => $this->expense($ref, $data, $rep),
            default => throw ValidationException::withMessages(['type' => "Unknown item type {$type}."]),
        };
    }

    private function customer(string $ref, array $d, User $rep, array &$customers): array
    {
        $existing = Customer::withoutGlobalScopes()->where('store_id', $rep->store_id)->where('client_ref', $ref)->first();

        if ($existing) {
            $customers[$ref] = $existing->id;
            $this->resolve($rep, 'customer', $ref, "Recorded as customer {$existing->id}");

            return ['status' => 'duplicate', 'id' => $existing->id];
        }

        $d = Validator::make($d, [
            'name' => ['required_without_all:first_name,business_name', 'nullable', 'string', 'max:150'],
            'first_name' => ['nullable', 'string', 'max:80'], 'last_name' => ['nullable', 'string', 'max:80'], 'business_name' => ['nullable', 'string', 'max:150'],
            'type' => ['nullable', Rule::in(Customer::TYPES)],
            'phone' => ['required', 'string', 'max:30'], 'address' => ['required', 'string', 'max:255'],
        ])->validate();

        $phone = $d['phone'];

        // The same person may already be on file (someone added them at the depot meanwhile). Matched on the number
        // written the one way, so a van typing +234... finds the depot's 0803... record.
        $key = \App\Support\Phone::key($phone);
        if ($key && ($same = Customer::withoutGlobalScopes()->where('store_id', $rep->store_id)->where('phone_key', $key)->first())) {
            $customers[$ref] = $same->id;

            return ['status' => 'duplicate', 'id' => $same->id];
        }

        $customer = Customer::create([
            'store_id' => $rep->store_id, 'client_ref' => $ref, 'name' => $d['name'] ?? null,
            'first_name' => $d['first_name'] ?? null, 'last_name' => $d['last_name'] ?? null, 'business_name' => $d['business_name'] ?? null, 'type' => $d['type'] ?? 'retail',
            'phone' => $phone, 'address' => $d['address'] ?? null, 'credit_limit' => 0,
        ]);

        $customers[$ref] = $customer->id;
        RepRoutes::addCustomer($rep->id, $customer->id);
        $this->resolve($rep, 'customer', $ref, "Recorded as customer {$customer->id}");

        return ['status' => 'created', 'id' => $customer->id];
    }

    private function sale(string $ref, array $d, User $rep, ?string $snapshotAt, array &$customers, bool $reprice, bool $stranded = false): array
    {
        $existing = Sale::withoutGlobalScopes()->where('store_id', $rep->store_id)->where('client_ref', $ref)->first();

        if ($existing) {
            $this->resolve($rep, 'sale', $ref, "Recorded as {$existing->number}");

            return ['status' => 'duplicate', 'id' => $existing->id, 'number' => $existing->number];
        }

        // A sale to a customer made on the phone refers to them by the phone's reference.
        if (! empty($d['customer_ref'])) {
            $d['customer_id'] = $customers[$d['customer_ref']]
                ?? Customer::withoutGlobalScopes()->where('store_id', $rep->store_id)->where('client_ref', $d['customer_ref'])->value('id')
                ?? throw ValidationException::withMessages(['customer_id' => 'The customer for this sale could not be recorded.']);
        }

        $d = Validator::make($d, [
            'customer_id' => ['nullable', 'integer'], 'customer_ref' => ['nullable', 'string', 'max:64'],
            'channel' => ['nullable', Rule::in(Sale::CHANNELS)], 'note' => ['nullable', 'string', 'max:500'], 'sold_at' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer'], 'lines.*.unit_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'], 'lines.*.unit_price' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'lines.*.mix_layout_id' => ['nullable', 'integer', 'required_with:lines.*.mix_group'], 'lines.*.mix_group' => ['nullable', 'string', 'max:20'],
            'payments' => ['sometimes', 'array', 'max:5'],
            'empties_returned' => ['sometimes', 'array', 'max:20'],
            'empties_returned.*.container_type_id' => ['required', 'integer'],
            'empties_returned.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'payments.*.method' => ['required', Rule::in(SalePayment::METHODS)], 'payments.*.amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'payments.*.reference' => ['nullable', 'string', 'max:80'], 'payments.*.pos_terminal_id' => ['nullable', 'integer'],
            'payments.*.transfer_to' => ['nullable', Rule::in(['pos', 'account'])], 'payments.*.account_id' => ['nullable', 'integer'],
        ])->validate();

        if (! empty($d['customer_id']) && ! Customer::withoutGlobalScopes()->where('store_id', $rep->store_id)->whereKey($d['customer_id'])->exists()) {
            throw ValidationException::withMessages(['customer_id' => 'That customer does not exist.']);
        }

        $van = Warehouse::vanOf($rep->id) ?? throw ValidationException::withMessages(['warehouse_id' => 'This account has no van.']);
        $d['warehouse_id'] = $van->id;       // the phone cannot choose where stock comes from
        $d['client_ref'] = $ref;
        $d['channel'] = $d['channel'] ?? 'delivery';
        unset($d['customer_ref']);

        $this->actAs($rep);

        $sale = $this->sales->create($d, $rep, [
            'offline' => true, 'sold_at' => $d['sold_at'] ?? null, 'snapshot_at' => $snapshotAt, 'reprice' => $reprice,
            // Stranded: made days ago, on a trip since checked in and a van since emptied. It goes back on that trip
            // and the van is allowed below zero, so both the money and the missing goods are on the record.
            'allow_negative_stock' => $stranded, 'allow_closed_trip' => $stranded,
        ]);

        $this->resolve($rep, 'sale', $ref, "Recorded as {$sale->number}");

        return ['status' => 'created', 'id' => $sale->id, 'number' => $sale->number];
    }

    private function expense(string $ref, array $d, User $rep): array
    {
        $existing = Expense::withoutGlobalScopes()->where('store_id', $rep->store_id)->where('client_ref', $ref)->first();

        if ($existing) {
            $this->resolve($rep, 'expense', $ref, "Recorded as {$existing->number}");

            return ['status' => 'duplicate', 'id' => $existing->id, 'number' => $existing->number];
        }

        $d = Validator::make($d, [
            'category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('store_id', $rep->store_id)],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'], 'method' => ['required', Rule::in(Expense::METHODS)],
            'expense_date' => ['nullable', 'date_format:Y-m-d'], 'paid_to' => ['nullable', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:255'],
        ])->validate();

        $this->actAs($rep);

        $expense = $this->expenses->create([...$d, 'client_ref' => $ref, 'offline' => true], $rep);
        $this->resolve($rep, 'expense', $ref, "Recorded as {$expense->number}");

        return ['status' => 'created', 'id' => $expense->id, 'number' => $expense->number];
    }

    /** Services run with the van salesman's permissions (discount rules, branch scope), even when a manager triggers a retry. */
    /**
     * What actually went wrong, in words.
     *
     * Some failures carry a ready-made response instead of a message — their getMessage() is empty, so the issue
     * would read "Server error: HttpResponseException:" and say nothing at all. The message inside the response is
     * the useful part, so it is dug out.
     */
    private function describe(Throwable $e): string
    {
        if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
            $body = json_decode((string) $e->getResponse()->getContent(), true);

            if (is_array($body) && ! empty($body['message'])) {
                return (string) $body['message'];
            }
        }

        return $e->getMessage() !== '' ? $e->getMessage() : 'no message given';
    }

    private function actAs(User $rep): void
    {
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($rep->store_id);
    }

    private function keep(User $rep, string $kind, string $ref, array $data, string $error): void
    {
        $van = Warehouse::vanOf($rep->id);
        $trip = $van ? Trip::withoutGlobalScopes()->where('van_warehouse_id', $van->id)->where('status', 'open')->value('id') : null;

        $issue = SyncIssue::withoutGlobalScopes()->where('store_id', $rep->store_id)->where('kind', $kind)->where('client_ref', $ref)->first();

        if ($issue) {
            $issue->update(['error' => mb_substr($error, 0, 500), 'attempts' => $issue->attempts + 1, 'status' => 'open']);

            return;
        }

        SyncIssue::create([
            'store_id' => $rep->store_id, 'branch_id' => $van?->branch_id ?? $rep->branch_id, 'user_id' => $rep->id, 'trip_id' => $trip,
            'kind' => $kind, 'client_ref' => $ref, 'payload' => $data, 'error' => mb_substr($error, 0, 500),
        ]);
    }

    private function resolve(User $rep, string $kind, string $ref, string $how): void
    {
        SyncIssue::withoutGlobalScopes()->where('store_id', $rep->store_id)->where('kind', $kind)->where('client_ref', $ref)
            ->where('status', 'open')->update(['status' => 'resolved', 'resolved_at' => now(), 'resolution' => $how]);
    }

    /** A rule said no (as opposed to the server breaking). */
    private function isRule(Throwable $e): bool
    {
        return $e instanceof ValidationException || ($e instanceof HttpException && $e->getStatusCode() >= 400 && $e->getStatusCode() < 500);
    }

    private function messageOf(Throwable $e): string
    {
        return $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : ($e->getMessage() ?: 'Not allowed.');
    }
}
