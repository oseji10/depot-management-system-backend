<?php

namespace App\Modules\Sales\Services;

use App\Models\User;
use App\Modules\Accounting\Services\FiscalPeriods;
use App\Modules\Accounting\Services\InventoryCosting;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Containers\Services\ContainerService;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Catalogue\Services\PriceResolver;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\Inventory\Services\DocumentNumber;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Inventory\Support\StockStatus;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Sales\Models\Customer;
use App\Modules\Sales\Models\MixLayout;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SalePayment;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Validation\ValidationException;

/**
 * Selling is ONE transaction: stock leaves the warehouse, the cost of it is taken out of inventory, the sale and its
 * payments are booked, and the customer's balance moves. If any step fails (not enough stock, credit limit, closed
 * period) nothing happens at all.
 *
 * Prices always come from the price lists on the server. Charging less than the list price needs sales.discount.
 * Amounts are integer kobo.
 */
class SaleService
{
    public function __construct(
        private \App\Modules\Catalogue\Services\BundleStock $bundles,
        private StockService $stock,
        private InventoryCosting $costing,
        private SalesPosting $posting,
        private PriceResolver $prices,
        private DocumentNumber $numbers,
        private FiscalPeriods $periods,
        private ContainerService $containers,
    ) {
    }

    /**
     * @param  array{warehouse_id:int, customer_id?:?int, channel?:string, note?:?string, client_ref?:?string,
     *               lines:array<int, array{product_id:int, unit_id:int, quantity:int, unit_price?:?int}>,
     *               empties_returned?:array<int, array{container_type_id:int, quantity:int}>,
     *               payments?:array<int, array{method:string, amount:int, reference?:?string}>}  $data
     * @param  array{offline?:bool, sold_at?:?string, snapshot_at?:?string, reprice?:bool}  $opts
     *         Sales rung up on a phone with no signal arrive later. They keep the time they were made, are priced from what
     *         the phone showed (see priceLines), and carry offline = true so the books can tell.
     */
    public function create(array $data, User $actor, array $opts = []): Sale
    {
        return DB::transaction(function () use ($data, $actor, $opts) {
            $warehouse = Warehouse::where('is_active', true)->findOrFail($data['warehouse_id']);
            $storeId = $warehouse->store_id;

            if (($ref = $data['client_ref'] ?? null) && ($existing = Sale::withoutGlobalScopes()->where('store_id', $storeId)->where('client_ref', $ref)->first())) {
                return $existing;   // a retried request: hand back the sale that was already made
            }

            // A sale a van salesman forgot to enter can be recorded for him at the depot (opts['as'] = the van salesman): it
            // is his sale on his trip, and money he took counts as his; only who typed it in differs.
            $seller = $opts['as'] ?? $actor;
            $trip = $this->tripFor($warehouse, $seller, $opts);
            $offline = (bool) ($opts['offline'] ?? false);

            // Card payments must say which machine took them; transfers say where the money went.
            $data['payments'] = array_map(fn ($p) => $this->preparePayment($p, $warehouse->branch_id, $seller, $storeId, $offline), $data['payments'] ?? []);

            $lines = $this->assertMixes($this->priceLines($data['lines'], $actor, $opts), $storeId);
            $soldAt = $this->soldAt($opts, $trip, $storeId);
            $subtotal = array_sum(array_column($lines, 'list_total'));
            $charged = array_sum(array_column($lines, 'line_total'));

            // A discount can be given two ways, and they add up. Taking it off a product changes what that line
            // costs; taking it off the purchase is one amount off the bill, the way a depot settles a round figure
            // with a regular. The bill is what posts to the ledger, so the whole-purchase amount comes off here and
            // the two together are what the receipt shows as the discount.
            $offPurchase = $this->discountOffPurchase($data, $charged, $actor, $opts);
            $total = $charged - $offPurchase;
            $paid = array_sum(array_column($data['payments'] ?? [], 'amount'));

            if ($total <= 0) {
                throw ValidationException::withMessages(['lines' => 'A sale must have a value above zero. Use a stock adjustment for free issues.']);
            }

            // Container deposits are charged on top of the goods, so the customer owes total + deposit.
            $customer = $data['customer_id'] ?? null ? Customer::lockForUpdate()->find($data['customer_id']) : null;
            $plan = $this->containers->plan(
                $this->containers->required($lines),
                collect($data['empties_returned'] ?? [])->mapWithKeys(fn ($r) => [(int) $r['container_type_id'] => (int) $r['quantity']])->all(),
                $customer, $storeId,
            );
            $deposit = $plan['deposit'];

            if ($paid > $total + $deposit) {
                throw ValidationException::withMessages(['payments' => 'The payments add up to more than the amount due.']);
            }

            $due = $total + $deposit - $paid;
            // Off the back of a van, a paid-up sale may be to a passer-by with no record of their own.
            $customer = $this->customerFor($data['customer_id'] ?? null, $due, $storeId,
                (bool) ($opts['skip_credit_limit'] ?? false), $warehouse->type === 'van');

            $sale = Sale::create([
                'store_id' => $storeId, 'branch_id' => $warehouse->branch_id, 'warehouse_id' => $warehouse->id, 'trip_id' => $trip?->id,
                'customer_id' => $customer?->id, 'number' => $this->numbers->next($storeId, 'SAL'),
                'client_ref' => $ref, 'offline' => (bool) ($opts['offline'] ?? false), 'synced_at' => ($opts['offline'] ?? false) ? now() : null, 'channel' => $data['channel'] ?? 'counter', 'status' => 'completed',
                'payment_status' => $due === 0 ? 'paid' : ($paid === 0 ? 'unpaid' : 'partial'),
                // Goods that leave with money still owing wait for someone to agree to the credit. The sale is done
                // and the stock has gone; this is the depot's own sign-off, not a gate at the counter.
                // Credit sales no longer wait on anyone. The approval step put every credit sale in a queue that
                // nobody was watching, so the goods went out and the sale sat unapproved; selling on credit is the
                // thing the depot needs to be able to do, and the credit limit is what holds it in check.
                'approval_status' => 'approved',
                'sold_at' => $soldAt, 'subtotal' => $subtotal, 'discount_total' => $subtotal - $total, 'total' => $total, 'deposit_total' => $deposit,
                'amount_paid' => $paid, 'balance_due' => $due, 'created_by' => $seller->id,
                'note' => $seller->id !== $actor->id ? trim(($data['note'] ?? '').' (Recorded at the depot by '.$actor->name.')') : ($data['note'] ?? null),
            ]);
            $this->dropLeftovers($sale);

            $cogs = 0;

            foreach ($lines as $line) {
                $base = $line['quantity'] * $line['factor'];

                $this->bundles->move($warehouse, $line['product_id'], StockStatus::SALEABLE, -$base, 'sale', [
                    'source' => $sale, 'reference' => $sale->number, 'user_id' => $actor->id,
                    'idempotency_key' => "sale:{$sale->id}:{$sale->number}:{$line['product_id']}:{$line['unit_id']}:{$line['index']}",
                    // Only ever set by the command that posts sales stranded on a phone, where the goods left the van
                    // days ago and the van has since been checked in empty. The shortfall is meant to show.
                    ...(($opts['allow_negative_stock'] ?? false) ? ['allow_negative' => true] : []),
                ], $line['unit_id']);

                $cost = $this->bundles->issue($storeId, $line['product_id'], $base, $line['unit_id']);
                $cogs += $cost;

                // More of a product already on the sale (same variation, same price) goes on its line, not a new one.
                $same = empty($line['mix_group']) ? $sale->lines()->where('product_id', $line['product_id'])->where('unit_id', $line['unit_id'])
                    ->where('unit_price', $line['unit_price'])->where('list_price', $line['list_price'])->whereNull('mix_group')->lockForUpdate()->first() : null;
                if ($same) {
                    $same->update(['quantity' => $same->quantity + $line['quantity'], 'line_total' => $same->line_total + $line['line_total'], 'cost_total' => $same->cost_total + $cost]);
                } else {
                    $sale->lines()->create([
                        'store_id' => $storeId, 'product_id' => $line['product_id'], 'unit_id' => $line['unit_id'], 'factor' => $line['factor'],
                        'quantity' => $line['quantity'], 'list_price' => $line['list_price'], 'unit_price' => $line['unit_price'],
                        'line_total' => $line['line_total'], 'cost_total' => $cost,
                        'mix_layout_id' => $line['mix_layout_id'], 'mix_group' => $line['mix_group'], 'mix_label' => $line['mix_label'] ?? null,
                    ]);
                }
            }

            $sale->update(['cogs_total' => $cogs]);
            $this->posting->sale($sale, $actor);
            $this->containers->recordSale($sale, $plan, $customer, $actor);

            foreach ($data['payments'] ?? [] as $p) {
                $this->record($sale, $p, $actor, $soldAt, $seller);
            }

            return $sale;
        });
    }

