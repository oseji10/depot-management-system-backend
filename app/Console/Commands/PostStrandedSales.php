<?php

namespace App\Console\Commands;

use App\Modules\FieldSales\Models\SyncIssue;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\FieldSales\Services\SyncService;
use App\Modules\FieldSales\Services\TripService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Posts van sales that are stranded on a phone because the van they were sold from has since been emptied.
 *
 * A sale made on the road with no signal waits on the phone until it can be sent. If days pass before it gets
 * through, the trip is checked in and the van emptied, and by then the sale can no longer be posted: the stock it
 * needs is not there. The ordinary retry keeps refusing it, and the sale — real money, real goods, already with the
 * customer — sits on the phone for good.
 *
 * This puts those through, letting the van's stock go below zero. That shortfall is the point: it is the record that
 * goods left the van without being accounted for, and it shows up for the office to settle against the trip rather
 * than quietly disappearing.
 *
 * Nothing is posted without --post, so it can always be read first.
 *
 *   php artisan sales:post-stranded                       lists every stranded sale and what it would do
 *   php artisan sales:post-stranded --post                posts all of them
 *   php artisan sales:post-stranded --issue=41 --post     posts just that one (the id in the Issues list)
 *   php artisan sales:post-stranded --rep=7               only this van salesman's
 */
class PostStrandedSales extends Command
{
    protected $signature = 'sales:post-stranded
        {--issue=* : Only these sync issue ids}
        {--rep= : Only this van salesman (user id)}
        {--post : Actually post them (otherwise only report)}';

    protected $description = 'Post van sales stuck on a phone whose van has since been emptied';

    public function handle(SyncService $sync, TripService $trips): int
    {
        $issues = SyncIssue::withoutGlobalScopes()
            ->where('status', 'open')->where('kind', 'sale')
            ->when($this->option('issue'), fn ($q, $ids) => $q->whereIn('id', $ids))
            ->when($this->option('rep'), fn ($q, $rep) => $q->where('user_id', (int) $rep))
            ->orderBy('id')->get();

        if ($issues->isEmpty()) {
            $this->info('Nothing is stranded.');

            return self::SUCCESS;
        }

        $post = (bool) $this->option('post');
        $this->line($post ? 'Posting:' : 'Would post (run again with --post):');
        $this->newLine();

        $done = 0;
        $failed = 0;
        $touched = [];

        foreach ($issues as $issue) {
            $who = DB::table('users')->where('id', $issue->user_id)->value('name') ?? "user {$issue->user_id}";
            $total = $this->totalOf($issue);
            $label = sprintf('#%d  %s  %s  %s', $issue->id, str_pad($issue->client_ref, 14), str_pad($who, 24), $total);

            if (! $post) {
                $this->line("  {$label}");
                $this->line('       made at:    '.($issue->payload['sold_at'] ?? 'the phone did not say — it will go on his latest trip'));
                $this->line('       held up by: '.$issue->error);

                continue;
            }

            // Nobody is signed in at a terminal, and a sale cannot be written without knowing whose business and
            // branch it belongs to. It is posted as the van salesman who made it, which is also what keeps it in his
            // own branch and on his own trip.
            $rep = \App\Models\User::withoutGlobalScopes()->find($issue->user_id);

            if (! $rep) {
                $failed++;
                $this->line("  <fg=red>✗</> {$label}");
                $this->line('       the van salesman who made it no longer exists');

                continue;
            }

            Auth::setUser($rep);

            try {
                $result = $sync->retry($issue, false, true);
            } finally {
                Auth::forgetGuards();
            }

            if (($result['status'] ?? '') === 'rejected') {
                $failed++;
                $this->line("  <fg=red>✗</> {$label}");
                $this->line('       still refused: '.($result['error'] ?? 'unknown'));

                continue;
            }

            $done++;
            $sale = DB::table('sales')->where('id', $result['id'] ?? 0)->first(['trip_id', 'sold_at']);
            $trip = $sale?->trip_id ? DB::table('trips')->where('id', $sale->trip_id)->value('number') : null;

            $this->line("  <fg=green>✓</> {$label}  →  ".($result['number'] ?? $result['status'] ?? 'done')
                .($trip ? "   on {$trip}, booked ".substr((string) $sale->sold_at, 0, 16) : ''));

            if ($sale?->trip_id) {
                $touched[(int) $sale->trip_id] = true;
            }
        }

        $this->newLine();

        if (! $post) {
            $this->info($issues->count().' stranded. None posted — add --post.');

            return self::SUCCESS;
        }

        $this->info("Posted {$done}.".($failed ? "  Still refused: {$failed}." : ''));

        $this->restate($trips, array_keys($touched));

        $this->line('Vans that went below zero show the shortfall on their stock; settle it against the trip.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Puts the trips these sales landed on back in step with them.
     *
     * A trip's expected cash is worked out live while it is open and frozen the moment it is checked in. A sale
     * posted onto a trip that closed days ago would otherwise leave that trip still claiming the figure it was
     * closed on, so the money the salesman collected and never handed in would not show against him anywhere.
     *
     * @param  list<int>  $tripIds
     */
    private function restate(TripService $trips, array $tripIds): void
    {
        if (! $tripIds) {
            return;
        }

        $this->newLine();
        $this->line('Trips restated:');

        foreach (Trip::withoutGlobalScopes()->whereIn('id', $tripIds)->get() as $trip) {
            $was = (int) $trip->cash_expected;
            $now = $trips->cashExpected($trip);

            if ($was === $now) {
                $this->line("  {$trip->number}  unchanged at ₦".number_format($was / 100, 2)
                    .'  (the sale was booked outside this trip\'s dates — check it by hand)');

                continue;
            }

            $trip->update(['cash_expected' => $now, 'cash_variance' => (int) $trip->cash_handed_in - $now]);

            $this->line(sprintf('  %s  expected ₦%s → ₦%s, handed in ₦%s, short ₦%s',
                $trip->number, number_format($was / 100, 2), number_format($now / 100, 2),
                number_format((int) $trip->cash_handed_in / 100, 2), number_format(($now - (int) $trip->cash_handed_in) / 100, 2)));
        }
    }

    /** The sale's value as the phone recorded it, so the list can be checked against the phone before posting. */
    private function totalOf(SyncIssue $issue): string
    {
        $kobo = collect($issue->payload['payments'] ?? [])->sum(fn ($p) => (int) ($p['amount'] ?? 0));

        return $kobo > 0 ? '₦'.number_format($kobo / 100, 2) : '(on credit)';
    }
}
