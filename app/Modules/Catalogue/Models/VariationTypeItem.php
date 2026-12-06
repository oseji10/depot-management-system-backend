<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One sub-variation of a variation type: a variation name, an optional value and its usual quantity. */
class VariationTypeItem extends Model
{
    use BelongsToStore;

    protected $fillable = ['store_id', 'variation_type_id', 'unit_id', 'quantity', 'value', 'sort_order'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'sort_order' => 'integer'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
