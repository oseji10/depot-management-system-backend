<?php

namespace App\Modules\Fleet\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\FieldSales\Models\Trip;
use App\Modules\Fleet\Models\Imprest;
use App\Modules\Fleet\Services\ImprestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ImprestController extends Controller
{
    public function __construct(private ImprestService $service)
    {
    }

    /** Every imprest handed out, newest first, with where each trip stands. */
    public function index(Request $request): JsonResponse
    {
        $rows = Imprest::query()->with(['driver:id,name', 'issuer:id,name', 'trip:id,number,status'])
            ->when($request->query('trip_id'), fn ($q, $v) => $q->where('trip_id', $v))
            ->when($request->query('driver_id'), fn ($q, $v) => $q->where('driver_id', $v))
            ->orderByDesc('id')->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json($rows);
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
