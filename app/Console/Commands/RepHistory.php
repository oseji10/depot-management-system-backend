<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\FieldSales\Services\RepRecords;
use App\Modules\Organization\Models\Warehouse;
use Illuminate\Console\Command;

/**
 * What is still linked to a van salesman, with dates, so test accounts can be checked and cleared.
 *
 *   php artisan reps:history                    every van salesman: history and leftovers, in counts
 *   php artisan reps:history 12                 one of them in detail (id or email), every linked record with its date
 *   php artisan reps:history 12 --delete        delete them, clearing leftovers of removed test records; refused if they have real history
 */
class RepHistory extends Command
{
    protected $signature = 'reps:history {rep?* : Van salesman ids or emails} {--store= : Only this store id} {--delete : Delete them (only those with no real history)} {--force : Do not ask before deleting}';

    protected $description = 'Show what is linked to van salesmen (sales, trips, stock, leftovers of deleted test data), and delete those with no history';

    public function handle(RepRecords $records): int
    {
        $reps = $this->reps();
        if ($reps->isEmpty()) {
            $this->warn('No van salesmen found.');

            return self::SUCCESS;
        }

        if (! $this->argument('rep')) {
            $this->table(['Id', 'Name', 'Email', 'Store', 'State', 'History', 'Leftovers'], $reps->map(function ($r) use ($records) {
                $scan = $records->scan($r['user'], $r['van']);

                return [$r['user']->id, $r['user']->name, $r['user']->email, $r['user']->store_id, $this->state($r['user']),
                    $records->historyText($scan) ?: 'none', (int) $scan->where('kind', 'leftover')->sum('count') ?: 'none'];
            })->all());
            $this->line('Run with an id to see every record with its date; add --delete to delete them.');
            if ($this->option('delete')) {
                $this->error('Name the van salesmen to delete (ids or emails), so nobody is deleted by mistake.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($reps as $r) {
            /** @var User $user */
            $user = $r['user'];
            $scan = $records->scan($user, $r['van']);
            $this->newLine();
            $this->info("{$user->name} (id {$user->id}, {$user->email}) · {$this->state($user)} · van: ".($r['van']?->name ?? 'none'));

            if ($this->argument('rep')) {
                if ($scan->isEmpty()) {
                    $this->line('   Nothing is linked to them.');
                }
                foreach ($scan as $f) {
                    $this->line(sprintf('   %s %s (%s.%s, on their %s)', $f['kind'] === 'history' ? 'HISTORY ' : 'leftover', $f['label'], $f['table'], $f['column'], $f['of']));
                    $rows = $records->rows($f);
                    if ($rows->isNotEmpty()) {
                        $this->table(['Id', 'What', 'When'], $rows->map(fn ($x) => [$x['id'], $x['what'], $x['at']])->all());
                    }
                    if ($f['count'] > $rows->count() && $rows->isNotEmpty()) {
                        $this->line("   (latest {$rows->count()} of {$f['count']})");
                    }
                }
            }

            if (! $this->option('delete')) {
                continue;
            }
            if ($history = $records->historyText($scan)) {
                $this->warn("   Not deleted: they have {$history}. Archive them from the Van Salesmen page instead.");
                $failed = true;

                continue;
            }
            if (! $r['van']) {
                $this->warn('   Not deleted: they have no van, so they are not a van salesman account.');

                continue;
            }
            if (\App\Modules\Inventory\Models\StockBalance::where('warehouse_id', $r['van']->id)->where('quantity', '<>', 0)->exists()) {
                $this->warn('   Not deleted: there is stock on their van. Check it in first.');
                $failed = true;

                continue;
            }
            $leftovers = (int) $scan->where('kind', 'leftover')->sum('count');
            if (! $this->option('force') && ! $this->confirm("Delete {$user->name}".($leftovers ? " and clear {$leftovers} leftover record(s)" : '').'?')) {
                continue;
            }
            try {
                $records->deleteRep($user, $r['van'], $scan);
                $this->info("   Deleted{$this->cleared($leftovers)}.");
            } catch (\Throwable $e) {
                $this->error('   Could not delete: '.$e->getMessage());
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return \Illuminate\Support\Collection<int, array{user:User, van:?Warehouse}> */
    private function reps()
    {
        $vans = Warehouse::withoutGlobalScopes()->where('type', 'van')->whereNotNull('assigned_user_id')
            ->when($this->option('store'), fn ($q, $s) => $q->where('store_id', $s))->get()->keyBy('assigned_user_id');

        $wanted = collect($this->argument('rep'));
        $users = User::query()->withoutGlobalScopes()
            ->when($wanted->isNotEmpty(), fn ($q) => $q->where(fn ($w) => $w->whereIn('id', $wanted->filter(fn ($v) => ctype_digit((string) $v)))->orWhereIn('email', $wanted)),
                fn ($q) => $q->whereIn('id', $vans->keys()))
            ->when($this->option('store'), fn ($q, $s) => $q->where('store_id', $s))
            ->orderBy('name')->get();

        foreach ($wanted as $w) {
            if (! $users->contains(fn ($u) => (string) $u->id === (string) $w || $u->email === $w)) {
                $this->warn("No user {$w}.");
            }
        }

        return $users->map(fn ($u) => ['user' => $u, 'van' => $vans[$u->id] ?? null])->values();
    }

    private function state(User $user): string
    {
        return $user->archived_at ? 'archived' : ($user->is_active ? 'active' : 'disabled');
    }

    private function cleared(int $n): string
    {
        return $n ? ", with {$n} leftover record(s) cleared" : '';
    }
}
