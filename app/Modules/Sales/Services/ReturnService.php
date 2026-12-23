<?php

namespace App\Modules\Sales\Services;

use App\Models\User;
use App\Modules\Accounting\Services\InventoryCosting;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\Inventory\Services\DocumentNumber;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SaleReturn;
use App\Modules\Sales\Models\SaleReturnLine;
use App\Support\Imports\OrderImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Goods a customer sends back after buying. Two steps:
 *  1. the return (RET-…): the goods go back on a shelf and their cost back into inventory;
 *  2. the credit note (CN-…), issued from the return: the sale is reduced in the books, the value is first taken off
 *     whatever the customer still owes on that sale, and only the rest is handed back (cash, transfer, exchange, later).
 *     Or no credit, with the reason.
 *
 * Container deposits are not touched here; settle empties on the Containers page.
 */
class ReturnService
{
    public function __construct(
        private \App\Modules\Catalogue\Services\BundleStock $bundles,
        private StockService $stock,
        private InventoryCosting $costing,
        private SalesPosting $posting,
        private DocumentNumber $numbers,
    ) {
    }

    /**
     * @param  array{reason:string, restock_status?:string, refund_method?:?string, lines:array<int, array{sale_line_id:int, quantity:int}>}  $data
     */
    public function create(int $saleId, array $data, User $actor): SaleReturn
    {
        return DB::transaction(function () use ($saleId, $data, $actor) {
            $sale = Sale::with('lines')->lockForUpdate()->findOrFail($saleId);

            abort_unless($sale->status === 'completed', 422, 'Only a completed sale can have goods returned.');
            abort_if(str_starts_with((string) $sale->client_ref, OrderImporter::REF), 422, 'This order was imported as history. Record the return with a stock adjustment instead.');

            $already = SaleReturnLine::whereIn('sale_line_id', $sale->lines->pluck('id'))->groupBy('sale_line_id')
                ->selectRaw('sale_line_id, SUM(quantity) AS qty')->pluck('qty', 'sale_line_id');

            $picked = [];
            $total = 0;
            $cogs = 0;

            foreach ($data['lines'] as $i => $in) {
                $line = $sale->lines->firstWhere('id', (int) $in['sale_line_id'])
                    ?? throw ValidationException::withMessages(["lines.$i.sale_line_id" => 'That item is not on this sale.']);
                $qty = (int) $in['quantity'];
                $left = $line->quantity - (int) ($already[$line->id] ?? 0);

                if ($qty < 1 || $qty > $left) {
                    throw ValidationException::withMessages(["lines.$i.quantity" => $left > 0 ? "Only {$left} can still be returned." : 'All of this item has already been returned.']);
                }

                $value = $qty * $line->unit_price;
                $cost = intdiv($line->cost_total * $qty, max($line->quantity, 1));
                $total += $value;
                $cogs += $cost;
                $picked[] = [$line, $qty, $value, $cost];
            }

            $warehouse = $this->shelf($sale);
            $status = ($data['restock_status'] ?? 'saleable') === 'damaged' ? 'damaged' : 'saleable';

            $return = SaleReturn::create([
                'store_id' => $sale->store_id, 'branch_id' => $sale->branch_id, 'warehouse_id' => $warehouse->id, 'sale_id' => $sale->id,
                'customer_id' => $sale->customer_id, 'number' => $this->numbers->next($sale->store_id, 'RET'), 'returned_at' => now(),
                'reason' => $data['reason'], 'restock_status' => $status, 'total' => $total, 'cogs_back' => $cogs,
                'applied_to_balance' => 0, 'refunded' => 0, 'exchange_credit' => 0, 'refund_method' => null, 'created_by' => $actor->id,
                'credit_status' => 'pending',
            ]);

            foreach ($picked as $k => [$line, $qty, $value, $cost]) {
                $return->lines()->create([
                    'store_id' => $sale->store_id, 'sale_line_id' => $line->id, 'product_id' => $line->product_id, 'unit_id' => $line->unit_id,
                    'factor' => $line->factor, 'quantity' => $qty, 'unit_price' => $line->unit_price, 'line_total' => $value, 'cost_total' => $cost,
                ]);

                $base = $qty * $line->factor;
                $this->bundles->move($warehouse, $line->product_id, $status, $base, 'sale_return', [
                    'source' => $return, 'reference' => $return->number, 'note' => "Return on {$sale->number}: {$data['reason']}", 'user_id' => $actor->id,
                    'idempotency_key' => "salereturn:{$return->id}:{$k}",
                ], $line->unit_id);
                $this->bundles->add($sale->store_id, $line->product_id, $base, $cost, $line->unit_id);
            }

            // Only the goods are booked now (back into inventory, out of cost of sales). The sale itself is reduced when
            // the credit note is issued.
            $this->posting->saleReturnGoods($return, $actor);

            // Older screens still send how the money goes back with the return: then the credit note follows at once.
            if (array_key_exists('refund_method', $data)) {
                return $this->credit($return->id, ['refund_method' => $data['refund_method']], $actor);
            }

            return $return;
        });
    }

