<?php

namespace App\Support\Imports;

use App\Models\User;
use App\Modules\Catalogue\Models\PriceList;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\ProductPrice;
use App\Modules\Catalogue\Models\ProductUnit;
use App\Modules\Catalogue\Services\UnitNames;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Services\DocumentNumber;
use App\Modules\Inventory\Support\StockStatus;
use App\Modules\Organization\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Products from an export. New products get the chosen category and base unit and a price in the standard list. Stock
 * is never put straight on the shelf: counts become ONE pending opening-balance adjustment per batch, which someone
 * approves on the Stock adjustments page like any other.
 */
class ProductImporter
{
    /**
     * @param  list<string>  $soldAs  how new products are sold when the file does not say: any of single, variations, group
     * @param  int|null  $variationTypeId  the variation type for new products sold in variations, when the file names none
     */
    public function __construct(private int $storeId, private User $actor, private ?int $categoryId, private ?int $baseUnitId, private ?Warehouse $warehouse,
        private array $soldAs = ['single'], private ?int $variationTypeId = null)
    {
    }

    /** "Regular, Variation", "Group", "single + variations"... → the switches. Empty → null (use the screen's choice). */
    public static function soldAsFrom(?string $v): ?array
    {
        $parts = preg_split('/[,;\/+&]|\band\b/i', mb_strtolower((string) $v), -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if (preg_match('/^(regular|single|singles?|piece)/', $p)) {
                $out['single'] = true;
            } elseif (preg_match('/^variation|^sizes?|^packs?/', $p)) {
                $out['variations'] = true;
            } elseif (preg_match('/^group|^bundle|^mix/', $p)) {
                $out['group'] = true;
            }
        }

        return $out ? array_keys($out) : null;
    }

    /** "Small:1, Medium:6, Large:24" (or "Small = 1") → [['name' => 'Small', 'quantity' => 1], ...]. */
    public static function subsFrom(?string $v): array
    {
        $out = [];
        foreach (preg_split('/[,;\n]/', (string) $v, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('/^\s*(.+?)\s*(?:[:=x×]\s*(\d+))?\s*$/u', $part, $m) && trim($m[1]) !== '') {
                $out[] = ['name' => mb_substr(trim($m[1]), 0, 50), 'quantity' => isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null];
            }
        }

        return $out;
    }

    private array $typeCache = [];

    /** The row's Variation type (made from its Sub-variations if it is new), or the one chosen on screen. */
    private function variationTypeFor(array $row, array $subs): ?\App\Modules\Catalogue\Models\VariationType
    {
        $name = Cell::text($row, 'Variation type', 120);
        if ($name === null) {
            return $this->variationTypeId ? \App\Modules\Catalogue\Models\VariationType::with('items.unit')->find($this->variationTypeId) : null;
        }

        $key = mb_strtolower($name);
        if (isset($this->typeCache[$key])) {
            return $this->typeCache[$key];
        }

        $type = \App\Modules\Catalogue\Models\VariationType::with('items.unit')->whereRaw('LOWER(name) = ?', [$key])->first();
        if (! $type) {
            if ($subs === []) {
                throw new \RuntimeException("there is no variation type called \"{$name}\". Add its sub-variations in the Sub-variations column (e.g. Small:1, Medium:6, Large:24) to create it, or add it on the Variations page.");
            }
            $type = \App\Modules\Catalogue\Models\VariationType::create(['store_id' => $this->storeId, 'name' => $name, 'is_active' => true]);
            foreach ($subs as $i => $sub) {
                \App\Modules\Catalogue\Models\VariationTypeItem::create([
                    'store_id' => $this->storeId, 'variation_type_id' => $type->id, 'unit_id' => UnitNames::find($this->storeId, $sub['name']),
                    'quantity' => $sub['quantity'], 'sort_order' => $i,
                ]);
            }
            $type->load('items.unit');
        }

        return $this->typeCache[$key] = $type;
    }

