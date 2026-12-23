<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Sales\Models\PosTerminal;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SalePayment;
use App\Modules\Sales\Models\SaleReturn;

/**
 * Sales to the books. The sale is always booked to Trade Receivables first, and every payment then clears it, so a
 * customer's balance in the books is exactly the sum of their unpaid sales, whether they paid at the till or later.
 *
 *   sale     Dr Trade Receivables / Cr Sales (+ Cr Customer Container Deposits)     Dr Cost of Goods Sold / Cr Inventory
 *   payment  Dr Cash on Hand (cash) or Bank (transfer, POS) / Cr Trade Receivables
 *
 * Runs inside the caller's transaction. Posting keys make a retry harmless.
 */
class SalesPosting
{
    public function __construct(private Ledger $ledger, private InventoryCosting $costing)
    {
    }

    /**
     * The posting key of a sale's journal. It carries the sale number as well as the id: if sale ids are ever reused (the
     * sales table emptied in the database), a new sale must never be taken for an old one and left unposted.
     */
    public static function saleKey(Sale $sale): string
    {
        return "sale:{$sale->id}:{$sale->number}";
    }

    public function sale(Sale $sale, User $actor): void
    {
        $this->ledger->post($sale->store_id, [
            'date' => $sale->sold_at->toDateString(), 'memo' => "Sale {$sale->number}", 'branch_id' => $sale->branch_id,
            'source' => $sale, 'posting_key' => self::saleKey($sale), 'user_id' => $actor->id,
            'lines' => [
                ['account' => 'receivables', 'debit' => $sale->total + $sale->deposit_total],
                ['account' => 'sales', 'credit' => $sale->total],
                ['account' => 'container_deposits', 'credit' => $sale->deposit_total],
                ['account' => 'cogs', 'debit' => $sale->cogs_total],
                ['account' => 'inventory', 'credit' => $sale->cogs_total],
            ],
        ]);
    }

    /** Items added to a sale afterwards: booked like a sale, under the sale, with their own key. */
    public function saleAddition(Sale $sale, string $tag, int $value, int $deposit, int $cogs, User $actor): void
    {
        $this->ledger->post($sale->store_id, [
            'date' => now()->toDateString(), 'memo' => "Items added to sale {$sale->number}", 'branch_id' => $sale->branch_id,
            'source' => $sale, 'posting_key' => self::saleKey($sale).":{$tag}", 'user_id' => $actor->id,
            'lines' => [
                ['account' => 'receivables', 'debit' => $value + $deposit],
                ['account' => 'sales', 'credit' => $value],
                ['account' => 'container_deposits', 'credit' => $deposit],
                ['account' => 'cogs', 'debit' => $cogs],
                ['account' => 'inventory', 'credit' => $cogs],
            ],
        ]);
    }

    public function payment(Sale $sale, SalePayment $payment, User $actor): void
    {
        $this->ledger->post($sale->store_id, [
            'date' => $payment->paid_at->toDateString(), 'memo' => "Payment on {$sale->number} ({$payment->method})", 'branch_id' => $sale->branch_id,
            'source' => $payment, 'posting_key' => "salepay:{$payment->id}", 'user_id' => $actor->id,
            'lines' => [
                ['account' => $this->receivingAccount($payment), 'debit' => $payment->amount],
                ['account' => 'receivables', 'credit' => $payment->amount],
            ],
        ]);
    }

    /**
     * Goods back from a customer (credit note).
     *   return   Dr Sales / Cr Trade Receivables        Dr Inventory / Cr Cost of Goods Sold
     *   refund   Dr Trade Receivables / Cr Cash on Hand (cash) or Bank (transfer)    -- only when money is handed back
     * Net effect on what the customer owes: down by the part taken off their balance.
     */
    /** Goods back on the shelf:  Dr Inventory / Cr Cost of sales. */
    public function saleReturnGoods(SaleReturn $r, User $actor): void
    {
        if ((int) $r->cogs_back <= 0) {
            return;
        }
        $this->ledger->post($r->store_id, [
            'date' => $r->returned_at->toDateString(), 'branch_id' => $r->branch_id, 'source' => $r, 'user_id' => $actor->id,
            'memo' => "Return {$r->number}", 'posting_key' => "salereturn-goods:{$r->id}", 'lines' => [
                ['account' => 'inventory', 'debit' => $r->cogs_back],
                ['account' => 'cogs', 'credit' => $r->cogs_back],
            ],
        ]);
    }

    /** The credit note:  Dr Sales / Cr Trade Receivables, then any money paid back at once:  Dr Receivables / Cr Cash or Bank. */
    public function creditNote(SaleReturn $r, User $actor): void
    {
        $base = ['date' => ($r->credited_at ?? now())->toDateString(), 'branch_id' => $r->branch_id, 'source' => $r, 'user_id' => $actor->id];

        $this->ledger->post($r->store_id, [...$base, 'memo' => "Credit note {$r->credit_number} for return {$r->number}", 'posting_key' => "salereturn:{$r->id}", 'lines' => [
            ['account' => 'sales', 'debit' => $r->total],
            ['account' => 'receivables', 'credit' => $r->total],
        ]]);

        if ($r->refunded > 0) {
            $this->ledger->post($r->store_id, [...$base, 'memo' => "Refund on {$r->credit_number} ({$r->refund_method})", 'posting_key' => "salereturn-refund:{$r->id}", 'lines' => [
                ['account' => 'receivables', 'debit' => $r->refunded],
                ['account' => $r->refund_method === 'cash' ? 'cash' : 'bank', 'credit' => $r->refunded],
            ]]);
        }
    }

