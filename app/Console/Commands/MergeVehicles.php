<?php

namespace App\Console\Commands;

use App\Modules\Fleet\Models\Vehicle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Folds a vehicle that was entered twice into the one you are keeping, then removes the spare.
 *
 * The same lorry gets added a second time — a different spelling of the plate, a space in the wrong place — and by
 * the time anyone notices, fuel vouchers and trips have been raised against both. The screen then refuses to delete
 * it, rightly: deleting a vehicle with history behind it would orphan that history. The answer is not to force the
 * delete but to move the history across first, so nothing is lost and the spare has nothing left holding it.
 *
 * Everything moves: fuel vouchers, trips, documents and service records. Then the spare is deleted outright, so it
 * stops appearing in every list the way an inactive one still does.
 *
 *   php artisan vehicles:merge                      lists the vehicles so you can pick the ids
 *   php artisan vehicles:merge 7 12                 shows what moving 12 into 7 would do
 *   php artisan vehicles:merge 7 12 --post          does it
 */
class MergeVehicles extends Command
{
    protected $signature = 'vehicles:merge
        {keep? : The vehicle to keep (id)}
        {duplicate? : The vehicle to fold into it and remove (id)}
        {--post : Actually do it (otherwise only report)}';

    protected $description = 'Merge a duplicated vehicle into the one you are keeping and delete the spare';

    /** Where a vehicle leaves its history. */
    private const REFERENCES = [
        'fuel_vouchers' => 'fuel vouchers',
        'trips' => 'trips',
        'vehicle_documents' => 'documents',
        'vehicle_services' => 'service records',
    ];

    public function handle(): int
    {
        $keepId = $this->argument('keep');
        $dupId = $this->argument('duplicate');

        if (! $keepId || ! $dupId) {
            return $this->listVehicles();
        }

        $keep = Vehicle::withoutGlobalScopes()->find((int) $keepId);
        $dup = Vehicle::withoutGlobalScopes()->find((int) $dupId);

        if (! $keep || ! $dup) {
            $this->error('One of those ids is not a vehicle. Run it with no arguments to see the list.');

            return self::FAILURE;
        }

        if ($keep->id === $dup->id) {
            $this->error('Those are the same vehicle.');

            return self::FAILURE;
        }

        if ($keep->store_id !== $dup->store_id) {
            $this->error('Those two belong to different businesses, so they are not duplicates of each other.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->line("  Keeping: <options=bold>{$keep->reg_no}</>".($keep->nickname ? " ({$keep->nickname})" : "")."  id {$keep->id}");
        $this->line("  Folding in: <options=bold>{$dup->reg_no}</>".($dup->nickname ? " ({$dup->nickname})" : "")."  id {$dup->id}");
        $this->newLine();

        $counts = [];

        foreach (self::REFERENCES as $table => $label) {
            $n = DB::table($table)->where('vehicle_id', $dup->id)->count();
            $counts[$table] = $n;
            $this->line(sprintf('      %-16s %s', $label, $n ?: 'none'));
        }

        if (! $this->option('post')) {
            $this->newLine();
            $this->info('Nothing moved — add --post to carry it out.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($keep, $dup, $counts) {
            foreach (array_keys(self::REFERENCES) as $table) {
                if ($counts[$table]) {
                    DB::table($table)->where('vehicle_id', $dup->id)->update(['vehicle_id' => $keep->id]);
                }
            }

            // The vouchers also carry the plate as plain text for the forecourt to read, so that follows too.
            DB::table('fuel_vouchers')->where('vehicle_id', $keep->id)->where('vehicle', $dup->reg_no)
                ->update(['vehicle' => $keep->reg_no]);

            $dup->forceDelete();
        });

        $this->newLine();
        $this->info("Done. Everything now sits under {$keep->reg_no}, and {$dup->reg_no} is gone.");

        return self::SUCCESS;
    }

    /** With no ids given, show what there is — duplicates usually jump out of the list. */
    private function listVehicles(): int
    {
        $vehicles = Vehicle::withoutGlobalScopes()->orderBy('reg_no')->get();

        if ($vehicles->isEmpty()) {
            $this->info('No vehicles.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('  <options=bold>id    plate                  used by</>');

        foreach ($vehicles as $v) {
            $used = [];

            foreach (self::REFERENCES as $table => $label) {
                if ($n = DB::table($table)->where('vehicle_id', $v->id)->count()) {
                    $used[] = "{$n} {$label}";
                }
            }

            $this->line(sprintf('  %-5s %-22s %s', $v->id, $v->reg_no.($v->status === 'active' ? '' : " ({$v->status})"),
                $used ? implode(', ', $used) : 'nothing yet — safe to delete on screen'));
        }

        $this->newLine();
        $this->line('  Then: php artisan vehicles:merge <keep-id> <duplicate-id> --post');

        return self::SUCCESS;
    }
}
