<?php

namespace App\Modules\FieldSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\Organization\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A van salesman's own outings and what each one brought in. Everything is tied to the signed-in user, so there is
 * no rep id to pass and nobody can read another salesman's figures. Amounts are integer kobo.
 */
class MyTripsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(Warehouse::vanOf($user->id) !== null, 403, 'Only van salesmen have trips of their own.');

        // Scopes are dropped so a change of van or branch does not hide older trips; store and rep are set by hand.
        $mine = fn () => Trip::withoutGlobalScopes()->where('store_id', $user->store_id)->where('rep_id', $user->id);

        $page = $mine()->orderByDesc('opened_at')->orderByDesc('id')->paginate(20);
        $ids = collect($page->items())->pluck('id');

        $sales = $this->sales($user->store_id)->whereIn('s.trip_id', $ids)->groupBy('s.trip_id')
            ->selectRaw('s.trip_id, COUNT(*) AS orders, COALESCE(SUM(s.total - COALESCE(s.returned_total,0)),0) AS sold,
                COALESCE(SUM(s.returned_total),0) AS returned, COALESCE(SUM(s.balance_due),0) AS owed')
            ->get()->keyBy('trip_id');

        // Money this salesman took himself. Payments a cashier takes later are not counted as his.
        $money = $this->sales($user->store_id)->join('sale_payments as p', 'p.sale_id', '=', 's.id')
            ->whereIn('s.trip_id', $ids)->whereNull('p.voided_at')->where('p.received_by', $user->id)
            ->groupBy('s.trip_id', 'p.method')
            ->selectRaw('s.trip_id, p.method, SUM(p.amount) AS total')
            ->get()->groupBy('trip_id');

        $data = collect($page->items())->map(function (Trip $t) use ($sales, $money) {
            $row = $sales[$t->id] ?? null;
            $paid = ($money[$t->id] ?? collect())->pluck('total', 'method');

            return [
                'id' => $t->id, 'number' => $t->number, 'status' => $t->status,
                'opened_at' => $t->opened_at, 'closed_at' => $t->closed_at,
                'orders' => (int) ($row->orders ?? 0),
                'sales_total' => (int) ($row->sold ?? 0),
                'returned' => (int) ($row->returned ?? 0),
                'still_owed' => (int) ($row->owed ?? 0),
                'cash' => (int) ($paid['cash'] ?? 0),
                'transfer' => (int) ($paid['transfer'] ?? 0),
                'pos' => (int) ($paid['pos'] ?? 0),
            ];
        })->values();

        $all = $this->sales($user->store_id)->whereIn('s.trip_id', $mine()->select('id'))
            ->selectRaw('COUNT(*) AS orders, COALESCE(SUM(s.total - COALESCE(s.returned_total,0)),0) AS sold,
                COALESCE(SUM(s.balance_due),0) AS owed')
            ->first();

        return response()->json([
            'data' => $data,
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            'summary' => [
                'trips' => $page->total(), 'orders' => (int) $all->orders,
                'sales_total' => (int) $all->sold, 'still_owed' => (int) $all->owed,
            ],
        ]);
    }

    /** Completed sales only: voided ones earned nothing. */
    private function sales(int $storeId)
    {
        return DB::table('sales as s')->where('s.store_id', $storeId)->where('s.status', 'completed');
    }
}