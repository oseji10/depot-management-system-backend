<?php

namespace App\Modules\Fleet\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\Fleet\Models\Imprest;
use App\Modules\Fleet\Models\ImprestReturn;
use App\Modules\Fleet\Services\ImprestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ImprestController extends Controller
{
    public function __construct(private ImprestService $service)
    {
    }

    /**
     * The imprest page: every driver who has been given running money, and where each one stands.
     *
     * One row per trip rather than per advance, because that is how a depot thinks about it — "what has Musa got?",
     * not "what was the third advance on Tuesday". The advances themselves are on the row for anyone who needs them.
     *
     * `status` is holding (money still with the driver), settled (nothing left on an open trip), closed (the trip is
     * finished) or over (he spent more than he was given, so the depot owes him).
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['holding', 'settled', 'closed', 'over', 'all'])],
            'driver_id' => ['nullable', 'integer'],
            'trip_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);

        $advances = Imprest::query()->with(['driver:id,name', 'issuer:id,name', 'trip:id,number,status,opened_at,closed_at'])
            ->where('status', 'issued')
            ->when($data['trip_id'] ?? null, fn ($q, $v) => $q->where('trip_id', $v))
            ->when($data['driver_id'] ?? null, fn ($q, $v) => $q->where('driver_id', $v))
            ->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($data['to'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->orderByDesc('id')->get();

        $returns = ImprestReturn::query()->with('receiver:id,name')
            ->whereIn('trip_id', $advances->pluck('trip_id')->unique())->orderByDesc('id')->get()->groupBy('trip_id');

        $rows = $advances->groupBy('trip_id')->map(function ($group) use ($returns) {
            $first = $group->first();
            $trip = $first->trip;
            $s = $this->service->summary($trip);
            $open = $trip && $trip->status === 'open';

            return [
                'trip_id' => $first->trip_id,
                'trip' => $trip?->number,
                'trip_status' => $trip?->status,
                'opened_at' => $trip?->opened_at,
                'closed_at' => $trip?->closed_at,
                'driver_id' => $first->driver_id,
                'driver' => $first->driver?->name,
                'issued' => $s['issued'],
                'spent' => $s['spent'],
                'returned' => $s['returned'],
                'balance' => $s['balance'],
                // Only an open trip can have money taken back; a closed one was settled at check-in.
                'can_collect' => $open && $s['balance'] > 0,
                'status' => ! $open ? 'closed' : ($s['balance'] > 0 ? 'holding' : ($s['balance'] < 0 ? 'over' : 'settled')),
                'advances' => $group->map(fn (Imprest $i) => [
                    'id' => $i->id, 'number' => $i->number, 'amount' => $i->amount, 'method' => $i->method,
                    'note' => $i->note, 'issued_by' => $i->issuer?->name, 'issued_at' => $i->created_at,
                ])->values(),
                'hand_backs' => ($returns[$first->trip_id] ?? collect())->map(fn (ImprestReturn $r) => [
                    'id' => $r->id, 'number' => $r->number, 'amount' => $r->amount, 'method' => $r->method,
                    'note' => $r->note, 'received_by' => $r->receiver?->name, 'received_at' => $r->created_at,
                ])->values(),
            ];
        })->values();

        if (($term = trim((string) ($data['q'] ?? ''))) !== '') {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower((string) $r['driver']), mb_strtolower($term))
                || str_contains(mb_strtolower((string) $r['trip']), mb_strtolower($term)))->values();
        }

        $status = $data['status'] ?? 'all';

        if ($status !== 'all') {
            $rows = $rows->filter(fn ($r) => $r['status'] === $status)->values();
        }

        return response()->json([
            'data' => $rows->sortByDesc(fn ($r) => [$r['can_collect'] ? 1 : 0, $r['trip_id']])->values(),
            'totals' => [
                'issued' => (int) $rows->sum('issued'),
                'spent' => (int) $rows->sum('spent'),
                'returned' => (int) $rows->sum('returned'),
                'out' => (int) $rows->sum(fn ($r) => $r['can_collect'] ? $r['balance'] : 0),
                'owed_to_drivers' => (int) $rows->sum(fn ($r) => max(0, -$r['balance'])),
                'drivers' => $rows->pluck('driver_id')->unique()->count(),
            ],
        ]);
    }

    /** Take running money back off a driver mid-trip. */
    public function collect(Request $request, int $tripId): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'method' => ['required', Rule::in(['cash', 'bank'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $return = $this->service->collect(Trip::findOrFail($tripId), $data['amount'], $data['method'], $data['note'] ?? null, $request->user());

        return response()->json($return->load(['driver:id,name', 'trip:id,number']), 201);
    }

    /**
     * Who is holding imprest right now, and who gave it to them.
     *
     * This is the breakdown behind the "imprest out with drivers" figure on the reports page, so it counts the same
     * way: open trips only, and what is left of each driver's float after their posted spending.
     */
    public function out(): JsonResponse
    {
        $rows = Imprest::where('status', 'issued')
            ->with(['driver:id,name', 'issuer:id,name', 'trip:id,number,status,opened_at'])
            ->get()
            ->filter(fn (Imprest $i) => $i->trip && $i->trip->status === 'open')
            ->groupBy('trip_id')
            ->map(function ($group) {
                $first = $group->first();
                $s = $this->service->summary($first->trip);

                return [
                    'trip_id' => $first->trip->id,
                    'trip' => $first->trip->number,
                    'opened_at' => $first->trip->opened_at,
                    'driver' => $first->driver?->name,
                    // One trip can be topped up more than once, each by whoever was on the desk at the time.
                    'issued_by' => $group->map(fn (Imprest $i) => $i->issuer?->name)->filter()->unique()->values(),
                    'advances' => $group->count(),
                    'last_issued_at' => $group->max('created_at'),
                    'issued' => $s['issued'],
                    'spent' => $s['spent'],
                    'balance' => $s['balance'],
                ];
            })
            ->values()
            ->sortByDesc('balance')
            ->values();

        return response()->json(['data' => $rows, 'total' => (int) $rows->sum(fn ($r) => max(0, (int) $r['balance']))]);
    }

    /**
     * Open trips that have imprest on them, with what is left to spend.
     *
     * This is what the office picks from when entering what a driver spent: the driver's name, the trip, and how
     * much of their float is still unspent.
     */
    public function open(): JsonResponse
    {
        $rows = Imprest::where('status', 'issued')->with(['trip:id,number,status', 'driver:id,name'])->get()
            ->filter(fn (Imprest $i) => $i->trip && $i->trip->status === 'open')
            ->groupBy('trip_id');

        return response()->json(['data' => $rows->map(function ($group) {
            $first = $group->first();
            $s = $this->service->summary($first->trip);

            return ['id' => $first->trip->id, 'number' => $first->trip->number, 'driver' => $first->driver?->name,
                'issued' => $s['issued'], 'spent' => $s['spent'], 'balance' => $s['balance']];
        })->values()->sortByDesc('id')->values()]);
    }

    public function issue(Request $request, int $tripId): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'method' => ['required', Rule::in(['cash', 'bank'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $imprest = $this->service->issue(Trip::findOrFail($tripId), $data['amount'], $data['method'], $data['note'] ?? null, $request->user());

        return response()->json($imprest->load(['driver:id,name', 'trip:id,number']), 201);
    }

    public function void(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return response()->json($this->service->void($id, $data['reason'], $request->user()));
    }
}
