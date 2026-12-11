<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\FieldSales\Models\SyncIssue;
use App\Modules\FieldSales\Services\SyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\PermissionRegistrar;

/**
 * Auto sync for van sales: tries every turned-down sale, expense or customer again, as the van salesman who made it, so
 * the ones whose cause has been put right go through without anyone pressing Retry. Scheduled every 5 minutes.
 */
class RetrySyncIssues extends Command
{
    protected $signature = 'sync-issues:retry {--limit=200 : At most this many items in one run}';

    protected $description = 'Try turned-down van sales again (auto sync)';

    public function handle(SyncService $sync): int
    {
        $fixed = 0;
        $still = 0;
        $reps = SyncIssue::withoutGlobalScopes()->where('status', 'open')->distinct()->pluck('user_id');

        foreach ($reps as $repId) {
            $rep = User::find($repId);
            if (! $rep || ! $rep->store_id) {
                continue;
            }
            // Act as the van salesman, as if his device had sent it again.
            Auth::setUser($rep);
            app(PermissionRegistrar::class)->setPermissionsTeamId($rep->store_id);

            // Items that keep failing (10 tries or more) are tried at most once an hour.
            $r = $sync->retryOpen($rep->id, (int) $this->option('limit'), includeStubborn: true);
            $fixed += $r['fixed'];
            $still += $r['still'];
        }

        $this->info("Went through: {$fixed}. Still turned down: {$still}.");

        return self::SUCCESS;
    }
}
