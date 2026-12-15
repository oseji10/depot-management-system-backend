<?php

namespace App\Modules\Sales\Services;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductCategory;
use App\Modules\Containers\Models\ContainerType;
use App\Modules\Catalogue\Services\PriceResolver;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Sales\Models\PosTerminal;
use App\Support\Money;

/** What a till needs to sell from one warehouse (or van): sellable products, today's prices in kobo, and stock on hand. */
class PosCatalogue
{
    public function __construct(private PriceResolver $prices)
    {
    }

    /**
     * Bank accounts a customer's transfer can land in: the main Bank account plus every bank account the business added.
     * Each says which card machines settle into it, so the till can show them as "POS" accounts.
     */
    public static function transferAccounts()
    {
        $machines = PosTerminal::where('is_active', true)->whereNotNull('account_id')->get(['id', 'account_id'])->groupBy('account_id');

        return \App\Modules\Accounting\Models\Account::where('type', 'asset')->where('is_active', true)
            ->where(fn ($q) => $q->where('is_bank', true)->orWhere('role', 'bank'))->orderBy('code')
            ->get(['id', 'code', 'name', 'role', 'bank_name', 'account_number', 'account_name'])
            ->map(fn ($a) => [
                'id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'bank_name' => $a->bank_name,
                'account_number' => $a->account_number, 'account_name' => $a->account_name,
                'is_main' => $a->role === 'bank', 'terminal_ids' => ($machines[$a->id] ?? collect())->pluck('id')->values(),
            ])->values();
    }

    /**
     * On a van, a customer's transfer goes to the van salesman's own card machine account, so only that account is shown.
     * A machine with no settlement account set falls back to the main bank account (the money must be booked somewhere).
     */
    public static function vanAccounts($terminals)
    {
        $all = self::transferAccounts();
        $own = $all->filter(fn ($a) => $terminals->pluck('account_id')->filter()->contains($a['id']))->values();

        return $own->isNotEmpty() ? $own : $all->where('is_main', true)->values();
    }

