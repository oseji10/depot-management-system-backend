<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clears the stock and purchase history of products that were only ever used before going live (test loads, opening
 * stock that was later cleared), so they can be deleted. Shows what it would remove first; nothing changes without --force.
 *
 *   php artisan products:clear-history 5452987 5166803           # by SKU (or id): shows what would be removed
 *   php artisan products:clear-history 5452987 5166803 --force   # removes it
 *   php artisan products:clear-history 5452987 --force --delete  # removes it and deletes the product
 *
 * It refuses products that were sold, returned, quoted, put in a rebate or charged to staff: removing those would change
 * money already on record. Journal entries already posted are left alone.
 */
class ClearProductHistory extends Command
{
    protected $signature = 'products:clear-history {product* : SKU or id of each product} {--store= : Business id, when a SKU is used by more than one business} {--force : Actually remove the history} {--delete : Also delete the product afterwards}';

    protected $description = 'Clear the pre-launch stock and purchase history of products so they can be deleted';

    /** Records that carry money: never removed by this command. */
    private const MONEY = ['sale_lines', 'sale_return_lines', 'proforma_lines', 'rebate_calculation_lines', 'rebate_calculation_sources', 'staff_charges', 'payslip_lines'];

    /** The product's own catalogue rows: deleted with the product itself (by the app, or --delete), not here. */
    private const CATALOGUE = ['products', 'product_units', 'product_prices', 'product_bundle_items', 'variation_type_items'];

    /** @var array<string, list<array{table: string, column: string}>> table => rows in other tables that point at it by id */
    private array $children = [];

