<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Auditing\Auditable;
use App\Support\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A named set of sub-variations shared by products, e.g. "Coke-Fanta-Sprite": Small, Medium, Large. */
class VariationType extends Model
{
    use Auditable, BelongsToStore;

    protected $fillable = ['store_id', 'name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(VariationTypeItem::class)->orderBy('sort_order')->orderBy('quantity');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
