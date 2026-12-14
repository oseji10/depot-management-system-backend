<?php

namespace App\Modules\FieldSales\Services;

use App\Models\User;
use App\Modules\Organization\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything in the database that points at a van salesman (their login) or their van, found from the foreign keys
 * themselves, so no table is missed. Each finding is one of:
 *  - history:   real records (sales, trips, stock loads, expenses, payments…). The salesman cannot be deleted, only archived.
 *  - leftover:  rows left behind when test records were removed straight from the database (a stock movement whose
 *               sale, trip or transfer no longer exists), and bookkeeping rows with nothing in them (an empty stock line,
 *               a reorder level, a phone sync problem). Safe to clear when the salesman is deleted.
 * Links that are emptied or removed with the salesman by the database itself (routes, phone registrations…) are not listed.
 */
class RepRecords
{
    /** What a table holds, in words, for messages ("2 sales, 1 trip"). */
    private const LABELS = [
        'sales' => ['sale', 'sales'], 'trips' => ['trip', 'trips'], 'trip_loads' => ['stock load', 'stock loads'],
        'expenses' => ['expense', 'expenses'], 'sale_payments' => ['payment received', 'payments received'],
        'sale_returns' => ['return', 'returns'], 'stock_movements' => ['stock movement on the van', 'stock movements on the van'],
        'stock_transfers' => ['stock transfer', 'stock transfers'], 'stock_adjustments' => ['stock adjustment', 'stock adjustments'],
        'stock_counts' => ['stock count', 'stock counts'], 'journal_entries' => ['journal entry', 'journal entries'],
        'fuel_vouchers' => ['fuel voucher', 'fuel vouchers'], 'imprests' => ['imprest', 'imprests'],
        'sync_issues' => ['phone sync problem', 'phone sync problems'], 'stock_balances' => ['empty stock line', 'empty stock lines'],
        'stock_batches' => ['empty batch', 'empty batches'], 'reorder_levels' => ['reorder level', 'reorder levels'],
        'staff_charges' => ['staff charge', 'staff charges'], 'goods_receipts' => ['goods receipt', 'goods receipts'],
    ];

    /** @var array<string, list<array{table:string, column:string, on_delete:string}>>|null */
    private ?array $refs = null;

    /** @var array<string, list<array{table:string, column:string}>>|null */
    private ?array $children = null;

    /**
     * @return Collection<int, array{table:string, column:string, of:string, kind:string, count:int, label:string, ids:list<int>}>
     */
    public function scan(User $user, ?Warehouse $van): Collection
    {
        $found = collect();
        foreach (['users' => $user->id, 'warehouses' => $van?->id] as $parent => $id) {
            if ($id === null) {
                continue;
            }
            foreach ($this->references()[$parent] ?? [] as $ref) {
                if (in_array($ref['on_delete'], ['cascade', 'set null'], true)) {
                    continue; // the database looks after these itself
                }
                foreach ($this->split($ref['table'], $ref['column'], (int) $id) as $kind => $ids) {
                    if ($ids !== []) {
                        $found->push(['table' => $ref['table'], 'column' => $ref['column'], 'of' => $parent === 'users' ? 'login' : 'van',
                            'kind' => $kind, 'count' => count($ids), 'label' => $this->label($ref['table'], count($ids)), 'ids' => $ids]);
                    }
                }
            }
        }

        return $found->values();
    }

    /** Real records only, in words: "3 sales, 1 trip". Empty when there are none. */
    public function historyText(Collection $scan): string
    {
        return $scan->where('kind', 'history')->groupBy('table')
            ->map(fn ($rows, $table) => $this->label($table, count(array_unique(array_merge(...$rows->pluck('ids')->all())))))
            ->implode(', ');
    }

    /** Removes the leftovers found by scan() (with anything hanging off them, children first). */
    public function clearLeftovers(Collection $scan): int
    {
        $removed = 0;
        foreach ($scan->where('kind', 'leftover') as $row) {
            $removed += $this->deleteRows($row['table'], array_values(array_unique($row['ids'])));
        }

        return $removed;
    }

    /** Deletes a van salesman with no history: leftovers first, then their links, van and login. */
    public function deleteRep(User $user, Warehouse $van, Collection $scan): void
    {
        DB::transaction(function () use ($user, $van, $scan) {
            $this->clearLeftovers($scan);
            \App\Modules\Sales\Models\PosTerminal::where('assigned_user_id', $user->id)->update(['assigned_user_id' => null, 'keep_with_rep' => false]);
            RepRoutes::assign($user->id, []);
            \App\Modules\Hr\Models\Employee::withoutGlobalScopes()->where('user_id', $user->id)->update(['user_id' => null]);
            $user->tokens()->delete();
            $user->syncRoles([]);
            $van->forceDelete();
            $user->delete();
        });
    }