    public function handle(): int
    {
        $this->mapForeignKeys();
        $ok = true;

        foreach ($this->argument('product') as $ref) {
            $products = DB::table('products')->where(fn ($q) => $q->where('sku', $ref)->orWhere('id', ctype_digit((string) $ref) && strlen((string) $ref) < 7 ? (int) $ref : 0))
                ->when($this->option('store'), fn ($q, $s) => $q->where('store_id', $s))->get(['id', 'store_id', 'name', 'sku']);

            if ($products->isEmpty()) {
                $this->error("No product with SKU or id {$ref}.");
                $ok = false;

                continue;
            }
            if ($products->count() > 1) {
                $this->error("SKU {$ref} is used by ".$products->count().' products (businesses '.$products->pluck('store_id')->implode(', ').'). Add --store=<business id>.');
                $ok = false;

                continue;
            }

            $ok = $this->clear($products->first()) && $ok;
        }

        if (! $this->option('force')) {
            $this->newLine();
            $this->comment('Nothing was changed. Run again with --force to remove what is listed above.');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function clear(object $product): bool
    {
        $this->newLine();
        $this->info("{$product->name} (SKU {$product->sku}, id {$product->id}, business {$product->store_id})");

        // Every table with rows for this product, and the rows below them (e.g. the batch links of each stock movement).
        $plan = [];
        $blocked = [];
        foreach ($this->productTables() as $table) {
            $ids = DB::table($table)->where('product_id', $product->id);
            $count = (clone $ids)->count();
            if ($count === 0) {
                continue;
            }
            if (in_array($table, self::MONEY, true)) {
                $blocked[$table] = $count;

                continue;
            }
            $plan[$table] = $count;
        }

        $onHand = Schema::hasTable('stock_balances') ? (int) DB::table('stock_balances')->where('product_id', $product->id)->sum('quantity') : 0;

        if ($blocked) {
            $this->error('  Not cleared: it has money on record.');
            foreach ($blocked as $table => $n) {
                $this->line("    {$table}: {$n}".$this->documents($table, $product->id));
            }
            $this->line('  Void those sales (or delete the quotes) first, or untick "Product is active" in the app to stop selling it.');

            return false;
        }

        if ($plan === []) {
            $this->line('  No history: it can be deleted in the app as it is.');

            return $this->maybeDelete($product);
        }

        foreach ($plan as $table => $n) {
            $this->line("  {$table}: {$n} ".($n === 1 ? 'row' : 'rows'));
        }
        if ($onHand !== 0) {
            $this->warn("  It still shows {$onHand} in stock (in its smallest unit); that goes too.");
        }

        if (! $this->option('force')) {
            return true;
        }

        try {
            DB::transaction(function () use ($plan, $product) {
                foreach (array_keys($plan) as $table) {
                    $this->deleteWhere($table, 'product_id', [$product->id]);
                }
            });
        } catch (\Throwable $e) {
            $this->error('  Could not clear it: '.$e->getMessage());

            return false;
        }

        $this->info('  History cleared.');

        return $this->maybeDelete($product);
    }

    /** Deletes rows, after the rows in other tables that point at them (never money rows: those stop it). */
    private function deleteWhere(string $table, string $column, array $values): void
    {
        if ($values === []) {
            return;
        }
        if (in_array($table, self::MONEY, true) && DB::table($table)->whereIn($column, $values)->exists()) {
            throw new \RuntimeException("{$table} has money on record linked to this product's history.");
        }

        if (isset($this->children[$table]) && Schema::hasColumn($table, 'id')) {
            $ids = DB::table($table)->whereIn($column, $values)->pluck('id')->all();
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($this->children[$table] as $child) {
                    if ($child['table'] !== $table && ! in_array($child['table'], self::CATALOGUE, true)) {
                        $this->deleteWhere($child['table'], $child['column'], $chunk);
                    }
                }
            }
        }

        foreach (array_chunk($values, 500) as $chunk) {
            DB::table($table)->whereIn($column, $chunk)->delete();
        }
    }

    private function maybeDelete(object $product): bool
    {
        if (! $this->option('delete') || ! $this->option('force')) {
            return true;
        }

        try {
            DB::transaction(function () use ($product) {
                $units = DB::table('product_units')->where('product_id', $product->id)->pluck('id');
                if (Schema::hasTable('product_prices') && Schema::hasColumn('product_prices', 'product_unit_id')) {
                    DB::table('product_prices')->whereIn('product_unit_id', $units)->delete();
                }
                if (Schema::hasTable('product_bundle_items')) {
                    abort_if(DB::table('product_bundle_items')->where('product_id', $product->id)->exists(), 422, 'It is inside a bundle. Take it out of the bundle first.');
                    DB::table('product_bundle_items')->where('bundle_id', $product->id)->delete();
                }
                DB::table('product_units')->where('product_id', $product->id)->delete();
                DB::table('products')->where('id', $product->id)->delete();
            });
        } catch (\Throwable $e) {
            $this->error('  Not deleted: '.$e->getMessage());

            return false;
        }

        $this->info('  Product deleted.');

        return true;
    }

    /** @return list<string> tables with a product_id column, other than the product's own catalogue rows */
    private function productTables(): array
    {
        return collect(Schema::getTables())->pluck('name')
            ->reject(fn ($t) => in_array($t, self::CATALOGUE, true) || str_starts_with($t, 'sqlite_'))
            ->filter(fn ($t) => Schema::hasColumn($t, 'product_id'))
            // Children first, so a table is cleared before the rows it points at.
            ->sortBy(fn ($t) => in_array($t, ['stock_movements', 'stock_balances', 'stock_batches'], true) ? 1 : 0)
            ->values()->all();
    }

    private function mapForeignKeys(): void
    {
        foreach (collect(Schema::getTables())->pluck('name') as $table) {
            if (str_starts_with($table, 'sqlite_')) {
                continue;
            }
            foreach (Schema::getForeignKeys($table) as $fk) {
                if (count($fk['columns']) === 1 && ($fk['foreign_columns'] ?? ['id']) === ['id']) {
                    $this->children[$fk['foreign_table']][] = ['table' => $table, 'column' => $fk['columns'][0]];
                }
            }
        }
    }

    /** The sale or quote numbers behind blocked rows, so they can be found in the app. */
    private function documents(string $table, int $productId): string
    {
        $parent = ['sale_lines' => ['sales', 'sale_id'], 'sale_return_lines' => ['sale_returns', 'sale_return_id'], 'proforma_lines' => ['proformas', 'proforma_id']][$table] ?? null;
        if (! $parent || ! Schema::hasColumn($parent[0], 'number')) {
            return '';
        }
        $numbers = DB::table($table)->join($parent[0], "{$parent[0]}.id", '=', "{$table}.{$parent[1]}")->where("{$table}.product_id", $productId)
            ->distinct()->limit(10)->pluck("{$parent[0]}.number")->all();

        return $numbers ? ' ('.implode(', ', $numbers).')' : '';
    }
}
