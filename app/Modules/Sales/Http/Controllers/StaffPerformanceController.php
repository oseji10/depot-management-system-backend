<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Reports\StaffPerformance;
use App\Support\Tenancy\AccessScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Staff sales performance: van salesmen, cashiers, or both, over any period, with the period before for comparison. */
class StaffPerformanceController extends Controller
{
    public function __construct(private AccessScope $access, private StaffPerformance $performance)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'where' => ['nullable', 'in:all,van,depot'],
            'role_id' => ['nullable', 'integer'],
        ]);

        $tz = DB::table('stores')->where('id', $storeId)->value('timezone') ?: 'Africa/Lagos';
        $today = CarbonImmutable::now($tz)->startOfDay();
        $start = isset($data['from']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay() : $today->startOfMonth();
        $end = isset($data['to']) ? CarbonImmutable::createFromFormat('Y-m-d', $data['to'], $tz)->startOfDay() : $today;
        $days = (int) $start->diffInDays($end) + 1;
        abort_if($days > 400, 422, 'Pick a period of about a year or less.');

        $filters = [
            'where' => ($data['where'] ?? 'all') === 'all' ? null : $data['where'],
            'role_id' => $data['role_id'] ?? null,
            'branch_id' => $this->access->branchId(),
        ];
        $db = config('app.timezone', 'UTC');
        $range = fn (CarbonImmutable $a, CarbonImmutable $b) => [$a->setTimezone($db)->toDateTimeString(), $b->addDay()->setTimezone($db)->toDateTimeString()];

        [$from, $to] = $range($start, $end);
        $now = $this->performance->build($storeId, $from, $to, $filters);
        // The same number of days just before, to show who is up or down.
        [$pFrom, $pTo] = $range($start->subDays($days), $start->subDay());
        $before = $this->performance->build($storeId, $pFrom, $pTo, $filters, false);
        $prev = collect($before['staff'])->keyBy('id');

        $now['staff'] = array_map(fn ($s) => $s + ['previous' => $prev->has($s['id']) ? $prev[$s['id']]['sales'] : 0], $now['staff']);

        return response()->json([
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'days' => $days,
            'previous' => ['from' => $start->subDays($days)->toDateString(), 'to' => $start->subDay()->toDateString(), 'sales' => $before['totals']['sales'], 'orders' => $before['totals']['orders']],
            'totals' => $now['totals'],
            'staff' => $now['staff'],
            'roles' => DB::table('roles')->where('store_id', $storeId)->orderBy('name')->get(['id', 'name']),
        ]);
    }
}