    /**
     * The product's variations: the type's sub-variations with their quantities (the row's Sub-variations column can change
     * them). Stock is counted in the smallest when each other one is a whole number of it; otherwise (e.g. 4, 6, 12 and 24
     * bottles) in single items (Pcs), which are not sold on their own (`singles`).
     *
     * @return array{base: array{unit_id: int, quantity: ?int}, others: list<array{unit_id: int, factor: int, quantity: int}>}
     */
    private function variationPlan(?\App\Modules\Catalogue\Models\VariationType $type, array $subs): array
    {
        $items = [];
        foreach ($type?->items ?? [] as $item) {
            $items[mb_strtolower($item->unit->name)] = ['name' => $item->unit->name, 'quantity' => $item->quantity];
        }
        foreach ($subs as $sub) {
            $items[mb_strtolower($sub['name'])] = ['name' => $sub['name'], 'quantity' => $sub['quantity'] ?? ($items[mb_strtolower($sub['name'])]['quantity'] ?? null)];
        }
        if ($items === []) {
            throw new \RuntimeException('it is sold in variations but has no Variation type or Sub-variations.');
        }

        $items = array_values($items);
        if (count($items) === 1) {
            return ['base' => ['unit_id' => UnitNames::find($this->storeId, $items[0]['name']), 'quantity' => $items[0]['quantity']], 'others' => []];
        }
        foreach ($items as $it) {
            if (! $it['quantity']) {
                throw new \RuntimeException("give {$it['name']} a quantity (e.g. {$it['name']}:24), so its variations can be counted together.");
            }
        }
        usort($items, fn ($a, $b) => $a['quantity'] <=> $b['quantity']);
        $min = $items[0]['quantity'];
        $others = [];
        foreach (array_slice($items, 1) as $i => $it) {
            if ($it['quantity'] === $items[$i]['quantity']) {
                throw new \RuntimeException("{$it['name']} and {$items[$i]['name']} have the same quantity ({$it['quantity']}). Give each variation a different one.");
            }
        }
        if (collect($items)->contains(fn ($it) => $it['quantity'] % $min !== 0)) {
            return ['singles' => true, 'base' => ['unit_id' => UnitNames::find($this->storeId, 'Pcs'), 'quantity' => 1],
                'others' => array_map(fn ($it) => ['unit_id' => UnitNames::find($this->storeId, $it['name']), 'factor' => (int) $it['quantity'], 'quantity' => (int) $it['quantity']], $items)];
        }
        foreach (array_slice($items, 1) as $it) {
            $others[] = ['unit_id' => UnitNames::find($this->storeId, $it['name']), 'factor' => intdiv($it['quantity'], $min), 'quantity' => $it['quantity']];
        }

        return ['base' => ['unit_id' => UnitNames::find($this->storeId, $items[0]['name']), 'quantity' => $min], 'others' => $others];
    }

