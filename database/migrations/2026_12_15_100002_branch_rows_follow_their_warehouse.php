<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Repairs rows written with the wrong branch:
 *  - stock rows of a warehouse moved to another branch (a van salesman's van): they follow their warehouse, so the
 *    salesman in the new branch sees what is loaded;
 *  - proformas that became sales: they belong to the branch of that sale (before, a proforma took its maker's home
 *    branch, not the branch picked in the switcher).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['stock_balances', 'stock_batches', 'reorder_levels'] as $table) {
            $ids = DB::table("{$table} as t")->join('warehouses as w', 'w.id', '=', 't.warehouse_id')
                ->whereColumn('t.branch_id', '<>', 'w.branch_id')->pluck('t.id');
            foreach ($ids->chunk(500) as $chunk) {
                foreach (DB::table("{$table} as t")->join('warehouses as w', 'w.id', '=', 't.warehouse_id')->whereIn('t.id', $chunk)->get(['t.id', 'w.branch_id']) as $row) {
                    DB::table($table)->where('id', $row->id)->update(['branch_id' => $row->branch_id]);
                }
            }
        }

        foreach (DB::table('proformas as p')->join('sales as s', 's.id', '=', 'p.converted_sale_id')
            ->where(fn ($q) => $q->whereNull('p.branch_id')->orWhereColumn('p.branch_id', '<>', 's.branch_id'))->get(['p.id', 's.branch_id']) as $row) {
            DB::table('proformas')->where('id', $row->id)->update(['branch_id' => $row->branch_id]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the rows now match their warehouse or sale.
    }
};
