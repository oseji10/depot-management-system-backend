<?php

namespace App\Modules\Fleet\Services;

use App\Models\User;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\Ledger;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\Fleet\Models\FuelStation;
use App\Modules\Fleet\Models\FuelStationEntry;
use App\Modules\Fleet\Models\FuelVoucher;
use App\Modules\Inventory\Services\DocumentNumber;
use App\Modules\Organization\Models\Warehouse;
use App\Support\Tenancy\AccessScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money prepaid to a fuel station is an asset (Dr Fuel Prepayments / Cr Cash or Bank), bought as a number of litres.
 * A voucher is for a number of litres at the station's price. Once it is issued (and printed) the fuel counts as used:
 * the litres and the money come off the station's balance and the cost is booked as fuel expense. A driver who brings a
 * voucher back unused has it voided with a reason, which puts the litres and the money back. Nothing is ever deleted.
 */
class FuelService
{
    public function __construct(private Ledger $ledger, private DocumentNumber $numbers, private AccessScope $access)
    {
    }

    public function topUp(FuelStation $station, int $amount, float $litres, string $method, ?string $reference, ?string $date, User $actor): FuelStationEntry
    {
        return DB::transaction(function () use ($station, $amount, $litres, $method, $reference, $date, $actor) {
            $date ??= now()->toDateString();

            $entry = FuelStationEntry::create([
                'store_id' => $station->store_id, 'fuel_station_id' => $station->id, 'type' => 'top_up', 'amount' => $amount, 'litres' => $litres,
                'entry_date' => $date, 'method' => $method, 'reference' => $reference, 'created_by' => $actor->id,
            ]);

            $this->ledger->post($station->store_id, [
                'date' => $date, 'memo' => sprintf('Fuel prepayment to %s (%s L)', $station->name, rtrim(rtrim(number_format($litres, 2, '.', ''), '0'), '.')),
                'branch_id' => $actor->branch_id, 'source' => $entry, 'posting_key' => "fuel-topup:{$entry->id}", 'user_id' => $actor->id,
                'lines' => [['account' => 'fuel_prepaid', 'debit' => $amount], ['account' => $method === 'cash' ? 'cash' : 'bank', 'credit' => $amount]],
            ]);

            // The latest rate paid is the station's usual price, offered when the next voucher is written.
            $station->update(['price_per_litre' => (int) round($amount / $litres)]);

            return $entry;
        });
    }

