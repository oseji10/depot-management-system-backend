<?php

namespace App\Modules\FieldSales\Services;

use App\Models\User;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Accounting\Services\InventoryPosting;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\FieldSales\Models\SyncIssue;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\FieldSales\Models\TripLine;
use App\Modules\FieldSales\Models\TripLoad;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\DocumentNumber;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Inventory\Support\StockStatus;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Sales\Models\Sale;
use App\Modules\Fleet\Models\Vehicle;
use App\Modules\Sales\Models\SalePayment;
use App\Support\Permissions;
use App\Modules\Sales\Models\PosTerminal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A van salesman works out of a van: a warehouse of their own. The warehouse issues stock onto the van, the van salesman
 * sells from it (the normal sale flow, so stock, cost and accounts all stay right), and at check-in what is left
 * comes back. Anything that neither sold nor came back is written off at cost and shown as a shortage.
 */
class TripService
{
    public function __construct(private StockService $stock, private InventoryPosting $posting, private DocumentNumber $numbers, private \App\Modules\Fleet\Services\ImprestService $imprest)
    {
    }

    /**
     * What the trip has sold, per product, less what customers handed back onto the van while it was out (a return on
     * a trip sale made while the trip is open puts the goods back on the van). Base units and kobo.
     *
     * @return \Illuminate\Support\Collection<int, object{units: int, revenue: int, back: int}>
     */
    public static function soldOnTrip(int $tripId, ?int $vanWarehouseId, ?array $productIds = null): \Illuminate\Support\Collection
    {
        $sold = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->where('sales.trip_id', $tripId)->where('sales.status', 'completed')
            ->when($productIds !== null, fn ($q) => $q->whereIn('sale_lines.product_id', $productIds))
            ->groupBy('sale_lines.product_id')
            ->selectRaw('sale_lines.product_id, SUM(sale_lines.quantity * sale_lines.factor) AS units, SUM(sale_lines.line_total) AS revenue')
            ->get()->keyBy('product_id');

        $back = $vanWarehouseId ? DB::table('sale_return_lines as l')->join('sale_returns as r', 'r.id', '=', 'l.sale_return_id')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('s.trip_id', $tripId)->where('r.warehouse_id', $vanWarehouseId)
            ->when($productIds !== null, fn ($q) => $q->whereIn('l.product_id', $productIds))
            ->groupBy('l.product_id')->selectRaw('l.product_id, SUM(l.quantity * l.factor) AS units, SUM(l.line_total) AS value')
            ->get()->keyBy('product_id') : collect();

        return $sold->keys()->merge($back->keys())->unique()->mapWithKeys(fn ($id) => [(int) $id => (object) [
            'units' => max(0, (int) ($sold[$id]->units ?? 0) - (int) ($back[$id]->units ?? 0)),
            'revenue' => (int) ($sold[$id]->revenue ?? 0) - (int) ($back[$id]->value ?? 0),
            'back' => (int) ($back[$id]->units ?? 0),
        ]]);
    }

