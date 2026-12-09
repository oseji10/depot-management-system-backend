<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Auditing\Auditable;
use App\Support\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductUnit extends Model
{
    use Auditable, BelongsToStore;

    protected $fillable = ['store_id', 'product_id', 'unit_id', 'factor', 'quantity', 'barcode', 'cost_price', 'is_base', 'is_group', 'is_active'];

    /**
     * Cost prices are sensitive: hidden everywhere (van app, tills, sales screens) unless a screen for people who may see
     * prices shows them on purpose (ProductUnit::showCosts).
     */
    protected $hidden = ['cost_price'];

    protected function casts(): array
    {
        return ['factor' => 'integer', 'cost_price' => 'float', 'is_base' => 'boolean', 'is_group' => 'boolean', 'is_active' => 'boolean'];
    }

    /** Shows the cost price on these product units when the person may see prices (pricing.view). */
    public static function showCosts(iterable $units, ?\App\Models\User $user): void
    {
        if (! $user?->can('pricing.view')) {
            return;
        }
        foreach ($units as $u) {
            $u->makeVisible('cost_price');
        }
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }
}
