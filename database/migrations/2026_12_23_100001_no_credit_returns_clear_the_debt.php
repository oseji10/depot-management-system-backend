<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Take the goods already handed back off what their sales still say is to pay.
 *
 * A return closed with no credit note never touched the sale's balance, so sales exist that show goods kept of one
 * figure and a balance of a larger one — the depot would go on chasing the difference for crates that are back in
 * the warehouse. The code now brings the balance down with the goods; this does the same for the sales already on
 * the books. Returns that were credited are left alone: their credit note moved the balance at the time.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The ledger entry is the marker that a return has been dealt with, so a return that already has one is
        // skipped whole: its sale's balance was brought down with it and must not come down a second time.
        $posting = app(\App\Modules\Accounting\Services\SalesPosting::class);

        foreach (\App\Modules\Sales\Models\SaleReturn::withoutGlobalScopes()->where('credit_status', 'none')->get() as $r) {
            if (DB::table('journal_entries')->where('posting_key', "salereturn:{$r->id}")->exists()) {
                continue;
            }

            $actor = \App\Models\User::withoutGlobalScopes()->find($r->credited_by ?? $r->created_by);

            if (! $actor) {
                continue;
            }

            $posting->uncreditedReturn($r, $actor);

            $sale = DB::table('sales')->where('id', $r->sale_id)->first(['id', 'balance_due', 'amount_paid', 'status']);

            if (! $sale || $sale->status !== 'completed' || (int) $sale->balance_due <= 0) {
                continue;
            }

            $due = (int) $sale->balance_due - min((int) $r->total, (int) $sale->balance_due);

            DB::table('sales')->where('id', $sale->id)->update([
                'balance_due' => $due,
                'payment_status' => $due === 0 ? 'paid' : ((int) $sale->amount_paid > 0 ? 'partial' : 'unpaid'),
            ]);
        }
    }

    public function down(): void
    {
        // The balances it corrected were wrong; there is nothing worth putting back.
    }
};