    /** Latest rows of one finding, for showing with their dates: id, number or reference, and when. */
    public function rows(array $finding, int $limit = 20): Collection
    {
        $table = $finding['table'];
        if (! Schema::hasColumn($table, 'id')) {
            return collect();
        }
        $cols = ['id'];
        foreach (['number', 'reference', 'movement_type', 'kind', 'status', 'quantity'] as $c) {
            if (Schema::hasColumn($table, $c)) {
                $cols[] = $c;
            }
        }
        $at = collect(['occurred_at', 'sold_at', 'created_at'])->first(fn ($c) => Schema::hasColumn($table, $c));
        if ($at) {
            $cols[] = $at;
        }

        return DB::table($table)->whereIn('id', array_slice(array_values(array_unique($finding['ids'])), -2000))
            ->orderByDesc($at ?? 'id')->limit($limit)->get($cols)
            ->map(fn ($r) => ['id' => $r->id, 'what' => collect((array) $r)->except(['id', $at])->filter(fn ($v) => $v !== null && $v !== '')->implode(' · '), 'at' => $at ? $r->{$at} : null]);
    }

    /** Ids of the rows of $table that point at $id through $column, split into history and leftovers. */
    private function split(string $table, string $column, int $id): array
    {
        $q = fn () => DB::table($table)->where($column, $id);

        return match ($table) {
            // A stock line, batch or reorder level with nothing in it is bookkeeping; one holding stock is not (delete refuses it anyway).
            'stock_balances', 'stock_batches' => [
                'leftover' => $q()->where('quantity', 0)->pluck('id')->all(),
                'history' => $q()->where('quantity', '<>', 0)->pluck('id')->all(),
            ],
            'reorder_levels', 'sync_issues' => ['leftover' => $q()->pluck('id')->all()],
            'stock_movements' => $this->movements($q()),
            default => ['history' => Schema::hasColumn($table, 'id') ? $q()->pluck('id')->all() : array_fill(0, $q()->count(), 0)],
        };
    }

    /** A movement whose document (sale, trip, transfer…) is gone was left behind by deleted test data. */
    private function movements($query): array
    {
        $out = ['leftover' => [], 'history' => []];
        foreach ($query->get(['id', 'source_type', 'source_id']) as $m) {
            $gone = false;
            if ($m->source_type && $m->source_id && class_exists($m->source_type)) {
                $model = new $m->source_type;
                $gone = ! DB::table($model->getTable())->where($model->getKeyName(), $m->source_id)->exists();
            }
            $out[$gone ? 'leftover' : 'history'][] = (int) $m->id;
        }

        return $out;
    }

    private function deleteRows(string $table, array $ids): int
    {
        if ($ids === [] || ! Schema::hasColumn($table, 'id')) {
            return 0;
        }
        foreach ($this->children()[$table] ?? [] as $child) {
            $childIds = DB::table($child['table'])->whereIn($child['column'], $ids)->pluck(Schema::hasColumn($child['table'], 'id') ? 'id' : $child['column'])->all();
            if (Schema::hasColumn($child['table'], 'id')) {
                $this->deleteRows($child['table'], $childIds);
            } else {
                DB::table($child['table'])->whereIn($child['column'], $ids)->delete();
            }
        }

        $n = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $n += DB::table($table)->whereIn('id', $chunk)->delete();
        }

        return $n;
    }

    private function label(string $table, int $n): string
    {
        [$one, $many] = self::LABELS[$table] ?? [str_replace('_', ' ', \Illuminate\Support\Str::singular($table)), str_replace('_', ' ', $table)];

        return $n.' '.($n === 1 ? $one : $many);
    }

    /** Tables pointing at users and warehouses, with what the database does on delete. */
    private function references(): array
    {
        if ($this->refs === null) {
            $this->map();
        }

        return $this->refs;
    }

    private function children(): array
    {
        if ($this->children === null) {
            $this->map();
        }

        return $this->children;
    }

    private function map(): void
    {
        $this->refs = [];
        $this->children = [];
        foreach (collect(Schema::getTables())->pluck('name') as $table) {
            foreach (Schema::getForeignKeys($table) as $fk) {
                if (count($fk['columns']) !== 1 || ($fk['foreign_columns'] ?? ['id']) !== ['id']) {
                    continue;
                }
                $onDelete = strtolower((string) ($fk['on_delete'] ?? ''));
                $this->refs[$fk['foreign_table']][] = ['table' => $table, 'column' => $fk['columns'][0], 'on_delete' => $onDelete];
                if (! in_array($onDelete, ['cascade', 'set null'], true)) {
                    $this->children[$fk['foreign_table']][] = ['table' => $table, 'column' => $fk['columns'][0]];
                }
            }
        }
    }
}
