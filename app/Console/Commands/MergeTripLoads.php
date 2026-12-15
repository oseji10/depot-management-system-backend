<?php

namespace App\Console\Commands;

use App\Modules\FieldSales\Models\Trip;
use App\Modules\FieldSales\Models\TripLoad;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Top-ups given before they joined the day's load each made their own load (and gate pass). This puts each day's
 * loads from the same warehouse together into the first one: one gate pass listing everything. Stock is not moved
 * again; the movements just point at the load they now belong to.
 *
 *   php artisan trips:merge-loads              open trips: what would be put together
 *   php artisan trips:merge-loads TRP-000020   one trip (number or id)
 *   php artisan trips:merge-loads --fix        make the changes
 */
class MergeTripLoads extends Command
{
    protected $signature = 'trips:merge-loads {trip? : Trip number or id (leave out for every open trip)} {--all : Closed trips too} {--fix : Make the changes (otherwise only report)}';

    protected $description = 'Put the same day\'s loads of a trip from one warehouse into one load (one gate pass)';

    public function handle(): int
    {
        $arg = $this->argument('trip');
        $trips = Trip::withoutGlobalScopes()
            ->when($arg, fn ($q) => $q->where(fn ($w) => $w->where('number', $arg)->orWhere('id', ctype_digit((string) $arg) ? (int) $arg : 0)))
            ->when(! $arg && ! $this->option('all'), fn ($q) => $q->where('status', 'open'))
            ->orderBy('id')->get();
        if ($trips->isEmpty()) {
            $this->warn('No trip found.');

            return self::SUCCESS;
        }

        $merged = 0;
        $found = 0;
        $this->line(sprintf('Looking at %d trip(s)%s.', $trips->count(), $arg ? '' : ($this->option('all') ? ', open and checked in' : ' still on the road (add --all for checked-in trips too)')));
        foreach ($trips as $trip) {
            $tz = DB::table('stores')->where('id', $trip->store_id)->value('timezone') ?: config('app.timezone');
            $groups = TripLoad::withoutGlobalScopes()->with('lines')->where('trip_id', $trip->id)->where('kind', 'issue')->orderBy('id')->get()
                ->groupBy(fn ($l) => $l->warehouse_id.'|'.$l->created_at->copy()->timezone($tz)->toDateString())
                ->filter(fn ($g) => $g->count() > 1);

            if ($arg && $groups->isEmpty()) {
                foreach (TripLoad::withoutGlobalScopes()->where('trip_id', $trip->id)->orderBy('id')->get() as $l) {
                    $this->line(sprintf('  %s load #%d: %s, from warehouse %d, %s', $trip->number, $l->id, $l->kind, $l->warehouse_id, $l->created_at->copy()->timezone($tz)->format('d M Y H:i')));
                }
            }
            foreach ($groups as $group) {
                $found++;
                $first = $group->first();
                $rest = $group->slice(1);
                $this->line(sprintf('%s: load #%d (%s) takes in %s', $trip->number, $first->id, $first->created_at->copy()->timezone($tz)->format('d M H:i'),
                    $rest->map(fn ($l) => '#'.$l->id.' ('.$l->created_at->copy()->timezone($tz)->format('H:i').', '.$l->lines->count().' product(s))')->implode(', ')));
                if (! $this->option('fix')) {
                    continue;
                }

                DB::transaction(function () use ($first, $rest) {
                    foreach ($rest as $load) {
                        foreach ($load->lines as $line) {
                            $same = $first->lines()->where('product_id', $line->product_id)->where('status', $line->status)->first();
                            $same ? $same->increment('quantity', $line->quantity) : $first->lines()->create(['product_id' => $line->product_id, 'status' => $line->status, 'quantity' => $line->quantity]);
                        }
                        DB::table('stock_movements')->where('source_type', $load->getMorphClass())->where('source_id', $load->id)->update(['source_id' => $first->id]);
                        if ($load->note && $load->note !== $first->note) {
                            $first->note = trim(($first->note ? $first->note.' / ' : '').$load->note);
                        }
                        $first->topped_up_at = $load->created_at;
                        $load->lines()->delete();
                        $load->delete();
                    }
                    $first->save();
                });
                $merged++;
            }
        }

        if ($found === 0) {
            $this->info('Nothing to put together: no trip here has two loads from the same warehouse on the same day.');
        } else {
            $this->info($this->option('fix') ? "Put together: {$merged} day(s) of loads." : "{$found} to put together. Nothing changed yet: run again with --fix.");
        }

        return self::SUCCESS;
    }
}