    /** "COKE50 x 4; Fanta 50cl x 4 Crate" → what goes in the group (by Product ID or name, optionally in a variation). */
    private function groupItems(?string $v, Product $self): array
    {
        $rows = [];
        foreach (preg_split('/[;\n]/', (string) $v, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (! preg_match('/^\s*(.+?)\s*[x×*]\s*(\d+)\s*(.*)$/iu', $part, $m)) {
                throw new \RuntimeException("cannot read \"".trim($part)."\" in Group items. Write it like COKE50 x 4; FANTA50 x 4.");
            }
            $ref = trim($m[1]);
            $part = Product::with('units.unit')->where('sku', $ref)->first() ?? Product::with('units.unit')->whereRaw('LOWER(name) = ?', [self::key($ref)])->first()
                ?? throw new \RuntimeException("\"{$ref}\" in Group items is not a product yet. Put it higher up in the file, or add it first.");
            if ($part->is_bundle) {
                throw new \RuntimeException("{$part->name} is a bundle and cannot go inside a group.");
            }
            $unitName = trim($m[3]);
            $unit = $unitName === '' ? $part->units->firstWhere('is_base', true)
                : $part->units->first(fn ($u) => $u->is_active && ! $u->is_group && mb_strtolower($u->unit?->name ?? '') === mb_strtolower($unitName));
            if (! $unit) {
                throw new \RuntimeException("{$part->name} is not sold as {$unitName}.");
            }
            $key = "{$part->id}:{$unit->unit_id}";
            $rows[$key] = [
                'bundle_id' => $self->id, 'product_id' => $part->id, 'unit_id' => $unit->unit_id,
                'quantity' => ($rows[$key]['quantity'] ?? 0) + (int) $m[2], 'base_quantity' => ($rows[$key]['base_quantity'] ?? 0) + (int) $m[2] * $unit->factor,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }

        return array_values($rows);
    }

    private array $packagingCache = [];

    /** The row's Packaging type (a new name becomes a new type), else worked out from the product name. */
    private function packagingFor(array $row, string $name): \App\Modules\Catalogue\Models\PackagingType
    {
        $typed = Cell::text($row, 'Packaging type', 60) ?? Cell::text($row, 'Packaging', 60);
        $key = mb_strtolower($typed ?? '#'.self::packaging($name));

        return $this->packagingCache[$key] ??= (function () use ($typed, $name) {
            $found = \App\Modules\Catalogue\Support\PackagingTypes::match($this->storeId, $typed ?? self::packaging($name));
            if ($found) {
                return $found;
            }
            if ($typed === null) {
                return \App\Modules\Catalogue\Support\PackagingTypes::match($this->storeId, 'other');
            }

            return \App\Modules\Catalogue\Models\PackagingType::create([
                'store_id' => $this->storeId, 'code' => \App\Modules\Catalogue\Support\PackagingTypes::codeFor($this->storeId, $typed), 'name' => mb_substr($typed, 0, 60), 'is_returnable' => false, 'is_active' => true,
            ]);
        })();
    }

    private array $unitCache = [];

    /** The sheet's own Unit column wins; otherwise the product name says (RGB = Bottle, PET = Plastic bottle, CAN = Can); otherwise the unit chosen on screen. */
    private function unitFor(array $row, \App\Modules\Catalogue\Models\PackagingType $packaging): int
    {
        $name = Cell::text($row, 'Unit', 50) ?? $packaging->usual_unit;

        if ($name === null) {
            return $this->baseUnitId ?? $this->unitCache['_'] ??= UnitNames::find($this->storeId, 'Bottle');
        }

        return $this->unitCache[mb_strtolower($name)] ??= UnitNames::find($this->storeId, $name);
    }

    private array $categoryCache = [];

    /** The file's Category column (created if new); otherwise the category picked on screen; otherwise "General". */
    private function categoryFor(array $row): int
    {
        $name = Cell::text($row, 'Category', 100);

        if ($name === null && $this->categoryId) {
            return $this->categoryId;
        }

        $name ??= 'General';
        $key = mb_strtolower($name);

        return $this->categoryCache[$key] ??= (\App\Modules\Catalogue\Models\ProductCategory::query()->whereRaw('LOWER(name) = ?', [$key])->value('id')
            ?? \App\Modules\Catalogue\Models\ProductCategory::create(['store_id' => $this->storeId, 'name' => $name, 'is_active' => true])->id);
    }

    /** "RGB", "PET", "Can", "Other" in the file's Packaging column. */
    private static function packagingFrom(?string $v): ?string
    {
        return match (mb_strtolower(trim((string) $v))) {
            'rgb', 'glass', 'returnable glass bottle', 'glass bottle' => 'rgb',
            'pet', 'plastic', 'plastic bottle' => 'pet',
            'can', 'cans', 'canned' => 'can',
            'other' => 'other',
            default => null,
        };
    }

    public static function packaging(string $name): string
    {
        $n = mb_strtolower($name);

        return match (true) {
            (bool) preg_match('/\brgb\b/', $n) => 'rgb',
            (bool) preg_match('/\bpet\b/', $n) => 'pet',
            (bool) preg_match('/\bcan\b/', $n) => 'can',
            default => 'other',
        };
    }

    public static function key(string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim($name)));
    }