    /**
     * Goods back with no credit note raised: Dr Sales / Cr Trade Receivables.
     *
     * The same reversal a credit note makes, without the document. The sale stops asking the customer to pay for
     * goods that are back on the shelf, so receivables has to come down by the same amount or the ledger goes on
     * carrying a debt the sale no longer shows.
     */
    public function uncreditedReturn(SaleReturn $r, User $actor): void
    {
        $this->ledger->post($r->store_id, [
            'date' => ($r->credited_at ?? now())->toDateString(), 'branch_id' => $r->branch_id, 'source' => $r, 'user_id' => $actor->id,
            'memo' => "Return {$r->number} taken back, no credit note", 'posting_key' => "salereturn:{$r->id}",
            'lines' => [
                ['account' => 'sales', 'debit' => $r->total],
                ['account' => 'receivables', 'credit' => $r->total],
            ],
        ]);
    }

    /** Money handed back later on a credit note:  Dr Trade Receivables / Cr Cash on Hand (cash) or the bank account it left from. */
    public function creditNoteSettlement(\App\Modules\Sales\Models\CreditNoteSettlement $s, SaleReturn $cn, User $actor): void
    {
        $this->ledger->post($cn->store_id, [
            'date' => $s->settled_at->toDateString(), 'branch_id' => $cn->branch_id, 'source' => $s, 'user_id' => $actor->id,
            'memo' => "Paid back on credit note ".($cn->credit_number ?? $cn->number)." ({$s->method})", 'posting_key' => "cnsettle:{$s->id}",
            'lines' => [
                ['account' => 'receivables', 'debit' => $s->amount],
                ['account' => $s->method === 'cash' ? 'cash' : ($s->account_id ? (int) $s->account_id : 'bank'), 'credit' => $s->amount],
            ],
        ]);
    }

    /** Cash goes to Cash on Hand; card and transfer to the Bank, unless the card machine has its own account. */
    private function receivingAccount(SalePayment $payment): int|string
    {
        if ($payment->method === 'cash') {
            return 'cash';
        }

        if ($payment->account_id) {
            return (int) $payment->account_id; // the transfer was paid into this account
        }

        if ($payment->pos_terminal_id && ($id = PosTerminal::withoutGlobalScopes()->whereKey($payment->pos_terminal_id)->value('account_id'))) {
            return (int) $id;
        }

        return 'bank';
    }

    /** Reverses the sale and every payment taken against it, and puts the cost of the goods back into the cost records. */
    public function reverse(Sale $sale, User $actor, string $reason): void
    {
        foreach ($sale->payments as $payment) {
            $this->reverseEntry($sale->store_id, "salepay:{$payment->id}", $actor, $reason);
        }

        // Sales posted before the key carried the number used "sale:{id}"; that entry is only this sale's if it was posted
        // after the sale was made (an older one belongs to an earlier sale that had the same id).
        $entry = JournalEntry::withoutGlobalScopes()->where('store_id', $sale->store_id)->where('posting_key', self::saleKey($sale))->first();
        if (! $entry) {
            $legacy = JournalEntry::withoutGlobalScopes()->where('store_id', $sale->store_id)->where('posting_key', "sale:{$sale->id}")->first();
            $entry = $legacy && $sale->created_at && $legacy->created_at && $legacy->created_at->gte($sale->created_at->copy()->subMinutes(2)) ? $legacy : null;
        }
        if ($entry && $entry->reversed_at === null) {
            $this->ledger->reverse($entry->id, $actor, $reason);
        }

        // Items added to the sale afterwards were booked as their own entries.
        $added = JournalEntry::withoutGlobalScopes()->where('store_id', $sale->store_id)->where('posting_key', 'like', self::saleKey($sale).':add%')->whereNull('reversed_at')->get();
        foreach ($added as $e) {
            $this->ledger->reverse($e->id, $actor, $reason);
        }

        foreach ($sale->lines as $line) {
            app(\App\Modules\Catalogue\Services\BundleStock::class)->add($sale->store_id, $line->product_id, $line->quantity * $line->factor, $line->cost_total, $line->unit_id);
        }
    }

    private function reverseEntry(int $storeId, string $key, User $actor, string $reason): void
    {
        $entry = JournalEntry::withoutGlobalScopes()->where('store_id', $storeId)->where('posting_key', $key)->first();

        if ($entry && $entry->reversed_at === null) {
            $this->ledger->reverse($entry->id, $actor, $reason);
        }
    }
}
