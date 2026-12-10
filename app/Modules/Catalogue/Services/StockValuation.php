<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Models\Product;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What stock on hand is worth, product by product, the same way everywhere (Products page, Analytics):
 *  - at selling price: today's price of the ways the product is really sold. The single item's own price when the single
 *    item is sold, else the cheapest per item of its packs (never overstated). A price left on a way the product is no
 *    longer sold, e.g. a crate price on the hidden single bottle from an old upload, is ignored.
 *  - at cost: the average cost of what was received (product_costs), else the cost price set on the product (by the same
 *    rule as prices).
 * Quantities are the hidden count (single items); amounts are kobo.
 */
class StockValuation
{
    public function __construct(private PriceResolver $prices)
    {
    }

    /**
     * @param  Collection<int, Product>  $products  with units (active) and units.unit loaded
     * @param  array<int, int>|Collection  $stock  product_id => saleable quantity
     * @return array{retail:int, inventory:int, without_price:int, without_cost:int, rows: list<array>}
     */
    public function value(Collection $products, $stock, int $storeId): array
    {
        $prices = $this->prices->effective()->keyBy('product_unit_id');
        $costs = DB::table('product_costs')->where('store_id', $storeId)->get(['product_id', 'value', 'quantity'])->keyBy('product_id');

        $retail = 0;
        $inventory = 0;
        $noPrice = 0;
        $noCost = 0;
        $rows = [];
        foreach ($products as $p) {
            $qty = (int) ($stock[$p->id] ?? 0);
            if ($qty <= 0 || $p->is_bundle) {
                continue;
            }
            $sell = self::perItem($p, fn ($u) => isset($prices[$u->id]) ? Money::kobo($prices[$u->id]['price']) : null);
            $c = $costs[$p->id] ?? null;
            $cost = $c && $c->quantity > 0 && $c->value > 0 ? $c->value / $c->quantity
                : self::perItem($p, fn ($u) => $u->cost_price !== null ? Money::kobo($u->cost_price) : null);

            $r = $sell !== null ? (int) round($qty * $sell) : 0;
            $i = $cost !== null ? (int) round($qty * $cost) : 0;
            $retail += $r;
            $inventory += $i;
            $noPrice += $sell === null ? 1 : 0;
            $noCost += $cost === null ? 1 : 0;
            $rows[] = ['id' => $p->id, 'name' => $p->name, 'stock' => \App\Support\Qty::text($p, $qty), 'retail' => $r, 'inventory' => $i,
                'has_price' => $sell !== null, 'has_cost' => $cost !== null];
        }

        return ['retail' => $retail, 'inventory' => $inventory, 'without_price' => $noPrice, 'without_cost' => $noCost,
            'rows' => collect($rows)->sortByDesc('retail')->values()->all()];
    }

    /** Amount per single item (kobo) from the ways the product is sold now; null when none has an amount. */
    public static function perItem(Product $p, callable $amount): ?float
    {
        $best = null;
        foreach ($p->units as $u) {
            if (($u->is_group ?? false) || ! $p->sells($u)) {
                continue;
            }
            $a = $amount($u);
            if ($a !== null && $a > 0) {
                $each = $a / max(1, (int) $u->factor);
                if ($u->is_base) {
                    return $each;
                }
                $best = $best === null ? $each : min($best, $each);
            }
        }

        return $best;
    }
}