    /** $forUserId: whose card machines to offer (a van salesman's, when his sale is entered for him at the depot). */
    public function build(Warehouse $warehouse, ?int $forUserId = null): array
    {
        $effective = $this->prices->effective()->keyBy('product_unit_id');

        // The warehouse is already one this person may sell from; its stock is its stock, whichever branch a row was written in.
        $stock = StockBalance::withoutGlobalScope(\App\Support\Tenancy\BranchScope::class)->where('warehouse_id', $warehouse->id)->where('status', 'saleable')->pluck('quantity', 'product_id');

        $products = Product::where('is_active', true)
            ->with(['units' => fn ($q) => $q->where('is_active', true)->orderBy('factor'), 'units.unit:id,name,abbreviation'])
            ->orderBy('name')->get();

        // A bundle's stock is how many can be made from what is on the shelf here.
        $bundles = app(\App\Modules\Catalogue\Services\BundleStock::class);
        $bundleIds = $products->filter(fn (Product $p) => $p->is_bundle)->pluck('id');
        $bundleStock = $bundleIds->isEmpty() ? [] : $bundles->available($bundleIds, $stock->all());
        // Same for a product's Group option (a mix of products sold as one): how many groups the shelf can make.
        $groupUnits = $products->filter(fn (Product $p) => ! $p->is_bundle && ($p->sells_group ?? false))
            ->mapWithKeys(fn (Product $p) => [$p->id => $p->units->firstWhere('is_group', true)?->unit_id])->filter();
        $groupStock = $groupUnits->isEmpty() ? [] : $bundles->available($groupUnits->keys(), $stock->all(), $groupUnits->all());

        $rows = $products->map(function (Product $p) use ($effective, $stock, $bundleStock, $groupStock) {
            $units = $p->units->filter(fn ($u) => isset($effective[$u->id]) && $p->sells($u))->map(function ($u) use ($effective, $groupStock, $p) {
                $price = $effective[$u->id];

                return [
                    'product_unit_id' => $u->id, 'unit_id' => $u->unit_id, 'name' => $u->unit?->name, 'abbreviation' => $u->unit?->abbreviation,
                    'factor' => $u->factor, 'barcode' => $u->barcode, 'price' => Money::kobo($price['price']),
                    'original_price' => $price['original_price'] !== null ? Money::kobo($price['original_price']) : null,
                    'is_promo' => $price['is_promo'],
                    // A Group option sells from the products inside it: its own count of how many can be made.
                    'is_group' => (bool) ($u->is_group ?? false), 'stock' => ($u->is_group ?? false) ? (int) ($groupStock[$p->id] ?? 0) : null,
                ];
            })->values();

            return [
                'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'brand' => $p->brand, 'size_label' => $p->size_label,
                'packaging' => $p->packaging, 'category_id' => $p->category_id, 'is_returnable' => $p->is_returnable, 'image_url' => $p->image_url,
                'bottle_container_id' => $p->bottle_container_id, 'crate_container_id' => $p->crate_container_id, 'crate_size' => $p->crateSize(),
                'stock' => $p->is_bundle ? ($bundleStock[$p->id] ?? 0) : (int) ($stock[$p->id] ?? 0), 'is_bundle' => (bool) $p->is_bundle, 'units' => $units,
            ];
        })->filter(fn ($p) => $p['units']->isNotEmpty())
            // A van sells only what was loaded onto it: products with stock on the van (or a mix the van can make up).
            ->when($warehouse->isVan(), fn ($c) => $c->filter(fn ($p) => $p['stock'] > 0 || $p['units']->contains(fn ($u) => $u['is_group'] && ($u['stock'] ?? 0) > 0)))
            ->values();

        // Active products that have stock here but no price, so they can't be sold yet. The till tells the user about them.
        $unpriced = $products->filter(fn (Product $p) => ($stock[$p->id] ?? 0) > 0 && ! $p->units->contains(fn ($u) => isset($effective[$u->id])));
        $terminals = PosTerminal::usableAt($warehouse->branch_id, $forUserId ?? (int) auth()->id())->orderBy('name')->get(['id', 'name', 'provider', 'account_id']);

        // Why: a price may exist, but in a list the till does not use (not the default one, or a promo that is not running).
        $elsewhere = \Illuminate\Support\Facades\DB::table('product_prices')->join('price_lists', 'price_lists.id', '=', 'product_prices.price_list_id')
            ->join('product_units', 'product_units.id', '=', 'product_prices.product_unit_id')
            ->whereIn('product_units.product_id', $unpriced->pluck('id'))
            ->get(['product_units.product_id', 'price_lists.name', 'price_lists.type', 'price_lists.is_default', 'price_lists.is_active', 'price_lists.starts_on', 'price_lists.ends_on'])
            ->groupBy('product_id');
        $default = \App\Modules\Catalogue\Models\PriceList::where('is_default', true)->first();

        $unpriced = $unpriced->map(fn (Product $p) => [
            'id' => $p->id, 'name' => $p->name, 'sku' => $p->sku, 'size_label' => $p->size_label, 'category_id' => $p->category_id, 'image_url' => $p->image_url,
            'why' => match (true) {
                ! $default || ! $default->is_active => 'The default price list is switched off.',
                $twin = $products->first(fn (Product $o) => $o->id !== $p->id && mb_strtolower(trim($o->name)) === mb_strtolower(trim($p->name))) =>
                    "There are two products with this name (codes {$p->sku} and {$twin->sku}). The price may have been set on the other one; this one, which holds the stock, has none.",
                $p->units->isEmpty() => 'It has no active unit to sell in.',
                isset($elsewhere[$p->id]) => 'It is priced in "'.$elsewhere[$p->id]->pluck('name')->unique()->implode('", "').'" but not in "'.$default->name.'", the list the till uses.',
                default => 'No price is set for it in "'.$default->name.'".',
            },
        ])->values();

        return [
            'warehouse' => ['id' => $warehouse->id, 'name' => $warehouse->name, 'branch_id' => $warehouse->branch_id],
            'categories' => ProductCategory::orderBy('name')->get(['id', 'name']),
            'terminals' => $terminals,
            'transfer_accounts' => $warehouse->isVan() ? self::vanAccounts($terminals) : self::transferAccounts(),
            'containers' => ContainerType::where('is_active', true)->orderBy('name')->get(['id', 'name', 'kind', 'deposit']),
            'products' => $rows,
            'unpriced' => $unpriced,
            'mix_layouts' => ! config('depot.mixed_crates') ? [] : \App\Modules\Sales\Models\MixLayout::where('is_active', true)->orderBy('row_size')->orderBy('row_count')->get(['id', 'name', 'row_count', 'row_size']),
        ];
    }
}
