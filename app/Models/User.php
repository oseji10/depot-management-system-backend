<?php

namespace App\Models;

use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Store;
use App\Support\Auditing\Auditable;
use App\Support\Tenancy\AccessScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use Auditable, HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected $guard_name = 'web';

    // is_super_admin is deliberately NOT fillable.
    protected $fillable = ['name', 'email', 'phone', 'password', 'store_id', 'branch_id', 'is_active'];

    protected $hidden = ['password', 'remember_token'];

    protected static function booted(): void
    {
        // Everyone who works in a business is listed as one of its people, so the daily report, alerts and the
        // business switcher find them. People added before this was done are filled in by a migration.
        static::saved(function (User $user) {
            if ($user->store_id && ! $user->is_super_admin && ($user->wasRecentlyCreated || $user->wasChanged('store_id')) && \Illuminate\Support\Facades\Schema::hasTable('user_stores')) {
                \Illuminate\Support\Facades\DB::table('user_stores')->insertOrIgnore([
                    'user_id' => $user->id, 'store_id' => $user->store_id, 'branch_id' => $user->branch_id,
                    'is_owner' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'archived_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'is_active' => 'boolean',
            'email_notifications' => 'boolean',
            'email_kinds' => 'array',
        ];
    }

    /** True for the business owner, whatever the Owner role has been renamed to. */
    public function isOwner(): bool
    {
        // Falls back to the name until the system_key migration has run, so an owner never loses access in between.
        return $this->roles->contains(fn ($r) => ($r->system_key ?? ($r->name === 'Owner' ? 'owner' : null)) === 'owner');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * The branch the login belongs to. Always found, whichever branch is picked in the switcher: otherwise a login with
     * several branches that picked another one looked "disabled" and was signed out.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScope(\App\Support\Tenancy\BranchScope::class);
    }

    /** Every branch this login may work in (their main branch included). */
    public function branches(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'user_branches')->withTimestamps();
    }

    /**
     * Users have no global scope (the auth guard loads them, which would recurse),
     * so every user query made on behalf of an actor MUST go through this scope.
     */
    public function scopeVisibleToActor(Builder $query): Builder
    {
        $access = app(AccessScope::class);

        if ($access->storeId() !== null) {
            $query->where('users.store_id', $access->storeId());
        } elseif (! $access->isSuperAdmin()) {
            $query->whereRaw('1 = 0');
        }

        if (($branchId = $access->branchId()) !== null) {
            $query->where(fn ($q) => $q->where('users.branch_id', $branchId)
                ->when(AccessScope::hasUserBranches(), fn ($w) => $w->orWhereIn('users.id', \Illuminate\Support\Facades\DB::table('user_branches')->where('branch_id', $branchId)->select('user_id'))));
        }

        return $query;
    }
}