    /**
     * @param  User|null  $driver  null for someone who is not on the system ($recipient carries their name and phone)
     * @param  array{recipient_type?: string, recipient_name?: ?string, recipient_phone?: ?string}  $recipient
     */
    public function issue(FuelStation $station, ?User $driver, float $litres, ?int $pricePerLitre, ?string $vehicle, ?string $note, User $actor, ?int $vehicleId = null, array $recipient = []): FuelVoucher
    {
        return DB::transaction(function () use ($station, $driver, $litres, $pricePerLitre, $vehicle, $note, $actor, $vehicleId, $recipient) {
            $station = FuelStation::lockForUpdate()->findOrFail($station->id);

            abort_unless($station->is_active, 422, 'This fuel station is switched off.');

            $price = $pricePerLitre ?: $station->price_per_litre;
            if (! $price) {
                throw ValidationException::withMessages(['price_per_litre' => 'Enter the price per litre. This station has no usual price yet.']);
            }

            $amount = (int) round($litres * $price);

            if ($station->tracksLitres() && $litres > $station->litresBalance() + 0.0001) {
                throw ValidationException::withMessages(['litres' => sprintf('Only %s litres are left with %s. Top the station up first.', rtrim(rtrim(number_format(max(0, $station->litresBalance()), 2, '.', ''), '0'), '.'), $station->name)]);
            }

            if ($amount > $station->balance()) {
                throw ValidationException::withMessages(['litres' => sprintf('Only ₦%s is left with %s, which is less than this voucher costs. Top the station up first.', number_format(max(0, $station->balance()) / 100), $station->name)]);
            }

            $van = $driver ? Warehouse::vanOf($driver->id) : null;
            $trip = $van ? Trip::withoutGlobalScopes()->where('van_warehouse_id', $van->id)->where('status', 'open')->first() : null;
            $branchId = $this->voucherBranch($station->store_id, $driver, $van) ?? $actor->branch_id;

            $branchId ??= Warehouse::withoutGlobalScopes()->where('store_id', $station->store_id)->value('branch_id');

            // A registered vehicle wins over free text, and the voucher follows the trip's vehicle when none is named.
            $registered = $vehicleId ? \App\Modules\Fleet\Models\Vehicle::find($vehicleId) : ($trip?->vehicle_id ? \App\Modules\Fleet\Models\Vehicle::find($trip->vehicle_id) : null);

            // The branch above is the deliberate one, so the cross-branch guard is stood down for this write alone.
            $voucher = $this->access->withoutScope(fn () => FuelVoucher::create([
                'store_id' => $station->store_id, 'branch_id' => $branchId, 'fuel_station_id' => $station->id, 'driver_id' => $driver?->id,
                ...(Schema::hasColumn('fuel_vouchers', 'recipient_type') ? [
                    'recipient_type' => $recipient['recipient_type'] ?? ($van ? 'van_salesman' : 'user'),
                    'recipient_name' => $recipient['recipient_name'] ?? $driver?->name, 'recipient_phone' => $recipient['recipient_phone'] ?? $driver?->phone,
                ] : []),
                'trip_id' => $trip?->id, 'number' => $this->numbers->next($station->store_id, 'FV'), 'code' => $this->code($station->store_id),
                'litres' => $litres, 'price_per_litre' => $price, 'amount' => $amount, 'amount_used' => $amount,
                'vehicle_id' => $registered?->id, 'vehicle' => $registered?->reg_no ?? $vehicle ?? $van?->name, 'status' => 'issued', 'note' => $note, 'issued_by' => $actor->id,
            ]));

            $entry = FuelStationEntry::create([
                'store_id' => $station->store_id, 'fuel_station_id' => $station->id, 'type' => 'redeemed', 'amount' => -$amount, 'litres' => -$litres,
                'entry_date' => now()->toDateString(), 'reference' => $voucher->number, 'fuel_voucher_id' => $voucher->id, 'created_by' => $actor->id,
            ]);

            $this->ledger->post($station->store_id, [
                'date' => now()->toDateString(), 'memo' => "Fuel voucher {$voucher->number} at {$station->name}", 'branch_id' => $branchId,
                'source' => $entry, 'posting_key' => "fuel-redeem:{$voucher->id}", 'user_id' => $actor->id,
                'lines' => [['account' => 'fuel_expense', 'debit' => $amount], ['account' => 'fuel_prepaid', 'credit' => $amount]],
            ]);

            return $voucher;
        });
    }

    /**
     * Which branch a voucher is filed under:
     * - someone tied to one branch: their own branch;
     * - a van salesman: the van's branch;
     * - anyone else (owner, other users, outsiders) issued under "All branches": the main branch;
     * - anyone else issued with a branch selected: their branch, else the selected one.
     */
    private function voucherBranch(int $storeId, ?User $driver, ?Warehouse $van): ?int
    {
        $selected = $this->access->branchId();

        if ($this->access->isBranchLocked()) {
            return $selected;
        }

        if ($van) {
            return $van->branch_id ?? $selected ?? $this->mainBranchId($storeId);
        }

        if (! $selected) {
            return $this->mainBranchId($storeId);
        }

        return $driver?->branch_id ?? $selected;
    }

