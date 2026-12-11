<?php

namespace App\Modules\Sales\Reports;

use App\Modules\Catalogue\Models\Product;
use App\Support\Qty;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How each member of staff sold over a period: van salesmen, cashiers, or both. Used by the staff performance page
 * and by the daily sales report. Money is in kobo; quantities are written the way products are sold, never in pieces.
 */
class StaffPerformance
{
    /**
     * @param  string  $from  start of the period in the database's time zone (inclusive)
     * @param  string  $to  end of the period in the database's time zone (exclusive)
     * @param  array{where?: ?string, role_id?: ?int, branch_id?: ?int}  $filters  where: "van" (sold from a van), "depot" (at the depot or shop), or null for both
     * @return array{totals: array<string, int>, staff: list<array<string, mixed>>}
     */
    public function build(int $storeId, string $from, string $to, array $filters = [], bool $products = true): array
    {
        $rows = $this->sales($storeId, $from, $to, $filters)->join('users as u', 'u.id', '=', 'sales.created_by')
            ->selectRaw("u.id, u.name, COUNT(*) AS orders, SUM(sales.total) AS sales,
                SUM(CAST(sales.total AS SIGNED) - CAST(sales.cogs_total AS SIGNED)) AS profit,
                SUM(sales.amount_paid) AS collected, SUM(sales.balance_due) AS credit, SUM(sales.discount_total) AS discounts,
                SUM(CASE WHEN w.type = 'van' THEN sales.total ELSE 0 END) AS van_sales,
                COUNT(DISTINCT sales.customer_id) AS customers, COUNT(DISTINCT DATE(sales.sold_at)) AS days, MAX(sales.sold_at) AS last_sale_at")
            ->groupBy('u.id', 'u.name')->orderByDesc('sales')->get();

        $total = (int) $rows->sum('sales');
        $roles = $this->roles($storeId, $rows->pluck('id')->all());
        $sold = $products ? $this->products($storeId, $from, $to, $filters) : [];

        $staff = $rows->map(function ($r) use ($total, $roles, $sold) {
            $sales = (int) $r->sales;
            $profit = (int) $r->profit;

            return [
                'id' => (int) $r->id,
                'name' => $r->name,
                'roles' => $roles[(int) $r->id] ?? [],
                'orders' => (int) $r->orders,
                'sales' => $sales,
                'share' => $total > 0 ? round($sales / $total * 100, 1) : 0.0,
                'average' => (int) round($sales / max(1, (int) $r->orders)),
                'profit' => $profit,
                'margin' => $sales > 0 ? round($profit / $sales * 100, 1) : null,
                'collected' => (int) $r->collected,
                'credit' => (int) $r->credit,
                'discounts' => (int) $r->discounts,
                'customers' => (int) $r->customers,
                'days' => (int) $r->days,
                'per_day' => (int) round($sales / max(1, (int) $r->days)),
                'van_share' => $sales > 0 ? round((int) $r->van_sales / $sales * 100) : 0,
                'last_sale_at' => $r->last_sale_at,
                'products' => $sold[(int) $r->id] ?? [],
            ];
        })->values()->all();

        return [
            'totals' => [
                'sales' => $total,
                'orders' => (int) $rows->sum('orders'),
                'profit' => (int) $rows->sum('profit'),
                'collected' => (int) $rows->sum('collected'),
                'credit' => (int) $rows->sum('credit'),
                'staff' => $rows->count(),
            ],
            'staff' => $staff,
        ];
    }

    /** Completed sales in the period, with the warehouse they were sold from joined as w. */
    public function sales(int $storeId, string $from, string $to, array $filters = []): Builder
    {
        $where = $filters['where'] ?? null;
        $roleId = $filters['role_id'] ?? null;

        return DB::table('sales')->join('warehouses as w', 'w.id', '=', 'sales.warehouse_id')
            ->where('sales.store_id', $storeId)->where('sales.status', 'completed')
            ->where('sales.sold_at', '>=', $from)->where('sales.sold_at', '<', $to)
            ->when(Schema::hasColumn('sales', 'deleted_at'), fn ($q) => $q->whereNull('sales.deleted_at'))
            ->when($where === 'van', fn ($q) => $q->where('w.type', 'van'))
            ->when($where === 'depot', fn ($q) => $q->where('w.type', '<>', 'van'))
            ->when($filters['branch_id'] ?? null, fn ($q, $b) => $q->where('sales.branch_id', $b))
            ->when($roleId, fn ($q) => $q->whereIn('sales.created_by', DB::table('model_has_roles')->where('role_id', $roleId)
                ->where('model_type', 'like', '%User')->select('model_id')));
    }

    /**
     * What each person sold, biggest earner first: [user id => [[name, qty, sales], ...]].
     *
     * @return array<int, list<array{name: string, qty: string, sales: int}>>
     */
    private function products(int $storeId, string $from, string $to, array $filters): array
    {
        $rows = DB::table('sale_lines as l')
            ->joinSub($this->sales($storeId, $from, $to, $filters)->select('sales.id', 'sales.created_by'), 's', 's.id', '=', 'l.sale_id')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->selectRaw('s.created_by AS user_id, p.id, p.name, SUM(l.quantity * l.factor) AS base, SUM(l.line_total) AS sales')
            ->groupBy('s.created_by', 'p.id', 'p.name')->orderByDesc('sales')->get();

        $models = Product::withoutGlobalScopes()->with('units.unit')->whereIn('id', $rows->pluck('id')->unique())->get()->keyBy('id');

        $out = [];
        foreach ($rows as $r) {
            $p = $models->get($r->id);
            $out[(int) $r->user_id][] = [
                'name' => $r->name,
                'qty' => $p ? Qty::text($p, (int) $r->base, true) : number_format((int) $r->base),
                'sales' => (int) $r->sales,
            ];
        }

        return $out;
    }

    /** @return array<int, list<string>> user id => role names in this business */
    private function roles(int $storeId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('r.store_id', $storeId)->whereIn('m.model_id', $userIds)->where('m.model_type', 'like', '%User')
            ->orderBy('r.name')->get(['m.model_id', 'r.name'])
            ->groupBy('model_id')->map(fn ($g) => $g->pluck('name')->unique()->values()->all())->all();
    }
}
