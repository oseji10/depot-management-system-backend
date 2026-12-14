<?php

namespace App\Modules\Sales\Models;

use App\Models\User;
use App\Support\Auditing\Auditable;
use App\Support\Tenancy\BelongsToStore;
use App\Support\Tenancy\BranchScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SaleReturn extends Model
{
    use Auditable, BelongsToStore, BranchScoped;

    protected $guarded = [];

    protected $appends = ['open_amount'];

    protected function casts(): array
    {
        return ['returned_at' => 'datetime', 'credited_at' => 'datetime'];
    }

    /**
     * What the business still owes the customer on this credit note: the value not taken off their balance, not paid
     * back when it was issued, and not settled since (kept as exchange credit, or "pay back later").
     */
    public function getOpenAmountAttribute(): int
    {
        // A return whose credit note is not issued yet (or that gets none) owes nothing yet.
        if (($this->credit_status ?? 'issued') !== 'issued') {
            return 0;
        }

        return max(0, (int) $this->total - (int) $this->applied_to_balance - (int) $this->refunded - (int) ($this->settled ?? 0));
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(CreditNoteSettlement::class)->orderBy('settled_at')->orderBy('id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Where the returned goods were put back: the shop or van they came from, or the branch's main warehouse. */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Organization\Models\Warehouse::class)->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Who issued the credit note (or closed the return with no credit). */
    public function creditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credited_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SaleReturnLine::class);
    }
}
