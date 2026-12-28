<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Tenancy\AccessScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Says exactly what one login can reach, and why.
 *
 * "She is ticked for both branches but only ever gets Loko" is a sentence with half a dozen possible causes: her
 * main branch, the branches ticked beside it, whether a branch is still active, and whether the branch she cannot
 * reach has anything in it to see. This prints all of them together so the answer is a fact rather than a guess.
 *
 *   php artisan users:access mercy@example.com
 *   php artisan users:access "Otei Mercy"
 */
class ShowUserAccess extends Command
{
    protected $signature = 'users:access {who : Email, or part of a name}';

    protected $description = 'Show which branches and warehouses a login can reach';

    public function handle(AccessScope $access): int
    {
        $who = (string) $this->argument('who');

        $users = User::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('email', $who)->orWhere('name', 'like', "%{$who}%"))
            ->orderBy('name')->limit(10)->get();

        if ($users->isEmpty()) {
            $this->error("Nobody matches \"{$who}\".");

            return self::FAILURE;
        }

        if ($users->count() > 1) {
            $this->line('More than one match — run it again with the email:');
            foreach ($users as $u) {
                $this->line("  {$u->name}  <{$u->email}>");
            }

            return self::SUCCESS;
        }

        $user = $users->first();
        $this->report($user, $access);

        return self::SUCCESS;
    }

    private function report(User $user, AccessScope $access): void
    {
        $this->newLine();
        $this->line("<options=bold>{$user->name}</>  <{$user->email}>".($user->is_active ? '' : '  <fg=red>(not active)</>'));

        $main = $user->branch_id ? DB::table('branches')->where('id', $user->branch_id)->value('name') : null;
        $this->line('  Main branch:   '.($main ?? 'none — treated as head office, sees the whole business'));

        $ticked = Schema::hasTable('user_branches')
            ? DB::table('user_branches')->join('branches', 'branches.id', '=', 'user_branches.branch_id')
                ->where('user_branches.user_id', $user->id)->pluck('branches.name')->all()
            : ['(the user_branches table does not exist — run php artisan migrate)'];

        $this->line('  Also ticked:   '.($ticked ? implode(', ', $ticked) : 'none'));

        // What the app itself works out, as the signed-in user, which is what actually decides what she sees.
        Auth::setUser($user);

        try {
            // With no main branch there is nothing to be tied to: head office works across the whole business.
            $names = $user->branch_id
                ? DB::table('branches')->whereIn('id', $access->allowedBranches($user))->orderBy('name')->pluck('name', 'id')
                : DB::table('branches')->where('store_id', $user->store_id)->where('is_active', true)
                    ->whereNull('deleted_at')->orderBy('name')->pluck('name', 'id');

            $this->line('  Can work in:   '.($names->isNotEmpty()
                ? $names->implode(', ').($user->branch_id ? '' : '   (every branch — head office)')
                : '<fg=red>nothing — this is the problem</>'));
            $this->newLine();

            if ($names->count() < 2 && $user->branch_id) {
                $this->line('  <fg=yellow>The branch switcher only appears when a login can work in two or more branches.</>');
                $this->newLine();
            }

            foreach ($names as $id => $name) {
                $warehouses = DB::table('warehouses')->where('branch_id', $id)->where('is_active', true)
                    ->orderBy('name')->pluck('name')->all();

                $this->line("  {$name}");
                $this->line('      warehouses: '.($warehouses ? implode(', ', $warehouses) : '<fg=red>none — so this branch looks empty to her</>'));
            }
        } finally {
            Auth::forgetGuards();
        }

        // Roles are held per business, so the business has to be named before they can be read at all. Without this
        // every login came back with no roles, which reads as "this person can do nothing" when it only meant the
        // command was not looking in the right place.
        app(PermissionRegistrar::class)->setPermissionsTeamId($user->store_id);
        $roles = $user->roles()->pluck('name');

        $this->newLine();
        $this->line('  Roles:         '.($roles->implode(', ') ?: '<fg=red>none — so every screen will refuse them</>'));
    }
}