    /** Creates the van salesman's login and their van in one step. */
    public function createRep(array $data, int $storeId): User
    {
        return DB::transaction(function () use ($data, $storeId) {
            $branch = Branch::findOrFail($data['branch_id']);

            app(PermissionRegistrar::class)->setPermissionsTeamId($storeId);

            // Found by its hidden key, so it keeps working after the business renames the role.
            $role = Role::where('store_id', $storeId)->where('system_key', 'van_salesman')->first()
                ?? Role::firstOrCreate(['name' => 'Van Salesman', 'guard_name' => 'web', 'store_id' => $storeId]);

            if ($role->system_key === null) {
                $role->forceFill(['system_key' => 'van_salesman'])->save();
            }

            if ($role->wasRecentlyCreated) {
                $role->syncPermissions(Permissions::roleTemplates()['Van Salesman']);
            }

            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null, 'password' => $data['password'],
                'store_id' => $storeId, 'branch_id' => $branch->id,
            ]);
            $user->assignRole($role);

            Warehouse::create([
                'store_id' => $storeId, 'branch_id' => $branch->id, 'name' => "{$user->name}'s van", 'code' => 'VAN-'.$user->id,
                'type' => 'van', 'assigned_user_id' => $user->id, 'is_default' => false, 'is_active' => true,
            ]);

            return $user;
        });
    }

    /**
     * Someone given the Van Salesman role somewhere else (the Users page) gets a van too, so they show on the Van Salesmen
     * page and can be loaded. A van they had before (unlinked when they left the role) is given back rather than duplicated.
     */
    public function ensureVan(User $user): Warehouse
    {
        if ($van = Warehouse::withoutGlobalScopes()->where('type', 'van')->where('assigned_user_id', $user->id)->first()) {
            return $van;
        }

        $old = Warehouse::withoutGlobalScopes()->where('store_id', $user->store_id)->where('type', 'van')
            ->whereNull('assigned_user_id')->where('code', 'VAN-'.$user->id)->first();
        if ($old) {
            $old->forceFill(['assigned_user_id' => $user->id, 'is_active' => true])->save();

            return $old;
        }

        $branchId = $user->branch_id
            ?? (\Illuminate\Support\Facades\Schema::hasTable('user_branches') ? DB::table('user_branches')->where('user_id', $user->id)->value('branch_id') : null)
            ?? Branch::withoutGlobalScopes()->where('store_id', $user->store_id)->where('is_active', true)->orderBy('id')->value('id');
        abort_unless($branchId, 422, 'Add a branch first: a van salesman\'s van belongs to a branch.');

        $code = 'VAN-'.$user->id;
        if (DB::table('warehouses')->where('store_id', $user->store_id)->where('code', $code)->exists()) {
            $code .= '-'.substr((string) time(), -4); // an old, deleted van still holds the usual code
        }

        return Warehouse::withoutGlobalScopes()->create([
            'store_id' => $user->store_id, 'branch_id' => $branchId, 'name' => "{$user->name}'s van", 'code' => $code,
            'type' => 'van', 'assigned_user_id' => $user->id, 'is_default' => false, 'is_active' => true,
        ]);
    }

    /**
     * Gives a card machine to a van salesman for good (until it is taken back): their card and POS-transfer payments go on it
     * whether or not they have stock out. Null takes their machine back.
     */
    public function assignTerminal(User $rep, ?int $terminalId): void
    {
        DB::transaction(function () use ($rep, $terminalId) {
            $van = Warehouse::vanOf($rep->id) ?? throw ValidationException::withMessages(['pos_terminal_id' => 'That user is not a van salesman.']);
            $current = PosTerminal::where('assigned_user_id', $rep->id)->where('keep_with_rep', true)->first();

            if (($current?->id) === $terminalId) {
                return;
            }

            if ($this->openTripFor($rep)) {
                throw ValidationException::withMessages(['pos_terminal_id' => 'This van salesman has stock out. Check them in before changing their card terminal.']);
            }

            $current?->update(['assigned_user_id' => null, 'keep_with_rep' => false]);

            if ($terminalId === null) {
                return;
            }

            $terminal = PosTerminal::lockForUpdate()->find($terminalId) ?? throw ValidationException::withMessages(['pos_terminal_id' => 'That card terminal was not found.']);

            if (! $terminal->is_active) {
                throw ValidationException::withMessages(['pos_terminal_id' => "{$terminal->name} is switched off."]);
            }

            if ($terminal->branch_id && $terminal->branch_id !== $van->branch_id) {
                throw ValidationException::withMessages(['pos_terminal_id' => "{$terminal->name} belongs to another branch."]);
            }

            if ($terminal->assigned_user_id && $terminal->assigned_user_id !== $rep->id) {
                $holder = User::withoutGlobalScopes()->whereKey($terminal->assigned_user_id)->value('name');

                throw ValidationException::withMessages(['pos_terminal_id' => "{$terminal->name} is already with {$holder}."]);
            }

            $terminal->update(['assigned_user_id' => $rep->id, 'keep_with_rep' => true, ...(PosTerminal::hasUsedAt() ? ['used_at' => 'van'] : [])]);
        });
    }

    public function openTripFor(User|int $user): ?Trip
    {
        $id = $user instanceof User ? $user->id : $user;
        $van = Warehouse::vanOf($id);

        return $van ? Trip::withoutGlobalScopes()->where('van_warehouse_id', $van->id)->where('status', 'open')->first() : null;
    }

    /**
     * Puts stock on the van. The first issue opens the trip; later ones top it up.
     *
     * @param  array<int, array{product_id:int, unit_id:int, quantity:int}>  $lines
     */
    public function issue(User $rep, Warehouse $from, array $lines, ?string $note, User $actor, ?int $vehicleId = null, ?int $terminalId = null): Trip
    {
        return DB::transaction(function () use ($rep, $from, $lines, $note, $actor, $vehicleId, $terminalId) {
            $van = Warehouse::vanOf($rep->id) ?? throw ValidationException::withMessages(['rep_id' => 'That user is not a van salesman.']);

            if (! $rep->is_active) {
                throw ValidationException::withMessages(['rep_id' => 'This van salesman’s account is disabled.']);
            }

            if ($from->isVan() || ! $from->is_active) {
                throw ValidationException::withMessages(['from_warehouse_id' => 'Issue stock from an active warehouse.']);
            }

            // Any warehouse of the business may load the van (the person issuing must be able to see it), so a van salesman
            // can be loaded at another branch; the trip stays in his own branch.
            if ($from->store_id !== $van->store_id) {
                throw ValidationException::withMessages(['from_warehouse_id' => 'Issue stock from a warehouse of this business.']);
            }

            if ($vehicleId) {
                $vehicle = Vehicle::lockForUpdate()->find($vehicleId) ?? throw ValidationException::withMessages(['vehicle_id' => 'That vehicle was not found.']);

                if ($vehicle->status !== 'active') {
                    throw ValidationException::withMessages(['vehicle_id' => "{$vehicle->reg_no} is not available (it is in the workshop or retired)."]);
                }

                $busy = Trip::withoutGlobalScopes()->where('vehicle_id', $vehicle->id)->where('status', 'open')->where('van_warehouse_id', '!=', $van->id)->first();

                if ($busy) {
                    throw ValidationException::withMessages(['vehicle_id' => "{$vehicle->reg_no} is already out on trip {$busy->number}."]);
                }
            }

            $trip = Trip::withoutGlobalScopes()->where('van_warehouse_id', $van->id)->where('status', 'open')->lockForUpdate()->first()
                ?? Trip::create([
                    'store_id' => $van->store_id, 'branch_id' => $van->branch_id, 'number' => $this->numbers->next($van->store_id, 'TRP'),
                    'rep_id' => $rep->id, 'van_warehouse_id' => $van->id, 'status' => 'open', 'opened_at' => now(),
                    'opened_by' => $actor->id, 'note' => $note, 'vehicle_id' => $vehicleId,
                ]);

            if ($vehicleId && ! $trip->vehicle_id) {
                $trip->update(['vehicle_id' => $vehicleId]);
            }

            // A machine given to the van salesman permanently goes out with every trip.
            $kept = PosTerminal::where('assigned_user_id', $rep->id)->where('keep_with_rep', true)->value('id');

            if ($terminalId && $kept && $terminalId !== $kept) {
                throw ValidationException::withMessages(['pos_terminal_id' => 'This van salesman already has a card terminal assigned to them. Change it on their profile first.']);
            }

            if ($terminalId ?: $kept) {
                $this->handTerminal($trip, $rep, $van, $terminalId ?: $kept);
            }

            // A top-up joins the trip's last load from the same warehouse, so the van carries one gate pass listing
            // everything it was given (a product already on it has its quantity raised), not a new one per top-up.
            // Only a load given the same day (in the depot's time zone): one from an earlier day stays its own gate pass.
            $tz = \App\Modules\Organization\Models\Store::withoutGlobalScopes()->whereKey($van->store_id)->value('timezone') ?: config('app.timezone');
            $load = $trip->wasRecentlyCreated ? null : TripLoad::where('trip_id', $trip->id)->where('kind', 'issue')
                ->where('warehouse_id', $from->id)->orderByDesc('id')->lockForUpdate()->first();
            if ($load && ! $load->created_at?->copy()->timezone($tz)->isSameDay(now()->timezone($tz))) {
                $load = null;
            }
            if ($load) {
                if ($note && $note !== $load->note) {
                    $load->note = trim(($load->note ? $load->note.' / ' : '').$note);
                }
                $load->topped_up_at = now();
                $load->save();
            } else {
                $load = TripLoad::create([
                    'store_id' => $van->store_id, 'trip_id' => $trip->id, 'kind' => 'issue', 'warehouse_id' => $from->id,
                    'user_id' => $actor->id, 'note' => $note,
                ]);
            }

            foreach ($this->toBaseUnits($lines, 'lines') as $productId => $base) {
                $existing = $load->lines()->where('product_id', $productId)->where('status', 'saleable')->lockForUpdate()->first();
                $existing ? $existing->increment('quantity', $base) : $load->lines()->create(['product_id' => $productId, 'status' => 'saleable', 'quantity' => $base]);

                // Each top-up of a product on the same load is its own pair of movements.
                $n = \App\Modules\Inventory\Models\StockMovement::withoutGlobalScopes()->where('idempotency_key', 'like', "tload:{$load->id}:{$productId}:%out")->count();
                $key = "tload:{$load->id}:{$productId}".($n ? ":t{$n}" : '');
                $meta = ['source' => $load, 'reference' => $trip->number, 'note' => $note, 'user_id' => $actor->id];
                $this->stock->move($from, $productId, StockStatus::SALEABLE, -$base, 'trip_issue', [...$meta, 'idempotency_key' => "{$key}:out"]);
                $this->stock->move($van, $productId, StockStatus::SALEABLE, $base, 'trip_issue', [...$meta, 'idempotency_key' => "{$key}:in"]);

                $line = TripLine::firstOrCreate(['trip_id' => $trip->id, 'product_id' => $productId]);
                $line->increment('issued', $base);
            }

            return $trip;
        });
    }

    /**
     * Takes back stock that was put on the van by mistake (wrong product or too many). Unlike a check-in return it undoes
     * the load: the trip shows it as never issued, and it goes straight back into a warehouse as saleable stock.
     *
     * @param  array<int, array{product_id:int, unit_id:int, quantity:int}>  $lines
     */
    public function unload(int $tripId, Warehouse $to, array $lines, ?string $reason, User $actor): Trip
    {
        return DB::transaction(function () use ($tripId, $to, $lines, $reason, $actor) {
            $trip = Trip::lockForUpdate()->findOrFail($tripId);
            abort_unless($trip->isOpen(), 422, 'This trip is already closed. Use a stock transfer instead.');

            $van = Warehouse::withoutGlobalScopes()->findOrFail($trip->van_warehouse_id);
            if ($to->isVan() || ! $to->is_active || $to->branch_id !== $van->branch_id) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'Choose an active warehouse in the same branch to take the stock back.']);
            }

            $base = $this->toBaseUnits($lines, 'lines');
            $sold = self::soldOnTrip($trip->id, $trip->van_warehouse_id, array_keys($base))->map(fn ($r) => $r->units);

            $load = TripLoad::create([
                'store_id' => $trip->store_id, 'trip_id' => $trip->id, 'kind' => 'unload', 'warehouse_id' => $to->id,
                'user_id' => $actor->id, 'note' => $reason,
            ]);

            $i = 0;
            foreach ($base as $productId => $qty) {
                $line = TripLine::where('trip_id', $trip->id)->where('product_id', $productId)->lockForUpdate()->first();
                $left = $line ? $line->issued - (int) ($sold[$productId] ?? 0) - $line->returned - $line->damaged - $line->shortage : 0;
                $onVan = (int) DB::table('stock_balances')->where('warehouse_id', $van->id)->where('product_id', $productId)->where('status', StockStatus::SALEABLE)->sum('quantity');

                if ($qty > min($left, $onVan)) {
                    $p = \App\Modules\Catalogue\Models\Product::with('units.unit')->find($productId);
                    throw ValidationException::withMessages(["lines.$i.quantity" => sprintf('Only %s of %s is still on the van.', $p ? \App\Support\Qty::text($p, max(0, min($left, $onVan))) : max(0, min($left, $onVan)), $p?->name ?? 'this product')]);
                }

                $load->lines()->create(['product_id' => $productId, 'status' => StockStatus::SALEABLE, 'quantity' => $qty]);
                $meta = ['source' => $load, 'reference' => $trip->number, 'note' => $reason ?? 'Loaded by mistake', 'user_id' => $actor->id];
                $this->stock->move($van, $productId, StockStatus::SALEABLE, -$qty, 'trip_unload', [...$meta, 'idempotency_key' => "tload:{$load->id}:{$productId}:out"]);
                $this->stock->move($to, $productId, StockStatus::SALEABLE, $qty, 'trip_unload', [...$meta, 'idempotency_key' => "tload:{$load->id}:{$productId}:in"]);
                $line->decrement('issued', $qty);
                $i++;
            }

            return $trip->refresh();
        });
    }

    /**
     * Stock coming back from the road. With $close the trip ends: whatever is still on the van is written off as a
     * shortage, and the cash handed in is compared with the cash the van salesman collected.
     *
     * @param  array<int, array{product_id:int, unit_id:int, quantity:int, status?:string}>  $returns
     */
    public function checkIn(int $tripId, ?Warehouse $to, array $returns, bool $close, ?int $cashHandedIn, ?string $note, User $actor, ?int $imprestReturned = null): Trip
    {
        return DB::transaction(function () use ($tripId, $to, $returns, $close, $cashHandedIn, $note, $actor, $imprestReturned) {
            $trip = Trip::lockForUpdate()->findOrFail($tripId);

            abort_unless($trip->isOpen(), 422, 'This trip is already closed.');

            $van = Warehouse::withoutGlobalScopes()->findOrFail($trip->van_warehouse_id);

            if ($returns !== [] && ($to === null || $to->isVan() || ! $to->is_active || $to->branch_id !== $van->branch_id)) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'Choose an active warehouse in the same branch to receive the stock.']);
            }

            $grouped = [];
            foreach ($returns as $r) {
                $status = $r['status'] ?? StockStatus::SALEABLE;
                $grouped[$status][] = $r;
            }

            // The load document is only created if something actually comes off the van.
            $load = null;
            $newLoad = function () use (&$load, $trip, $to, $van, $actor, $note) {
                return $load ??= TripLoad::create([
                    'store_id' => $trip->store_id, 'trip_id' => $trip->id, 'kind' => 'return', 'warehouse_id' => ($to ?? $van)->id,
                    'user_id' => $actor->id, 'note' => $note,
                ]);
            };
            $meta = fn () => ['source' => $newLoad(), 'reference' => $trip->number, 'note' => $note, 'user_id' => $actor->id];

            $damaged = [];

            foreach ($grouped as $status => $rows) {
                foreach ($this->toBaseUnits($rows, 'returns') as $productId => $base) {
                    $line = TripLine::firstOrCreate(['trip_id' => $trip->id, 'product_id' => $productId]);
                    $isDamaged = $status === StockStatus::DAMAGED;
                    $type = $isDamaged ? 'trip_damaged' : 'trip_return';
                    $key = "tload:{$newLoad()->id}:{$productId}:{$status}";

                    $newLoad()->lines()->create(['product_id' => $productId, 'status' => $status, 'quantity' => $base]);
                    $this->stock->move($van, $productId, StockStatus::SALEABLE, -$base, $type, [...$meta(), 'idempotency_key' => "$key:out"]);
                    $this->stock->move($to, $productId, $isDamaged ? StockStatus::DAMAGED : StockStatus::SALEABLE, $base, $type, [...$meta(), 'idempotency_key' => "$key:in"]);

                    if ($isDamaged) {
                        $line->increment('damaged', $base);
                        $damaged[$productId] = $base;
                    } else {
                        $line->increment('returned', $base);
                    }
                }
            }

            if ($damaged) {
                $this->posting->tripLoss($trip->store_id, $trip->branch_id, "Trip {$trip->number}: damaged stock returned", "trip:{$trip->id}:load:{$load->id}:damaged", $load, $damaged, $actor);
            }

            if ($close) {
                $this->closeOut($trip, $van, $newLoad, $cashHandedIn ?? 0, $note, $actor, $imprestReturned);
            }

            return $trip->refresh();
        });
    }

    /** What the van salesman should hand in: cash they took since the trip began, less any payments voided. */
    public function cashExpected(Trip $trip): int
    {
        $collected = (int) SalePayment::withoutGlobalScopes()
            ->where('store_id', $trip->store_id)->where('received_by', $trip->rep_id)
            ->where('method', 'cash')->whereNull('voided_at')
            ->where('paid_at', '>=', $trip->opened_at)
            ->when($trip->closed_at, fn ($q, $at) => $q->where('paid_at', '<=', $at))
            ->sum('amount');

        // Running costs come out of the driver's imprest, never out of the sales they collect. Cash handed back to a
        // customer for goods returned onto the van came out of the van salesman's takings.
        return $collected - $this->cashRefunded($trip);
    }

    /** Cash paid back to customers for goods returned onto this trip's van. */
    public function cashRefunded(Trip $trip): int
    {
        return (int) DB::table('sale_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('s.trip_id', $trip->id)->where('r.warehouse_id', $trip->van_warehouse_id)->where('r.refund_method', 'cash')->sum('r.refunded');
    }

    private function imprestBlock(Trip $trip): array
    {
        $items = \App\Modules\Fleet\Models\Imprest::withoutGlobalScopes()->with('issuer:id,name')->where('trip_id', $trip->id)->orderBy('id')->get();
        $now = $this->imprest->summary($trip);

        return [
            ...($trip->isOpen() ? $now : [
                'issued' => (int) $trip->imprest_issued, 'spent' => (int) $trip->imprest_spent,
                'balance' => (int) $trip->imprest_issued - (int) $trip->imprest_spent,
                'returned' => (int) $trip->imprest_returned, 'reimbursed' => (int) $trip->imprest_reimbursed, 'unreturned' => (int) $trip->imprest_unreturned,
            ]),
            'items' => $items->map(fn ($i) => [
                'id' => $i->id, 'number' => $i->number, 'amount' => $i->amount, 'method' => $i->method, 'status' => $i->status,
                'note' => $i->note, 'at' => $i->created_at, 'by' => $i->issuer?->name,
            ])->values(),
        ];
    }

    /** What the van salesman's phone has not sent yet, and what the server turned down. A trip should not close over either. */
    public function syncState(Trip $trip): array
    {
        return [
            'pending' => (int) $trip->device_pending, 'seen_at' => $trip->device_seen_at,
            'issues' => SyncIssue::withoutGlobalScopes()->where('trip_id', $trip->id)->where('status', 'open')->count(),
        ];
    }

    /** Expenses paid in cash on this trip before imprest existed. Kept for old trips; new expenses use the imprest. */
    public function cashSpent(Trip $trip): int
    {
        return (int) Expense::withoutGlobalScopes()->where('trip_id', $trip->id)->where('method', 'cash')->where('status', 'posted')->sum('amount');
    }

    /** Everything the trip screens show: per-product loaded/sold/back, sales, money, and the load history. */
    public function report(Trip $trip): array
    {
        $trip->loadMissing(['rep:id,name,phone', 'van:id,name', 'vehicle:id,reg_no,nickname,type', 'terminal:id,name,provider']);

        // Sold, less anything customers handed back onto the van: that stock is on the van again.
        $sold = self::soldOnTrip($trip->id, $trip->van_warehouse_id);

        $tripLines = TripLine::with('product:id,name,sku,size_label,sells_single')->where('trip_id', $trip->id)->get();

        // Base unit and biggest pack per product, so quantities can read "3 Crates + 4 Bottles" on screen.
        $packs = ProductUnit::with('unit:id,name')->whereIn('product_id', $tripLines->pluck('product_id'))->where('is_active', true)->get()->groupBy('product_id');

        $regular = \App\Support\Qty::regularIds($tripLines->pluck('product_id')->all());

        $lines = $tripLines->map(function (TripLine $l) use ($sold, $packs, $regular) {
            $reg = isset($regular[$l->product_id]);
            $units = (int) ($sold[$l->product_id]->units ?? 0);
            $mine = $packs[$l->product_id] ?? collect();
            $base = $mine->firstWhere('is_base', true);
            $all = $mine->where('is_base', false)->where('is_group', false)->sortByDesc('factor')->values();
            $big = $all->first();

            return [
                'product_id' => $l->product_id, 'name' => $l->product?->name, 'sku' => $l->product?->sku, 'size_label' => $l->product?->size_label,
                'base_unit' => $reg ? null : $base?->unit?->name, 'base_unit_id' => $base?->unit_id, 'pack' => $big ? \App\Support\Qty::pack(['name' => $big->unit?->name, 'factor' => $big->factor], $reg) : null,
                // Every variation, biggest first, so stock reads "3 Larges + 1 Small" and can be counted back in them.
                'packs' => $all->map(fn ($u) => \App\Support\Qty::pack(['name' => $u->unit?->name, 'factor' => $u->factor, 'unit_id' => $u->unit_id], $reg))->all(),
                'base_sold' => $all->isEmpty() || (bool) ($l->product?->sells_single ?? true),
                'issued' => $l->issued, 'sold' => $units, 'revenue' => (int) ($sold[$l->product_id]->revenue ?? 0), 'customer_returns' => (int) ($sold[$l->product_id]->back ?? 0),
                'returned' => $l->returned, 'damaged' => $l->damaged, 'shortage' => $l->shortage,
                'with_rep' => max(0, $l->issued - $units - $l->returned - $l->damaged - $l->shortage),
            ];
        })->sortBy('name')->values();

        $sales = Sale::withoutGlobalScopes()->where('trip_id', $trip->id)->with('customer:id,name')->orderByDesc('sold_at')->orderByDesc('id')->get();
        $done = $sales->where('status', 'completed');

        $methods = SalePayment::withoutGlobalScopes()->whereIn('sale_id', $sales->pluck('id'))->whereNull('voided_at')
            ->groupBy('method')->selectRaw('method, SUM(amount) as total')->pluck('total', 'method');

        $loads = TripLoad::with(['lines.product:id,name', 'warehouse:id,name', 'user:id,name'])->where('trip_id', $trip->id)->orderBy('id')->get();

        return [
            'trip' => $trip->only(['id', 'number', 'status', 'opened_at', 'closed_at', 'note', 'close_note', 'branch_id', 'van_warehouse_id']),
            'rep' => $trip->rep, 'van' => $trip->van, 'vehicle' => $trip->vehicle, 'terminal' => $trip->terminal,
            'lines' => $lines,
            'totals' => [
                'issued' => (int) $lines->sum('issued'), 'sold' => (int) $lines->sum('sold'), 'with_rep' => (int) $lines->sum('with_rep'),
                'returned' => (int) $lines->sum('returned'), 'damaged' => (int) $lines->sum('damaged'), 'shortage' => (int) $lines->sum('shortage'),
            ],
            'money' => [
                'orders' => $done->count(), 'sales' => (int) $done->sum('total'), 'collected' => (int) $done->sum('amount_paid'),
                // Goods customers brought back on this trip's sales, and the cash handed back to them from the van.
                'returned' => (int) $done->sum('returned_total'), 'cash_refunded' => $this->cashRefunded($trip),
                'on_credit' => (int) $done->sum('balance_due'),
                'cash' => (int) ($methods['cash'] ?? 0), 'transfer' => (int) ($methods['transfer'] ?? 0), 'pos' => (int) ($methods['pos'] ?? 0),
                'cash_spent' => $trip->isOpen() ? $this->cashSpent($trip) : (int) Expense::withoutGlobalScopes()->where('trip_id', $trip->id)->where('method', 'cash')->where('status', 'posted')->sum('amount'),
                'cash_expected' => $trip->isOpen() ? $this->cashExpected($trip) : $trip->cash_expected,
                'cash_handed_in' => $trip->cash_handed_in, 'cash_variance' => $trip->cash_variance,
            ],
            'sales' => $sales->take(100)->map(fn (Sale $s) => [
                'id' => $s->id, 'number' => $s->number, 'sold_at' => $s->sold_at, 'status' => $s->status, 'payment_status' => $s->payment_status,
                'total' => $s->total, 'amount_paid' => $s->amount_paid, 'balance_due' => $s->balance_due, 'customer' => $s->customer?->name,
            ])->values(),
            'sync' => $this->syncState($trip),
            'imprest' => $this->imprestBlock($trip),
            'expenses' => Expense::withoutGlobalScopes()->with('category:id,name')->where('trip_id', $trip->id)->orderByDesc('id')->get()->map(fn (Expense $e) => [
                'id' => $e->id, 'number' => $e->number, 'category' => $e->category?->name, 'amount' => $e->amount, 'method' => $e->method,
                'paid_to' => $e->paid_to, 'description' => $e->description, 'status' => $e->status, 'date' => $e->expense_date->toDateString(),
            ])->values(),
            'loads' => $loads->map(fn (TripLoad $l) => [
                'id' => $l->id, 'kind' => $l->kind, 'at' => $l->created_at, 'topped_up_at' => $l->topped_up_at ?? null, 'by' => $l->user?->name, 'warehouse' => $l->warehouse?->name, 'note' => $l->note,
                'lines' => $l->lines->map(fn ($x) => ['product' => $x->product?->name, 'status' => $x->status, 'quantity' => $x->quantity])->values(),
            ])->values(),
        ];
    }

    /**
     * Hands a card machine to the van salesman for this trip. From then on their card (and POS-transfer) payments go on that
     * machine, and nobody else can use it. Any other machine they were carrying is released.
     */
    private function handTerminal(Trip $trip, User $rep, Warehouse $van, int $terminalId): void
    {
        $terminal = PosTerminal::lockForUpdate()->find($terminalId) ?? throw ValidationException::withMessages(['pos_terminal_id' => 'That card terminal was not found.']);

        if (! $terminal->is_active) {
            throw ValidationException::withMessages(['pos_terminal_id' => "{$terminal->name} is switched off."]);
        }

        if ($terminal->branch_id && $terminal->branch_id !== $van->branch_id) {
            throw ValidationException::withMessages(['pos_terminal_id' => "{$terminal->name} belongs to another branch."]);
        }

        if ($terminal->assigned_user_id && $terminal->assigned_user_id !== $rep->id) {
            $holder = User::withoutGlobalScopes()->whereKey($terminal->assigned_user_id)->value('name');

            throw ValidationException::withMessages(['pos_terminal_id' => "{$terminal->name} is already with {$holder}."]);
        }

        PosTerminal::where('assigned_user_id', $rep->id)->where('keep_with_rep', false)->where('id', '!=', $terminal->id)->update(['assigned_user_id' => null]);
        $terminal->update(['assigned_user_id' => $rep->id, ...(PosTerminal::hasUsedAt() ? ['used_at' => 'van'] : [])]);
        $trip->update(['pos_terminal_id' => $terminal->id]);
    }

    /** The machine comes back when the trip closes. */
    private function releaseTerminal(Trip $trip): void
    {
        if ($trip->pos_terminal_id) {
            PosTerminal::withoutGlobalScopes()->whereKey($trip->pos_terminal_id)->where('assigned_user_id', $trip->rep_id)->where('keep_with_rep', false)->update(['assigned_user_id' => null]);
        }
    }

    private function closeOut(Trip $trip, Warehouse $van, \Closure $newLoad, int $cashHandedIn, ?string $note, User $actor, ?int $imprestReturned = null): void
    {
        $left = StockBalance::withoutGlobalScopes()->where('warehouse_id', $van->id)->where('status', StockStatus::SALEABLE)
            ->where('quantity', '>', 0)->lockForUpdate()->pluck('quantity', 'product_id');

        $short = [];

        foreach ($left as $productId => $qty) {
            $line = TripLine::firstOrCreate(['trip_id' => $trip->id, 'product_id' => $productId]);
            $load = $newLoad();

            $load->lines()->create(['product_id' => $productId, 'status' => 'shortage', 'quantity' => $qty]);
            $this->stock->move($van, $productId, StockStatus::SALEABLE, -$qty, 'trip_shortage', [
                'source' => $load, 'reference' => $trip->number, 'note' => 'Not returned at check-in', 'user_id' => $actor->id,
                'idempotency_key' => "tload:{$load->id}:{$productId}:shortage",
            ]);
            $line->increment('shortage', $qty);
            $short[$productId] = $qty;
        }

        if ($short) {
            $this->posting->tripLoss($trip->store_id, $trip->branch_id, "Trip {$trip->number}: stock not returned", "trip:{$trip->id}:shortage", $trip, $short, $actor);
        }

        $this->chargeShortages($trip, $short, $actor);

        $this->imprest->settle($trip, $imprestReturned, $actor);

        $expected = $this->cashExpected($trip->setAttribute('closed_at', now()));

        $this->releaseTerminal($trip);

        $trip->update([
            'status' => 'closed', 'closed_at' => now(), 'closed_by' => $actor->id, 'close_note' => $note,
            'cash_expected' => $expected, 'cash_handed_in' => $cashHandedIn, 'cash_variance' => $cashHandedIn - $expected,
        ]);
    }

    /**
     * Stock a van salesman did not bring back is charged to them: one PENDING staff charge per product, at today's selling
     * price, for the manager to approve (or reject) and for payroll to recover. Nothing is charged when the van salesman has
     * no staff record linked to their login; the loss then simply stays with the business.
     *
     * @param  array<int, int>  $short  product_id => base units
     */
    private function chargeShortages(Trip $trip, array $short, User $actor): void
    {
        $employee = $short ? \App\Modules\Hr\Models\Employee::withoutGlobalScopes()->where('store_id', $trip->store_id)->where('user_id', $trip->rep_id)->where('status', 'active')->first() : null;

        if (! $employee) {
            return;
        }

        $effective = app(\App\Modules\Catalogue\Services\PriceResolver::class)->effective()->keyBy('product_unit_id');
        $charges = app(\App\Modules\Hr\Services\StaffChargeService::class);

        foreach ($short as $productId => $qty) {
            $product = \App\Modules\Catalogue\Models\Product::withoutGlobalScopes()->find($productId);
            $base = ProductUnit::where('product_id', $productId)->where('is_base', true)->first();
            $price = $base && isset($effective[$base->id]) ? \App\Support\Money::kobo($effective[$base->id]['price']) : 0;

            if ($price < 1) {
                continue;   // no selling price to charge at; the manager can raise a charge by hand
            }

            $charges->create($employee, [
                'reason' => 'shortage', 'product_id' => $productId, 'quantity' => $qty, 'unit_amount' => $price,
                'description' => "Trip {$trip->number}: {$qty} x ".($product?->name ?? 'product').' not returned at check-in',
                'incident_on' => now()->toDateString(),
            ], $actor);
        }
    }

    /**
     * Turns {product, unit, quantity} rows into base units per product, merging repeats.
     *
     * @return array<int, int> product_id => base units
     */
    private function toBaseUnits(array $rows, string $field): array
    {
        $out = [];

        foreach ($rows as $i => $row) {
            $unit = ProductUnit::where('product_id', $row['product_id'])->where('unit_id', $row['unit_id'])->where('is_active', true)->first()
                ?? throw ValidationException::withMessages(["$field.$i.unit_id" => 'That product is not sold in that unit.']);

            $out[$row['product_id']] = ($out[$row['product_id']] ?? 0) + $row['quantity'] * $unit->factor;
        }

        return $out;
    }
}
