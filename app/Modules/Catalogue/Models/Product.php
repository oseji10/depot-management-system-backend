<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Auditing\Auditable;
use App\Support\Tenancy\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    use Auditable, BelongsToStore;

    public const PACKAGING = ['rgb', 'pet', 'can', 'other'];

    protected $fillable = [
        'store_id', 'sku', 'name', 'brand', 'size_label', 'packaging', 'is_returnable', 'tracks_expiry', 'expiry_alert_days',
        'category_id', 'rebate_category_id', 'base_unit_id', 'units_per_case', 'is_active', 'image_path',
        'bottle_container_id', 'crate_container_id', 'is_bundle',
        'variation_type_id', 'sells_single', 'sells_variations', 'sells_group', 'kind',
    ];

    protected $hidden = ['image_path'];

    protected $appends = ['image_url', 'kind'];

    /** Relative API path of the picture (the version changes when the product is saved, so browsers refetch). */
    /** Bottles in a physical crate: the figure set on the product, else the largest pack it is sold in. */
    public function crateSize(): int
    {
        return (int) ($this->units_per_case ?: ($this->relationLoaded('units') ? $this->units->max('factor') : $this->units()->max('factor')) ?: 0);
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? "/products/{$this->id}/image?v=".($this->updated_at?->timestamp ?? 0) : null;
    }

    protected function casts(): array
    {
        return ['is_returnable' => 'boolean', 'tracks_expiry' => 'boolean', 'is_active' => 'boolean', 'is_bundle' => 'boolean', 'archived_at' => 'datetime',
            'sells_single' => 'boolean', 'sells_variations' => 'boolean', 'sells_group' => 'boolean'];
    }

    /**
     * Whether this "sold as" option may be sold right now. A product is sold up to three ways, each switched on or off:
     * Regular (its single item), Variation (its bigger packs/sizes) and Group (a mix of products sold as one).
     * An older bundle product is always sold as its bundle.
     */
    public function sells(ProductUnit $unit): bool
    {
        if (! $unit->is_active) {
            return false;
        }
        if ($unit->is_group ?? false) {
            return (bool) ($this->sells_group ?? false);
        }
        if ($this->is_bundle) {
            return true;
        }

        return $unit->is_base ? (bool) ($this->sells_single ?? true) : (bool) ($this->sells_variations ?? true);
    }

    /** regular | variation | group: the one way this product is sold. */
    public function getKindAttribute(): string
    {
        // As saved on the product form. A Regular product counted in pieces sells its pack behind the scenes.
        if (in_array($this->attributes['kind'] ?? null, ['regular', 'variation', 'group'], true) && ! $this->is_bundle) {
            return $this->attributes['kind'];
        }
        if ($this->is_bundle || (($this->sells_group ?? false) && ! ($this->sells_variations ?? false))) {
            return 'group';
        }

        return ($this->sells_variations ?? false) ? 'variation' : 'regular';
    }

    public function variationType(): BelongsTo
    {
        return $this->belongsTo(VariationType::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function rebateCategory(): BelongsTo
    {
        return $this->belongsTo(RebateCategory::class);
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class);
    }

    /** The products inside a bundle. */
    public function bundleItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductBundleItem::class, 'bundle_id');
    }
}
