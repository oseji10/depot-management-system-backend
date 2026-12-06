<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Auditing\Auditable;
use App\Support\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;

/**
 * How a product is packed (RGB glass bottle, PET, Can...). Each business keeps its own list. The code is what products store,
 * so renaming a type never touches the products. "Returnable" ticks Returnable on new products of this type, and the usual
 * unit names the single item (Bottle, Can).
 */
class PackagingType extends Model
{
    use Auditable, BelongsToStore;

    protected $fillable = ['store_id', 'code', 'name', 'is_returnable', 'usual_unit', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['is_returnable' => 'boolean', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }
}