    /**
     * Issues the credit note for a return: its value first comes off whatever the customer still owes on that sale; the
     * rest is paid back (cash or transfer), kept for an exchange, or paid back later. Or no credit at all (goods swapped,
     * or kept by agreement), with the reason.
     *
     * @param  array{refund_method?: ?string, none?: bool, note?: ?string}  $data
     */
    public function credit(int $returnId, array $data, User $actor): SaleReturn
    {
        return DB::transaction(function () use ($returnId, $data, $actor) {
            $r = SaleReturn::lockForUpdate()->findOrFail($returnId);
            abort_unless($r->credit_status === 'pending', 422, $r->credit_status === 'issued' ? "Credit note {$r->credit_number} has already been issued for this return." : 'This return was closed with no credit.');

            if (! empty($data['none'])) {
                abort_if(blank($data['note'] ?? null), 422, 'Say why no credit is given.');
                $r->update(['credit_status' => 'none', 'credited_at' => now(), 'credited_by' => $actor->id, 'credit_note' => $data['note']]);

                // The goods came back whether or not anything was credited, so the sale has to say what is still
                // out there. This was only recorded when a credit note was issued, which left the sale claiming
                // nothing had been returned while the returns beneath it said otherwise.
                //
                // What is still to pay comes down with it. A customer who has handed the goods back is not going to
                // pay for them, so a sale could show goods kept of 203,000 and a balance of 212,900 at the same time
                // and the depot would chase the difference.
                $sale = Sale::lockForUpdate()->find($r->sale_id);

                if ($sale) {
                    $this->posting->uncreditedReturn($r->refresh(), $actor);

                    $off = $sale->status === 'completed' ? min((int) $r->total, (int) $sale->balance_due) : 0;
                    $due = (int) $sale->balance_due - $off;

                    $sale->update([
                        'returned_total' => (int) $sale->returned_total + (int) $r->total,
                        'balance_due' => $due,
                        'payment_status' => $due === 0 ? 'paid' : ((int) $sale->amount_paid > 0 ? 'partial' : 'unpaid'),
                    ]);
                }

                return $r;
            }

            $sale = Sale::lockForUpdate()->findOrFail($r->sale_id);
            $total = (int) $r->total;
            $applied = $sale->status === 'completed' ? min($total, (int) $sale->balance_due) : 0;
            $refund = $total - $applied;
            $method = $data['refund_method'] ?? null;

            if ($refund > 0 && ! in_array($method, ['cash', 'transfer', 'exchange', 'later'], true)) {
                throw ValidationException::withMessages(['refund_method' => sprintf('%s must be handed back. Choose cash, transfer, exchange or pay back later.', number_format($refund / 100, 2))]);
            }

            // An exchange hands no money back: the value stays as credit on the customer's account for the replacement goods.
            // "Later" hands nothing back yet either: the credit note stays open until it is settled on the Credit notes page.
            $exchange = $refund > 0 && $method === 'exchange';
            $later = $refund > 0 && $method === 'later';

            $r->update([
                'credit_status' => 'issued', 'credit_number' => $this->numbers->next($r->store_id, 'CN'), 'credited_at' => now(), 'credited_by' => $actor->id,
                'credit_note' => $data['note'] ?? null,
                'applied_to_balance' => $applied, 'refunded' => $exchange || $later ? 0 : $refund, 'exchange_credit' => $exchange ? $refund : 0,
                'refund_method' => $refund > 0 ? $method : null,
            ]);

            $this->posting->creditNote($r, $actor);

            $due = $sale->balance_due - $applied;
            $sale->update([
                'balance_due' => $due, 'returned_total' => $sale->returned_total + $total,
                'payment_status' => $due === 0 ? 'paid' : ($sale->amount_paid > 0 ? 'partial' : 'unpaid'),
            ]);

            return $r->refresh();
        });
    }

