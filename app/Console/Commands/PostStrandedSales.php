<?php

namespace App\Console\Commands;

use App\Modules\FieldSales\Models\SyncIssue;
use App\Modules\FieldSales\Services\SyncService;
use App\Support\Tenancy\AccessScope;
use Illuminate\Console\Command;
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

    public function handle(SyncService $sync, AccessScope $access): int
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

        foreach ($issues as $issue) {
            $who = DB::table('users')->where('id', $issue->user_id)->value('name') ?? "user {$issue->user_id}";
            $total = $this->totalOf($issue);
            $label = sprintf('#%d  %s  %s  %s', $issue->id, str_pad($issue->client_ref, 14), str_pad($who, 24), $total);

            if (! $post) {
                $this->line("  {$label}");
                $this->line('       held up by: '.$issue->error);

                continue;
            }

            // The command runs from the terminal, where there is no signed-in user and so no branch in view; the sale
            // belongs to the van salesman's own branch and is written there.
            $result = $access->withoutScope(fn () => $sync->retry($issue, false, true));

            if (($result['status'] ?? '') === 'rejected') {
                $failed++;
                $this->line("  <fg=red>✗</> {$label}");
                $this->line('       still refused: '.($result['error'] ?? 'unknown'));

                continue;
            }

            $done++;
            $this->line("  <fg=green>✓</> {$label}  →  ".($result['number'] ?? $result['status'] ?? 'done'));
        }

        $this->newLine();

        if (! $post) {
            $this->info($issues->count().' stranded. None posted — add --post.');

            return self::SUCCESS;
        }

        $this->info("Posted {$done}.".($failed ? "  Still refused: {$failed}." : ''));
        $this->line('Vans that went below zero show the shortfall on their stock; settle it against the trip.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** The sale's value as the phone recorded it, so the list can be checked against the phone before posting. */
    private function totalOf(SyncIssue $issue): string
    {
        $kobo = collect($issue->payload['payments'] ?? [])->sum(fn ($p) => (int) ($p['amount'] ?? 0));

        return $kobo > 0 ? '₦'.number_format($kobo / 100, 2) : '(on credit)';
    }
}
