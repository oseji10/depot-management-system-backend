<?php

namespace App\Modules\Hr\Services;

use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\Ledger;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\StaffCharge;
use App\Modules\Inventory\Services\DocumentNumber;
use Illuminate\Support\Facades\DB;

/**
 * A staff charge is money an employee owes the business, typically for a product they damaged. Once approved it sits on
 * Staff Receivables and payroll recovers it in instalments. The matching loss was already booked when the stock was
 * written off, so approval credits that loss back (or Other Income when no product is involved).
 */
class StaffChargeService
{
    public function __construct(private Ledger $ledger, private DocumentNumber $numbers)
    {
    }

    public function create(Employee $employee, array $data, User $actor): StaffCharge
    {
        return DB::transaction(function () use ($employee, $data, $actor) {
            $amount = isset($data['quantity'], $data['unit_amount']) ? $data['quantity'] * $data['unit_amount'] : (int) $data['amount'];

            abort_if($amount < 1, 422, 'The amount to recover must be more than zero.');

            return StaffCharge::create([
                'store_id' => $employee->store_id, 'branch_id' => $employee->branch_id, 'employee_id' => $employee->id,
                'number' => $this->numbers->next($employee->store_id, 'STC'),
                'reason' => $data['reason'], 'description' => $data['description'],
                'product_id' => $data['product_id'] ?? null, 'quantity' => $data['quantity'] ?? null, 'unit_amount' => $data['unit_amount'] ?? null,
                'amount' => $amount, 'installments' => $data['installments'] ?? 1, 'incident_on' => $data['incident_on'] ?? now()->toDateString(),
                'status' => 'pending', 'created_by' => $actor->id,
            ]);
        });
    }

    /**
     * Changes a charge, with the reason, recorded in the audit log (who, when, each field before and after).
     * A charge awaiting approval can change entirely. One being recovered can have its details changed, and its amount
     * changed by an approver (never below what was already recovered); the difference is posted to the books.
     */
    public function update(int $id, array $data, string $reason, User $actor): StaffCharge
    {
        return DB::transaction(function () use ($id, $data, $reason, $actor) {
            $charge = StaffCharge::lockForUpdate()->findOrFail($id);
            abort_unless(in_array($charge->status, ['pending', 'approved'], true), 422, 'Only a charge awaiting approval or being recovered can be changed.');

            $fields = ['reason', 'description', 'installments', 'incident_on'];
            if ($charge->status === 'pending') {
                $fields = [...$fields, 'employee_id', 'product_id', 'quantity', 'unit_amount', 'amount'];
            }
            $set = array_intersect_key($data, array_flip($fields));

            // The amount follows the quantity and price when they are given.
            if (array_key_exists('quantity', $data) || array_key_exists('unit_amount', $data) || array_key_exists('amount', $data)) {
                $q = $data['quantity'] ?? null;
                $u = $data['unit_amount'] ?? null;
                $amount = $q && $u ? $q * $u : (int) ($data['amount'] ?? $charge->amount);
                abort_if($amount < 1, 422, 'The amount to recover must be more than zero.');

                if ($charge->status === 'approved' && $amount !== $charge->amount) {
                    abort_unless($actor->can('staff-charges.approve'), 403, 'Only an approver can change the amount of a charge being recovered.');
                    abort_if($amount < $charge->recovered, 422, 'The amount cannot be less than the '.number_format($charge->recovered / 100, 2).' already recovered.');
                    $diff = $amount - $charge->amount;
                    $n = \App\Modules\Accounting\Models\JournalEntry::withoutGlobalScopes()->where('posting_key', 'like', "staff-charge-edit:{$charge->id}:%")->count() + 1;
                    $this->ledger->post($charge->store_id, [
                        'date' => now()->toDateString(), 'memo' => "Staff charge {$charge->number} changed: {$reason}", 'branch_id' => $charge->branch_id,
                        'source' => $charge, 'posting_key' => "staff-charge-edit:{$charge->id}:{$n}", 'user_id' => $actor->id,
                        'lines' => $diff > 0
                            ? [['account' => 'staff_receivable', 'debit' => $diff], ['account' => $this->offset($charge), 'credit' => $diff]]
                            : [['account' => $this->offset($charge), 'debit' => -$diff], ['account' => 'staff_receivable', 'credit' => -$diff]],
                    ]);
                }
                $set['amount'] = $amount;
                if ($charge->status === 'pending' && ! ($q && $u)) {
                    $set += ['quantity' => null, 'unit_amount' => null];
                }
            }
            if (isset($set['employee_id'])) {
                $employee = Employee::findOrFail($set['employee_id']);
                abort_unless($employee->status === 'active', 422, 'That is a former employee.');
                $set['branch_id'] = $employee->branch_id;
            }

            $charge->fill($set);
            $changed = $charge->getDirty();
            if ($changed === []) {
                return $charge;
            }
            $before = array_intersect_key($charge->getOriginal(), $changed);
            $charge->saveQuietly(); // the audit entry below carries the reason as well

            \App\Support\Auditing\AuditLogger::record('updated', $charge, $before, [...$charge->only(array_keys($changed)), 'edit_reason' => $reason], $actor);

            return $charge->refresh();
        });
    }