    public function run(array $rows): ImportReport
    {
        $report = new ImportReport();
        $list = PriceList::where('is_default', true)->first();
        $opening = [];

        foreach ($rows as $i => $row) {
            $line = (int) ($row['_row'] ?? $i + 2);
            $name = Cell::text($row, 'Name', 150);

            if ($name === null) {
                $report->problem($line, 'No product name.');

                continue;
            }

            try {
                DB::transaction(function () use ($row, $name, $line, $list, &$opening, $report) {
                    $sku = mb_substr(Cell::text($row, 'Product ID', 40) ?? strtoupper(substr(preg_replace('/\W+/', '', $name), 0, 12)), 0, 40);
                    $price = null; // The upload adds products only: prices go on the Price lists page, stock comes in by receipt or count.
                    $existing = Product::where('sku', $sku)->first() ?? Product::whereRaw('LOWER(name) = ?', [self::key($name)])->first();

                    if ($existing) {
                        $report->add('existing');
                        // Fill in a missing price, but never overwrite one someone has set.
                        if ($price && $list && ($base = ProductUnit::where('product_id', $existing->id)->where('is_base', true)->first())) {
                            $made = ProductPrice::firstOrCreate(
                                ['price_list_id' => $list->id, 'product_unit_id' => $base->id],
                                ['store_id' => $this->storeId, 'price' => $price],
                            );

                            if ($made->wasRecentlyCreated) {
                                $report->add('prices_added');
                            }
                        }

                        return;
                    }

                    $packaging = $this->packagingFor($row, $name);
                    // A product is ONE of Regular, Variation or Group. The row's Sold as wins; filled-in Variation or Group
                    // columns say which when it is empty; otherwise the choice on the upload screen.
                    $said = self::soldAsFrom(Cell::text($row, 'Sold as', 60));
                    if ($said !== null && count($said) > 1) {
                        throw new \RuntimeException('Sold as must be one of Regular, Variation or Group, not several.');
                    }
                    $subs = self::subsFrom(Cell::text($row, 'Sub-variations', 300));
                    $kind = $said[0] ?? match (true) {
                        Cell::text($row, 'Group items', 500) !== null => 'group',
                        Cell::text($row, 'Variation type', 120) !== null || $subs !== [] => 'variations',
                        default => $this->soldAs[0] ?? 'single',
                    };
                    $modes = match ($kind) {
                        'variations' => ['single', 'variations'],
                        'group' => ['group'],
                        default => ['single'],
                    };

                    $type = in_array('variations', $modes, true) ? $this->variationTypeFor($row, $subs) : null;
                    $plan = $type || $subs !== [] ? $this->variationPlan($type, $subs) : null;
                    $unitId = $plan['base']['unit_id'] ?? $this->unitFor($row, $packaging);

                    $product = Product::create([
                        'store_id' => $this->storeId, 'sku' => $sku, 'name' => $name, 'packaging' => $packaging->code, 'is_returnable' => (bool) $packaging->is_returnable,
                        'size_label' => preg_match('/(\d+(?:\.\d+)?)\s?(cl|ml|l)\b/i', $name, $m) ? mb_strtolower($m[1].$m[2]) : null,
                        'category_id' => $this->categoryFor($row), 'base_unit_id' => $unitId, 'is_active' => true,
                        'sells_single' => in_array('single', $modes, true) && ! ($plan['singles'] ?? false), 'sells_variations' => in_array('variations', $modes, true), 'sells_group' => in_array('group', $modes, true),
                        'variation_type_id' => $type?->id,
                    ]);

                    $unit = ProductUnit::create(['store_id' => $this->storeId, 'product_id' => $product->id, 'unit_id' => $unitId, 'factor' => 1, 'quantity' => $plan['base']['quantity'] ?? null, 'is_base' => true, 'is_active' => true]);
                    foreach ($plan['others'] ?? [] as $o) {
                        ProductUnit::create(['store_id' => $this->storeId, 'product_id' => $product->id, 'unit_id' => $o['unit_id'], 'factor' => $o['factor'], 'quantity' => $o['quantity'], 'is_base' => false, 'is_active' => true]);
                    }

                    if (in_array('group', $modes, true)) {
                        $items = $this->groupItems(Cell::text($row, 'Group items', 500), $product);
                        if ($items === []) {
                            throw new \RuntimeException('it is sold as a Group but Group items is empty (e.g. COKE50 x 4; FANTA50 x 4).');
                        }
                        $groupUnit = UnitNames::find($this->storeId, Cell::text($row, 'Group name', 50) ?? 'Group');
                        if (ProductUnit::where('product_id', $product->id)->where('unit_id', $groupUnit)->exists()) {
                            throw new \RuntimeException('its Group name is the same as one of its variations. Give the group another name.');
                        }
                        ProductUnit::create(['store_id' => $this->storeId, 'product_id' => $product->id, 'unit_id' => $groupUnit, 'factor' => 1, 'is_base' => false, 'is_group' => true, 'is_active' => true]);
                        DB::table('product_bundle_items')->insert($items);
                        $report->add('groups');
                    }
                    if ($plan && $plan['others']) {
                        $report->add('with_variations');
                    }
                    $report->add('created');

                    if ($price && $list) {
                        ProductPrice::create(['store_id' => $this->storeId, 'price_list_id' => $list->id, 'product_unit_id' => $unit->id, 'price' => $price]);
                    }

                    $qty = (int) round(Cell::number($row, 'Stock Qty') ?? 0);

                    if ($this->warehouse && $qty > 0) {
                        $cost = Cell::number($row, 'Cost');
                        $opening[] = ['product_id' => $product->id, 'quantity' => $qty, 'unit_cost' => $cost && $cost > 0 ? $cost : ($price ?: 0), 'guessed' => ! ($cost && $cost > 0)];
                    }
                });
            } catch (\Throwable $e) {
                // A type or packaging made for this row was rolled back with it: forget them.
                $this->typeCache = [];
                $this->packagingCache = [];
                $report->problem($line, "{$name}: ".$e->getMessage());
            }
        }

        if ($opening) {
            $this->openingStock($opening, $report);
        }

        return $report;
    }

    private function openingStock(array $opening, ImportReport $report): void
    {
        DB::transaction(function () use ($opening, $report) {
            $adjustment = StockAdjustment::create([
                'store_id' => $this->storeId, 'branch_id' => $this->warehouse->branch_id, 'warehouse_id' => $this->warehouse->id,
                'number' => app(DocumentNumber::class)->next($this->storeId, 'ADJ'), 'kind' => 'adjustment', 'reason' => 'opening_balance',
                'status' => 'pending', 'note' => 'Opening stock imported from a product file. Check the counts, then approve.', 'created_by' => $this->actor->id,
            ]);

            foreach ($opening as $o) {
                $adjustment->lines()->create([
                    'store_id' => $this->storeId, 'product_id' => $o['product_id'], 'status' => StockStatus::SALEABLE,
                    'quantity' => $o['quantity'], 'unit_cost' => $o['unit_cost'],
                ]);
            }

            $report->add('opening_lines', count($opening));
            $report->add('cost_guessed', count(array_filter($opening, fn ($o) => $o['guessed'])));
            $report->note("Opening stock waits for approval as {$adjustment->number}.");
        });
    }
}
