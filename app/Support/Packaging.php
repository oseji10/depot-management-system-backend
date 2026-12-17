<?php

namespace App\Support;

use App\Modules\Catalogue\Models\ProductUnit;

/**
 * The variations a product is sold in, for screens that have to write a quantity the way the depot counts it.
 *
 * Stock is kept in pieces behind the scenes, so a document line holding 720 is 30 crates of 24. A screen that prints
 * the stored number instead of asking for the variations shows "720", which means nothing to anyone on the floor.
 */
trait Packaging
{
    /**
     * Every active variation bigger than a single, biggest first, keyed by product.
     *
     * @param  array<int, int>  $productIds
     * @return array<int, array<int, array{name: string|null, factor: int}>>
     */
    protected function packsOf(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $regular = Qty::regularIds($productIds);

        return ProductUnit::query()
            ->whereIn('product_id', $productIds)->where('is_active', true)->where('is_base', false)->where('is_group', false)
            ->with('unit:id,name')->get()->filter(fn ($u) => $u->unit)
            ->groupBy('product_id')
            ->map(fn ($units) => $units->sortByDesc('factor')
                ->map(fn ($u) => Qty::pack(['name' => $u->unit->name, 'factor' => $u->factor], isset($regular[$u->product_id])))
                ->values()->all())
            ->all();
    }

    /**
     * What one of a product is called, or null where it is counted as a plain number (pieces are never named).
     *
     * @param  array<int, int>  $productIds
     * @return array<int, string|null>
     */
    protected function baseUnitsOf(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $regular = Qty::regularIds($productIds);

        return ProductUnit::query()->whereIn('product_id', $productIds)->where('is_base', true)
            ->with('unit:id,name')->get()
            ->mapWithKeys(fn ($u) => [$u->product_id => isset($regular[$u->product_id]) ? null : $u->unit?->name])
            ->all();
    }
}