    /** Every recorded change of a charge, newest first, in words a person can read. */
    public function history(StaffCharge $charge): array
    {
        $names = \App\Models\User::query()->withoutGlobalScopes()->pluck('name', 'id');

        return \App\Support\Auditing\AuditLog::query()->withoutGlobalScopes()
            ->where('auditable_type', $charge->getMorphClass())->where('auditable_id', $charge->id)
            ->orderByDesc('id')->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'event' => $a->event, 'at' => $a->created_at?->toIso8601String(), 'by' => $names[$a->user_id] ?? null,
                'reason' => $a->new_values['edit_reason'] ?? null,
                'changes' => collect($a->new_values ?? [])->except(['edit_reason', 'id', 'store_id', 'branch_id', 'created_by', 'number', 'recovered', 'decided_by', 'decided_at'])
                    ->map(fn ($to, $field) => ['field' => $field, 'from' => $a->old_values[$field] ?? null, 'to' => $to])->values(),
            ])->values()->all();
    }

    public function approve(int $id, User $actor): StaffCharge
    {
        return DB::transaction(function () use ($id, $actor) {
            $charge = StaffCharge::lockForUpdate()->findOrFail($id);
            abort_unless($charge->status === 'pending', 422, 'This charge has already been decided.');
            abort_if($charge->created_by === $actor->id && ! $actor->can('payroll.pay'), 403, 'Someone else must approve a charge you raised.');

            $employee = Employee::withoutGlobalScopes()->findOrFail($charge->employee_id);

            $this->ledger->post($charge->store_id, [
                'date' => now()->toDateString(), 'memo' => "Staff charge {$charge->number}: {$employee->name} - {$charge->description}", 'branch_id' => $charge->branch_id,
                'source' => $charge, 'posting_key' => "staff-charge:{$charge->id}", 'user_id' => $actor->id,
                'lines' => [['account' => 'staff_receivable', 'debit' => $charge->amount], ['account' => $this->offset($charge), 'credit' => $charge->amount]],
            ]);

            $charge->update(['status' => 'approved', 'decided_by' => $actor->id, 'decided_at' => now()]);

            return $charge;
        });
    }

    public function reject(int $id, string $note, User $actor): StaffCharge
    {
        $charge = StaffCharge::findOrFail($id);
        abort_unless($charge->status === 'pending', 422, 'This charge has already been decided.');
        $charge->update(['status' => 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);

        return $charge;
    }

    /** Forgive whatever is still owed. What was already recovered stays recovered. */
    public function waive(int $id, string $note, User $actor): StaffCharge
    {
        return DB::transaction(function () use ($id, $note, $actor) {
            $charge = StaffCharge::lockForUpdate()->findOrFail($id);
            abort_unless($charge->status === 'approved', 422, 'Only a charge that is being recovered can be waived.');

            $left = $charge->outstanding();

            if ($left > 0) {
                $this->ledger->post($charge->store_id, [
                    'date' => now()->toDateString(), 'memo' => "Staff charge {$charge->number} waived: {$note}", 'branch_id' => $charge->branch_id,
                    'source' => $charge, 'posting_key' => "staff-charge-waive:{$charge->id}", 'user_id' => $actor->id,
                    'lines' => [['account' => $this->offset($charge), 'debit' => $left], ['account' => 'staff_receivable', 'credit' => $left]],
                ]);
            }

            $charge->update(['status' => 'waived', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);

            return $charge;
        });
    }

    private function offset(StaffCharge $charge): string
    {
        return $charge->product_id ? 'inventory_adjustment' : 'other_income';
    }
}