    /** The branch flagged as main, or the first one created if there is no such flag. */
    private function mainBranchId(int $storeId): ?int
    {
        $query = fn () => DB::table('branches')->where('store_id', $storeId)
            ->when(Schema::hasColumn('branches', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'));

        foreach (['is_main', 'is_head_office', 'is_default'] as $flag) {
            if (Schema::hasColumn('branches', $flag) && ($id = $query()->where($flag, true)->value('id'))) {
                return (int) $id;
            }
        }

        $id = $query()->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Take a top-up back off a station: the money and the litres both come off, and the ledger entry is reversed.
     *
     * Topping up the wrong station is an easy mistake. The top-up is not deleted: it stays on the station's history
     * marked as undone, with a matching entry taking the litres and the money back off.
     */
    public function reverseTopUp(int $entryId, string $reason, User $actor): FuelStationEntry
    {
        return DB::transaction(function () use ($entryId, $reason, $actor) {
            $entry = FuelStationEntry::lockForUpdate()->findOrFail($entryId);

            abort_unless($entry->type === 'top_up', 422, 'Only a top-up can be taken back.');
            abort_if($entry->reversed_at !== null, 422, 'This top-up has already been taken back.');

            $station = FuelStation::findOrFail($entry->fuel_station_id);
            $amount = (int) $entry->amount;
            $litres = $entry->litres === null ? null : (float) $entry->litres;

            // Taking back more than is left would leave the station owing fuel it never had.
            abort_if($station->balance() - $amount < 0, 422,
                'That top-up has already been spent on vouchers, so it cannot be taken back. Void those vouchers first.');
            abort_if($litres !== null && round($station->litresBalance() - $litres, 2) < 0, 422,
                'Those litres have already been drawn on vouchers, so they cannot be taken back. Void those vouchers first.');

            $back = FuelStationEntry::create([
                'store_id' => $entry->store_id, 'fuel_station_id' => $entry->fuel_station_id, 'type' => 'reversal',
                'amount' => -$amount, 'litres' => $litres === null ? null : -$litres,
                'entry_date' => now()->toDateString(), 'method' => $entry->method,
                'reference' => $entry->reference, 'reverses_entry_id' => $entry->id, 'created_by' => $actor->id,
            ]);

            $posted = JournalEntry::withoutGlobalScopes()->where('store_id', $entry->store_id)
                ->where('posting_key', "fuel-topup:{$entry->id}")->first();
            if ($posted && $posted->reversed_at === null) {
                $this->ledger->reverse($posted->id, $actor, "Fuel top-up to {$station->name} taken back: {$reason}");
            }

            $entry->update(['reversed_at' => now(), 'reverse_reason' => $reason]);

            // The station's usual rate came from this top-up, so it falls back to the last one that still stands.
            $last = FuelStationEntry::where('fuel_station_id', $station->id)->where('type', 'top_up')
                ->whereNull('reversed_at')->whereNotNull('litres')->where('litres', '>', 0)
                ->orderByDesc('entry_date')->orderByDesc('id')->first();
            $station->update(['price_per_litre' => $last ? (int) round($last->amount / $last->litres) : null]);

            return $back;
        });
    }

    /** A driver handed a voucher back unused: the litres and the money go back to the station's balance, and the reason is kept. */
    public function void(int $id, string $reason, User $actor): FuelVoucher
    {
        return DB::transaction(function () use ($id, $reason, $actor) {
            $voucher = FuelVoucher::lockForUpdate()->findOrFail($id);

            abort_unless($voucher->status === 'issued', 422, 'This voucher has already been voided.');

            $amount = (int) ($voucher->amount_used ?? $voucher->amount);

            FuelStationEntry::create([
                'store_id' => $voucher->store_id, 'fuel_station_id' => $voucher->fuel_station_id, 'type' => 'reversal', 'amount' => $amount,
                'litres' => $voucher->litres, 'entry_date' => now()->toDateString(), 'reference' => $voucher->number,
                'fuel_voucher_id' => $voucher->id, 'created_by' => $actor->id,
            ]);

            $posted = JournalEntry::withoutGlobalScopes()->where('store_id', $voucher->store_id)->where('posting_key', "fuel-redeem:{$voucher->id}")->first();
            if ($posted && $posted->reversed_at === null) {
                $this->ledger->reverse($posted->id, $actor, "Fuel voucher {$voucher->number} voided: {$reason}");
            }

            $voucher->update(['status' => 'cancelled', 'cancelled_at' => now(), 'void_reason' => $reason, 'voided_by' => $actor->id]);

            return $voucher;
        });
    }

    private function code(int $storeId): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (FuelVoucher::withoutGlobalScopes()->where('store_id', $storeId)->where('code', $code)->exists());

        return $code;
    }
}