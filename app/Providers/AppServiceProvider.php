<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One instance per request: it remembers branch checks and can be switched to "unscoped" while a new business is set up.
        $this->app->scoped(\App\Support\Tenancy\AccessScope::class);
    }

    public function boot(): void
    {
        // A request that dies outright still tells the app why, instead of showing up as a CORS error.
        \App\Support\FatalErrorCors::register();

        // Email goes through Brevo's HTTP API whenever BREVO_API_KEY is set; otherwise the normal MAIL_* settings apply.
        \Illuminate\Support\Facades\Mail::extend('brevo', fn () => new \App\Mail\BrevoTransport((string) config('depot.brevo.key'), (int) config('depot.brevo.timeout', 10)));
        if (config('depot.brevo.key')) {
            config(['mail.mailers.brevo' => ['transport' => 'brevo'], 'mail.default' => 'brevo']);
        }

        // Super admins pass every permission check.
        Gate::before(function (User $user, string $ability) {
            if ($user->is_super_admin) {
                return true;
            }

            // A store's Owner can do everything inside their own store, including features added after the store was set up.
            if ($ability !== 'platform' && $user->store_id) {
                try {
                    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($user->store_id);

                    return $user->isOwner() ? true : null;
                } catch (\Throwable) {
                    return null;
                }
            }

            return null;
        });

        // Used by `can:platform` on routes that only super admins may reach.
        Gate::define('platform', fn (User $user) => $user->is_super_admin);
    }
}