    /**
     * Adds items that were left off a sale. Stock comes out of the sale's own warehouse (or van) now, the extra value goes
     * on the sale, and it is booked as its own entry so voiding the sale still undoes everything. What is not paid now is
     * owed on the customer's account. On a van sale the money is the van salesman's (his cash to hand in, his machine).
     *
     * @param  array{lines: array, payments?: array, note?: ?string}  $data
     */
    public function addLines(int $saleId, array $data, User $actor): Sale
    {
        return DB::transaction(function () use ($saleId, $data, $actor) {
            $sale = Sale::lockForUpdate()->findOrFail($saleId);
            abort_unless($sale->status === 'completed', 422, 'A voided sale cannot be changed.');
            abort_if(str_starts_with((string) $sale->client_ref, \App\Support\Imports\OrderImporter::REF), 422, 'This order was imported as history and cannot be changed.');

            $warehouse = Warehouse::withoutGlobalScopes()->findOrFail($sale->warehouse_id);
            $storeId = $sale->store_id;
            $seller = $actor;
            if ($warehouse->isVan()) {
                $trip = $sale->trip_id ? Trip::withoutGlobalScopes()->find($sale->trip_id) : null;
                abort_unless($trip && $trip->isOpen(), 422, 'This van has already been checked in, so its stock is closed. Correct it with a stock adjustment instead.');
                $seller = User::withoutGlobalScopes()->findOrFail($trip->rep_id);
            }

            $payments = array_map(fn ($p) => $this->preparePayment($p, $sale->branch_id, $seller, $storeId), $data['payments'] ?? []);
            $lines = $this->assertMixes($this->priceLines($data['lines'], $actor), $storeId);
            $listAdd = array_sum(array_column($lines, 'list_total'));
            $add = array_sum(array_column($lines, 'line_total'));
            if ($add <= 0) {
                throw ValidationException::withMessages(['lines' => 'The items added must have a value above zero.']);
            }

            $customer = $sale->customer_id ? Customer::lockForUpdate()->find($sale->customer_id) : null;
            $plan = $this->containers->plan($this->containers->required($lines), [], $customer, $storeId);
            $deposit = $plan['deposit'];
            $paid = array_sum(array_column($payments, 'amount'));
            if ($paid > $add + $deposit) {
                throw ValidationException::withMessages(['payments' => sprintf('The payment is more than the items added (%s).', number_format(($add + $deposit) / 100, 2))]);
            }
            $owed = $add + $deposit - $paid;
            if ($owed > 0) {
                if (! $customer) {
                    throw ValidationException::withMessages(['payments' => 'This sale is to a walk-in customer, so the added items must be paid now. Or change the sale to the customer first.']);
                }
                $owing = Customer::outstanding([$customer->id])[$customer->id] ?? 0;
                if ($customer->credit_limit > 0 && $owing + $owed > $customer->credit_limit) {
                    throw ValidationException::withMessages(['payments' => sprintf('%s owes %s and the credit limit is %s. Take more payment now or raise the limit.',
                        $customer->name, number_format($owing / 100, 2), number_format($customer->credit_limit / 100, 2))]);
                }
            }

            $tag = 'add'.now()->format('YmdHis').\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(4));
            $cogs = 0;
            foreach ($lines as $line) {
                $base = $line['quantity'] * $line['factor'];
                $this->bundles->move($warehouse, $line['product_id'], StockStatus::SALEABLE, -$base, 'sale', [
                    'source' => $sale, 'reference' => $sale->number, 'user_id' => $actor->id, 'note' => 'Added to the sale afterwards',
                    'idempotency_key' => "sale:{$sale->id}:{$sale->number}:{$tag}:{$line['product_id']}:{$line['unit_id']}:{$line['index']}",
                ], $line['unit_id']);
                $cost = $this->bundles->issue($storeId, $line['product_id'], $base, $line['unit_id']);
                $cogs += $cost;
                // More of a product already on the sale (same variation, same price) goes on its line, not a new one.
                $same = empty($line['mix_group']) ? $sale->lines()->where('product_id', $line['product_id'])->where('unit_id', $line['unit_id'])
                    ->where('unit_price', $line['unit_price'])->where('list_price', $line['list_price'])->whereNull('mix_group')->lockForUpdate()->first() : null;
                if ($same) {
                    $same->update(['quantity' => $same->quantity + $line['quantity'], 'line_total' => $same->line_total + $line['line_total'], 'cost_total' => $same->cost_total + $cost]);
                } else {
                    $sale->lines()->create([
                        'store_id' => $storeId, 'product_id' => $line['product_id'], 'unit_id' => $line['unit_id'], 'factor' => $line['factor'],
                        'quantity' => $line['quantity'], 'list_price' => $line['list_price'], 'unit_price' => $line['unit_price'],
                        'line_total' => $line['line_total'], 'cost_total' => $cost,
                        'mix_layout_id' => $line['mix_layout_id'], 'mix_group' => $line['mix_group'], 'mix_label' => $line['mix_label'] ?? null,
                    ]);
                }
            }

            $before = $sale->only(['total', 'balance_due']);
            $due = $sale->balance_due + $add + $deposit;
            $sale->update([
                'subtotal' => $sale->subtotal + $listAdd, 'discount_total' => $sale->discount_total + ($listAdd - $add), 'total' => $sale->total + $add,
                'deposit_total' => $sale->deposit_total + $deposit, 'cogs_total' => $sale->cogs_total + $cogs, 'balance_due' => $due,
                'payment_status' => $due <= 0 ? 'paid' : ($sale->amount_paid > 0 ? 'partial' : 'unpaid'),
            ]);
            $this->posting->saleAddition($sale, $tag, $add, $deposit, $cogs, $actor);
            $this->containers->recordSale($sale, $plan, $customer, $actor);

            foreach ($payments as $p) {
                $this->record($sale->refresh(), $p, $actor, null, $seller);
            }

            \App\Support\Auditing\AuditLogger::record('sale.items_added', $sale, $before, [
                'total' => $sale->refresh()->total, 'balance_due' => $sale->balance_due, 'added' => $add, 'note' => $data['note'] ?? null,
                'lines' => array_map(fn ($l) => ['product_id' => $l['product_id'], 'unit_id' => $l['unit_id'], 'quantity' => $l['quantity'], 'line_total' => $l['line_total']], $lines),
            ], $actor);

            return $sale;
        });
    }

    /** Money received later against a sale that was not fully paid. */
    public function addPayment(int $saleId, array $payment, User $actor): Sale
    {
        return DB::transaction(function () use ($saleId, $payment, $actor) {
            $sale = Sale::lockForUpdate()->findOrFail($saleId);

            abort_unless($sale->status === 'completed', 422, 'A voided sale cannot take payments.');
            abort_if($sale->balance_due <= 0, 422, 'This sale is already fully paid.');

            if ($payment['amount'] > $sale->balance_due) {
                throw ValidationException::withMessages(['amount' => sprintf('Only %s is still owed on this sale.', number_format($sale->balance_due / 100, 2))]);
            }

            $this->record($sale, $this->preparePayment($payment, $sale->branch_id, $actor, $sale->store_id), $actor);

            return $sale;
        });
    }

    /**
     * Settles what a payment line needs before it is saved.
     *  card      -> the machine that took it
     *  transfer  -> where the money went: transfer_to 'pos' (the carried or chosen machine's own account) or 'account' (any
     *               account from the list). Phones on an older version send no destination; those fall back to the Bank account.
     *  cash      -> nothing extra
     */
    private function preparePayment(array $p, ?int $branchId, User $actor, int $storeId, bool $offline = false): array
    {
        $none = ['pos_terminal_id' => null, 'transfer_to' => null, 'account_id' => null];
        $method = $p['method'] ?? null;

        if ($method === 'pos') {
            return [...$p, ...$none, 'pos_terminal_id' => $this->terminalFor($p, $branchId, $actor, $storeId, $offline)];
        }

        if ($method !== 'transfer' || empty($p['transfer_to'])) {
            return [...$p, ...$none];
        }

        if ($p['transfer_to'] === 'pos') {
            $terminal = $this->terminalFor([...$p, 'method' => 'pos'], $branchId, $actor, $storeId, $offline)
                ?? throw ValidationException::withMessages(['payments' => 'No POS terminal is set up to receive transfers. Choose another account.']);

            return [...$p, ...$none, 'transfer_to' => 'pos', 'pos_terminal_id' => $terminal,
                'account_id' => PosTerminal::withoutGlobalScopes()->whereKey($terminal)->value('account_id')];
        }

        $account = \App\Modules\Accounting\Models\Account::withoutGlobalScopes()->where('store_id', $storeId)->where('type', 'asset')->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('role')->orWhere('role', 'bank'))->whereKey($p['account_id'] ?? 0)->value('id')
            ?? throw ValidationException::withMessages(['payments' => 'Choose the account the transfer was paid into.']);

        return [...$p, ...$none, 'transfer_to' => 'account', 'account_id' => $account];
    }

    /**
     * The card machine behind a card payment. Required whenever the depot has machines set up for this branch and user,
     * so every card payment can be matched to a machine's settlement. Other payment methods carry no machine.
     */
    private function terminalFor(array $p, ?int $branchId, User $actor, int $storeId, bool $offline = false): ?int
    {
        if (($p['method'] ?? null) !== 'pos') {
            return null;
        }

        $usable = PosTerminal::withoutGlobalScopes()->where('store_id', $storeId)->usableAt($branchId, $actor->id);

        if ($id = $p['pos_terminal_id'] ?? null) {
            if ($found = (clone $usable)->whereKey($id)->value('id')) {
                return $found;
            }

            // A sale coming up from a phone names the machine that actually took the money, days or weeks ago. By
            // now that machine may have been handed to someone else, moved to another counter or retired, so it is
            // no longer one this man could choose today — but it is still the machine the customer paid on, and
            // that is what the books need. The sale keeps it. Only a machine that is not the depot's at all is
            // dropped, and then the payment is recorded without one rather than the sale being lost.
            if ($offline) {
                return PosTerminal::withoutGlobalScopes()->where('store_id', $storeId)->whereKey($id)->value('id');
            }

            throw ValidationException::withMessages(['payments' => 'That card terminal is not available for this sale.']);
        }

        // A van salesman carrying a machine does not choose: it is the one they were handed.
        if ((clone $usable)->where('assigned_user_id', $actor->id)->exists()) {
            return (clone $usable)->where('assigned_user_id', $actor->id)->value('id');
        }

        if ($usable->exists()) {
            // A sale coming up from a phone is one that already happened: the customer paid at the roadside and
            // drove off. Refusing it because nobody can be asked which machine took the money loses a real sale and
            // leaves the van salesman holding a receipt the depot has never heard of. It is recorded without a
            // machine instead, and shows on the day's card takings as needing one. A van salesman who carries his
            // own machine never reaches this: his is picked above.
            if ($offline) {
                return null;
            }

            throw ValidationException::withMessages(['payments' => 'Choose which card terminal took the card payment.']);
        }

        return null;
    }

    /**
     * A sale that has just been made has no lines or payments yet. Any already filed under its id belong to an older sale
     * that was removed from the database directly (its id was then given out again), and would otherwise show on this
     * sale and its receipt. They are dropped.
     */
    private function dropLeftovers(Sale $sale): void
    {
        $lines = DB::table('sale_lines')->where('sale_id', $sale->id)->delete();
        $payments = DB::table('sale_payments')->where('sale_id', $sale->id)->delete();
        if ($lines || $payments) {
            \Illuminate\Support\Facades\Log::warning("Sale {$sale->number} (id {$sale->id}) was given an id still used by {$lines} line(s) and {$payments} payment(s) of a removed sale. They were dropped. Run `php artisan sales:repair-reused-ids` to check the rest.");
        }
    }

    /** Cancels a sale: the goods go back on the shelf and every journal is reversed. The sale stays on record, marked void. */
    public function void(int $saleId, string $reason, User $actor): Sale
    {
        return DB::transaction(function () use ($saleId, $reason, $actor) {
            $sale = Sale::with(['lines', 'payments'])->lockForUpdate()->findOrFail($saleId);

            abort_unless($sale->status === 'completed', 422, 'This sale is already void.');
            abort_if(str_starts_with((string) $sale->client_ref, \App\Support\Imports\OrderImporter::REF), 422, 'This order was imported from your previous system as history. It never moved stock or posted to the books, so it cannot be voided here.');
            abort_if(
                $sale->trip_id && Trip::withoutGlobalScopes()->whereKey($sale->trip_id)->where('status', 'closed')->exists(),
                422, 'This sale belongs to a trip that is already checked in. Correct the stock with an adjustment instead.',
            );

            $warehouse = Warehouse::withoutGlobalScopes()->findOrFail($sale->warehouse_id);

            foreach ($sale->lines as $line) {
                $this->bundles->move($warehouse, $line->product_id, StockStatus::SALEABLE, $line->quantity * $line->factor, 'sale_void', [
                    'source' => $sale, 'reference' => $sale->number, 'note' => "Void: {$reason}", 'user_id' => $actor->id,
                    'idempotency_key' => "sale:{$sale->id}:line:{$line->id}:void",
                ], $line->unit_id);
            }

            $this->posting->reverse($sale, $actor, $reason);
            $this->containers->reverseSale($sale, $actor);

            $sale->payments()->whereNull('voided_at')->update(['voided_at' => now()]);
            $sale->update([
                'status' => 'void', 'balance_due' => 0, 'voided_by' => $actor->id, 'voided_at' => now(), 'void_reason' => $reason,
            ]);

            return $sale;
        });
    }

    /**
     * Van Salesmen sell from their own van, and only while stock is issued to them. Everyone else sells from
     * ordinary warehouses. Returns the open trip the sale belongs to, if any.
     *
     * A sale stranded on a phone is the exception. By the time anyone gets to it the trip it was made on has been
     * checked in and closed, so there is no open trip to put it on — and the sale belongs to that closed trip
     * anyway, not to whatever the man is doing this week. It goes back onto the trip that was running when he made
     * it. That trip's cash expected rises by the amount he took, which is the point: the money was collected and
     * never handed in, and now the trip says so.
     */
    private function tripFor(Warehouse $warehouse, User $actor, array $opts = []): ?Trip
    {
        if ($warehouse->isVan()) {
            abort_unless($warehouse->assigned_user_id === $actor->id, 403, 'That van belongs to another van salesman.');

            // A stranded sale is placed by when it was made, before anything else. The man is usually out again on a
            // new round by the time anyone posts it, and putting it on that round would charge days-old cash against
            // today's takings and drag the sale's date forward with it, since a sale is never booked earlier than the
            // trip it sits on. Only when the phone never said when it was made does it fall back to his open round.
            if ($opts['allow_closed_trip'] ?? false) {
                $made = $this->tripAround($warehouse, $opts['sold_at'] ?? null);

                if ($made) {
                    return $made;
                }
            }

            $open = Trip::withoutGlobalScopes()->where('van_warehouse_id', $warehouse->id)->where('status', 'open')->first();

            if ($open || ! ($opts['allow_closed_trip'] ?? false)) {
                return $open ?? abort(422, 'No stock has been issued to you yet. Ask the warehouse to issue your load first.');
            }

            abort(422, 'This van salesman has never had a trip on this van, so there is nothing to put the sale on.');
        }

        abort_if(Warehouse::vanOf($actor->id) !== null, 403, 'You sell from your van, not from a warehouse.');

        return null;
    }

    /** The trip this van was running at the given moment, or its most recent one if nothing covers that time. */
    private function tripAround(Warehouse $warehouse, ?string $soldAt): ?Trip
    {
        $trips = Trip::withoutGlobalScopes()->where('van_warehouse_id', $warehouse->id)->orderByDesc('opened_at');

        if ($soldAt) {
            $at = Carbon::parse($soldAt);

            $covering = (clone $trips)->where('opened_at', '<=', $at)
                ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $at))->first();

            if ($covering) {
                return $covering;
            }

            // Nothing covers that moment — the sale was made after the trip had been checked in, which is common
            // enough when a man finishes his round before the paperwork catches up. It belongs to the trip he was
            // last out on, not to whatever he happens to be doing now: jumping it forward to his newest trip would
            // charge the cash against a day he was nowhere near, and drag the sale's own date along with it.
            $before = (clone $trips)->where('opened_at', '<=', $at)->first();

            if ($before) {
                return $before;
            }
        }

        return $trips->first();
    }

    /**
     * The time a sale is booked at. Online sales are "now". An offline sale keeps the time on the phone, but never earlier
     * than the trip began, never in the future, and never inside a closed accounting period (it is booked today instead).
     */
    private function soldAt(array $opts, ?Trip $trip, int $storeId): Carbon
    {
        $at = now();

        if (($opts['offline'] ?? false) && ! empty($opts['sold_at'])) {
            $at = Carbon::parse($opts['sold_at']);

            if ($trip && $at->lt($trip->opened_at)) {
                $at = Carbon::instance($trip->opened_at);
            }

            if ($at->gt(now())) {
                $at = now();
            }

            try {
                $this->periods->assertOpen($storeId, $at->toDateString());
            } catch (HttpException) {
                $at = now();
            }
        }

        return $at;
    }

    private function record(Sale $sale, array $p, User $actor, ?Carbon $at = null, ?User $receiver = null): SalePayment
    {
        $payment = SalePayment::create([
            'store_id' => $sale->store_id, 'branch_id' => $sale->branch_id, 'sale_id' => $sale->id,
            'method' => $p['method'], 'pos_terminal_id' => $p['pos_terminal_id'] ?? null, 'transfer_to' => $p['transfer_to'] ?? null, 'account_id' => $p['account_id'] ?? null, 'amount' => $p['amount'], 'reference' => $p['reference'] ?? null,
            'paid_at' => $at ?? now(), 'received_by' => ($receiver ?? $actor)->id,
        ]);

        $paid = $sale->amount_paid + ($sale->wasRecentlyCreated ? 0 : $p['amount']);
        $due = $sale->total + $sale->deposit_total - $paid;

        if (! $sale->wasRecentlyCreated) {
            $sale->update(['amount_paid' => $paid, 'balance_due' => $due, 'payment_status' => $due === 0 ? 'paid' : 'partial']);
        }

        $this->posting->payment($sale, $payment, $actor);

        return $payment;
    }

    /**
     * Resolves each line to a price in kobo. The list price is the effective price for that unit today;
     * a lower price is a discount and needs permission. A higher price is not allowed (except a proforma being converted).
     */
    /**
     * How much comes off the whole purchase.
     *
     * The same rules a quote already follows: it is an amount in kobo, it cannot be worth more than the goods, and
     * it needs the same permission as selling a single product below its list price. A quote the customer accepted
     * carries its own discount, which was authorised when the quote was made, so it is honoured here rather than
     * asked for again.
     */
    private function discountOffPurchase(array $data, int $charged, User $actor, array $opts = []): int
    {
        $off = (int) ($data['discount'] ?? 0);

        if ($off <= 0) {
            return 0;
        }

        if ($off > $charged) {
            throw ValidationException::withMessages(['discount' => 'The discount cannot be more than the goods.']);
        }

        if (! ($opts['honour_quote'] ?? false) && ! $actor->can('sales.discount')) {
            throw ValidationException::withMessages(['discount' => 'You do not have permission to give a discount.']);
        }

        return $off;
    }

    private function priceLines(array $input, User $actor, array $opts = []): array
    {
        $products = Product::where('is_active', true)->whereIn('id', array_column($input, 'product_id'))->get()->keyBy('id');
        $units = ProductUnit::where('is_active', true)->whereIn('product_id', $products->keys())->get()->groupBy('product_id');
        $effective = $this->prices->effective()->keyBy('product_unit_id');
        $out = [];

        foreach ($input as $i => $l) {
            $product = $products[$l['product_id']] ?? throw ValidationException::withMessages(["lines.$i.product_id" => 'This product is not available for sale.']);
            $unit = ($units[$product->id] ?? collect())->firstWhere('unit_id', $l['unit_id'])
                ?? throw ValidationException::withMessages(["lines.$i.unit_id" => "{$product->name} is not sold in that unit."]);
            // Regular, Variation and Group can each be switched off on the product.
            if (! $product->sells($unit)) {
                throw ValidationException::withMessages(["lines.$i.unit_id" => "{$product->name} is not being sold as {$unit->unit?->name} right now. Switch it on in the product's settings."]);
            }

            $price = $effective[$unit->id] ?? throw ValidationException::withMessages(["lines.$i.unit_id" => "{$product->name} has no price for that unit. Set it in a price list."]);
            $list = Money::kobo($price['price']);
            $charged = $l['unit_price'] ?? $list;

            // An offline phone quoted a price from its last download. If the price list changed since then, the customer
            // was shown the old price, so honour it as the list price (no discount). A manager retrying a rejected sale
            // can choose to use today's price instead.
            if (($opts['offline'] ?? false) && isset($l['unit_price']) && $charged !== $list) {
                if ($opts['reprice'] ?? false) {
                    $charged = $list;
                } elseif (! empty($opts['snapshot_at']) && $price['updated_at'] && $price['updated_at']->gt(Carbon::parse($opts['snapshot_at']))) {
                    $list = $charged;
                }
            }

            // A proforma the customer accepted is honoured as quoted: a price above the list (a rebate partner) is treated as that
            // line's price, and one below it was already authorised when the quote was made.
            $honour = ($opts['honour_quote'] ?? false) && isset($l['unit_price']);

            if ($honour && $charged > $list) {
                $list = $charged;
            }

            if ($charged > $list) {
                throw ValidationException::withMessages(["lines.$i.unit_price" => 'The price cannot be higher than the list price.']);
            }

            if ($charged < $list && ! $honour && ! $actor->can('sales.discount')) {
                throw ValidationException::withMessages(["lines.$i.unit_price" => 'You do not have permission to sell below the list price.']);
            }

            $out[] = [
                'index' => $i, 'product_id' => $product->id, 'unit_id' => $l['unit_id'], 'factor' => $unit->factor, 'quantity' => $l['quantity'],
                'list_price' => $list, 'unit_price' => $charged, 'list_total' => $list * $l['quantity'], 'line_total' => $charged * $l['quantity'],
                'mix_layout_id' => $l['mix_layout_id'] ?? null, 'mix_group' => $l['mix_group'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * A mixed crate is one layout (say 4 rows of 6) shared out between products. The rules are checked here, not just on
     * the till: every line of the group is sold by the bottle, each in whole rows, the rows add up to exactly one crate,
     * and all the products cost the same per bottle, so mixing never changes what the customer owes.
     */
    private function assertMixes(array $lines, int $storeId): array
    {
        $groups = collect($lines)->filter(fn ($l) => $l['mix_group'] !== null)->groupBy('mix_group');

        if ($groups->isEmpty()) {
            return $lines;
        }

        $layouts = MixLayout::withoutGlobalScopes()->where('store_id', $storeId)->where('is_active', true)->get()->keyBy('id');
        $labels = [];

        foreach ($groups as $group => $rows) {
            $layout = $layouts[$rows->first()['mix_layout_id']] ?? throw ValidationException::withMessages(['lines' => 'That mixed-crate layout is not available.']);

            if ($rows->pluck('mix_layout_id')->unique()->count() > 1) {
                throw ValidationException::withMessages(['lines' => 'A mixed crate can only use one layout.']);
            }

            if ($rows->contains(fn ($l) => (int) $l['factor'] !== 1)) {
                throw ValidationException::withMessages(['lines' => 'Mixed crates are sold by the bottle.']);
            }

            if ($rows->contains(fn ($l) => $l['quantity'] % $layout->row_size !== 0) || $rows->sum('quantity') !== $layout->units) {
                throw ValidationException::withMessages(['lines' => "A {$layout->name} crate is {$layout->row_count} rows of {$layout->row_size} ({$layout->units} bottles), filled completely."]);
            }

            if ($rows->pluck('unit_price')->unique()->count() > 1 || $rows->pluck('list_price')->unique()->count() > 1) {
                throw ValidationException::withMessages(['lines' => 'Only products with the same price can share a mixed crate.']);
            }

            $labels[$group] = $layout->name;
        }

        return array_map(fn ($l) => $l['mix_group'] ? [...$l, 'mix_label' => $labels[$l['mix_group']]] : $l, $lines);
    }

    /**
     * Every sale is made out to a named customer.
     *
     * The till used to allow a walk-in with nobody attached, which left those sales out of the customer's history
     * and out of what they are owed or owe. A sale on credit always needed a name; now all of them do.
     */
    /**
     * The customer this sale belongs to.
     *
     * Every sale at the counter names a customer. A van salesman cannot always do that: he sells off the back of the
     * van to whoever flags him down, and making him create a customer record at the roadside stops the sale. So a van
     * sale that is paid for in full may go without one. Credit still needs a name, van or counter, because an unpaid
     * balance with nobody attached to it cannot be chased.
     */
    private function customerFor(?int $customerId, int $due, int $storeId, bool $skipLimit = false, bool $walkIn = false): ?Customer
    {
        if ($customerId === null) {
            if ($walkIn && $due === 0) {
                return null;
            }

            throw ValidationException::withMessages(['customer_id' => $due > 0
                ? 'Choose a customer to sell on credit, or take the full payment now.'
                : 'Choose a customer for this sale.']);
        }

        $customer = Customer::lockForUpdate()->find($customerId);

        if (! $customer || ! $customer->is_active) {
            throw ValidationException::withMessages(['customer_id' => 'That customer is not available.']);
        }

        // A proforma turned into a sale was already agreed with the customer, so it is not held back by their credit limit.
        //
        // A limit of nothing means nobody has set one, not that the customer may have no credit. Every customer is
        // created at zero, so the rule read as "no credit for anyone" and the counter was stopped on customers it had
        // been dealing with for years. A limit holds only once somebody types a figure against the customer.
        if ($due > 0 && ! $skipLimit && $customer->credit_limit > 0) {
            $owing = Customer::outstanding([$customer->id])[$customer->id] ?? 0;

            if ($owing + $due > $customer->credit_limit) {
                throw ValidationException::withMessages(['customer_id' => sprintf(
                    '%s owes %s and the credit limit is %s. Take more payment now or raise the limit.',
                    $customer->name, number_format($owing / 100, 2), number_format($customer->credit_limit / 100, 2),
                )]);
            }
        }

        return $customer;
    }
}