    /**
     * Settles all or part of what a credit note still owes the customer: money handed back (cash or transfer), or the
     * credit used against a sale they still owe on.
     *
     * @param  array{method: string, amount: int, account_id?: ?int, sale_id?: ?int, note?: ?string}  $data
     */
    public function settle(int $returnId, array $data, User $actor): SaleReturn
    {
        return DB::transaction(function () use ($returnId, $data, $actor) {
            $cn = SaleReturn::lockForUpdate()->findOrFail($returnId);
            abort_unless($cn->credit_status === 'issued', 422, 'Issue the credit note for this return first.');
            $amount = (int) $data['amount'];

            if ($amount < 1 || $amount > $cn->open_amount) {
                throw ValidationException::withMessages(['amount' => $cn->open_amount > 0
                    ? sprintf('Only %s is still open on %s.', number_format($cn->open_amount / 100, 2), $cn->number)
                    : "{$cn->number} is already settled."]);
            }

            $sale = null;
            if ($data['method'] === 'sale') {
                $sale = Sale::lockForUpdate()->find($data['sale_id'] ?? 0);
                if (! $sale || $sale->status !== 'completed' || $sale->balance_due <= 0 || ($cn->customer_id && $sale->customer_id !== $cn->customer_id)) {
                    throw ValidationException::withMessages(['sale_id' => "Choose one of this customer's sales that still has money owed on it."]);
                }
                if ($amount > $sale->balance_due) {
                    throw ValidationException::withMessages(['amount' => sprintf('%s only owes %s.', $sale->number, number_format($sale->balance_due / 100, 2))]);
                }
            }

            $settlement = $cn->settlements()->create([
                'store_id' => $cn->store_id, 'method' => $data['method'], 'amount' => $amount,
                'account_id' => $data['method'] === 'transfer' ? ($data['account_id'] ?? null) : null, 'sale_id' => $sale?->id,
                'note' => $data['note'] ?? null, 'created_by' => $actor->id, 'settled_at' => now(),
            ]);
            $cn->increment('settled', $amount);

            if ($sale) {
                // The credit pays down what they owe on that sale; both sides are on their account, so no money moves.
                $due = $sale->balance_due - $amount;
                $sale->update(['balance_due' => $due, 'payment_status' => $due === 0 ? 'paid' : ($sale->amount_paid > 0 || $due < $sale->total ? 'partial' : 'unpaid')]);
            } else {
                $this->posting->creditNoteSettlement($settlement, $cn, $actor);
            }

            return $cn->fresh(['settlements']);
        });
    }

    /** Back to the shelf the goods left from; a closed van has nothing to hold them, so they go to the branch's main warehouse. */
    private function shelf(Sale $sale): Warehouse
    {
        $own = Warehouse::withoutGlobalScopes()->findOrFail($sale->warehouse_id);

        if (! $own->isVan()) {
            return $own;
        }

        $open = $sale->trip_id && Trip::withoutGlobalScopes()->whereKey($sale->trip_id)->where('status', 'open')->exists();

        if ($open) {
            return $own;
        }

        return Warehouse::withoutGlobalScopes()->where('store_id', $sale->store_id)->where('branch_id', $sale->branch_id)->where('type', '!=', 'van')
            ->where('is_active', true)->orderByDesc('is_default')->orderBy('id')->first()
            ?? throw ValidationException::withMessages(['lines' => 'This branch has no warehouse to return the goods to.']);
    }
}
