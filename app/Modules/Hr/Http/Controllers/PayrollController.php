<?php

namespace App\Modules\Hr\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\Payslip;
use App\Modules\Hr\Models\PayslipLine;
use App\Modules\Hr\Models\PayrollRun;
use App\Modules\Hr\Services\PayrollService;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Head office runs payroll for the whole business or for one branch. Someone whose account is tied to a branch (a branch
 * accountant, say) runs payroll for their own branch(es) only: they see, create and work on those branch runs and nothing else.
 */
class PayrollController extends Controller
{
    public function __construct(private PayrollService $service, private AccessScope $access)
    {
    }

    /**
     * The runs this person may see. Listing never widens the view to the whole business: a branch picked in the
     * switcher narrows this list like every other, and a branch login sees only the branches it belongs to.
     */
    public function index(): JsonResponse
    {
        $user = request()->user();
        $locked = $this->access->isBranchLocked();
        $allowed = $locked ? $this->access->allowedBranches($user) : null;
        $picked = $this->access->branchId();
        $this->access->requireStoreId();

        return response()->json(PayrollRun::query()
            // A run covering the whole business pays this branch's staff too, so a branch login sees it as well as
            // its own. SQL's IN never matches a blank, which is why those runs used to disappear from the list.
            ->when($allowed !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('branch_id', $allowed)->orWhereNull('branch_id')))
            // With one branch picked: its runs, plus any run that covers the whole business.
            ->when($picked, fn ($q) => $q->where(fn ($w) => $w->where('branch_id', $picked)->orWhereNull('branch_id')))
            ->orderByDesc('period')->orderByDesc('id')->paginate(25));
    }

    public function show(int $id): JsonResponse
    {
        $run = $this->run($id);
        $slips = $this->slipsFor($run);

        // On a whole-business run a branch login is shown its own staff, so the totals on screen are theirs too.
        $partial = $slips->count() !== $run->payslips()->count();

        return response()->json([
            ...$run->toArray(),
            'payslips' => $slips,
            'partial' => $partial,
            // Showing a branch its own slips under a whole-business total would have the figures contradict the list,
            // so the totals are re-added from what this viewer can actually see.
            ...($partial ? ['total_gross' => (int) $slips->sum('gross'), 'total_net' => (int) $slips->sum('net'),
                'total_deductions' => (int) $slips->sum(fn ($x) => $x->charges_total + $x->other_deductions)] : []),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        [$storeId, $allowed] = $this->scope();

        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('store_id', $storeId)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $branchId = $data['branch_id'] ?? null;
        if ($allowed !== null) {
            // A branch user always pays a branch: the one chosen, else the branch they are working in now.
            $branchId ??= $this->access->branchId();
            abort_unless($branchId !== null && in_array((int) $branchId, $allowed, true), 403, 'You can only run payroll for your own branch.');
        }

        return response()->json($this->service->create($storeId, $data['period'], $branchId, $data['note'] ?? null, $request->user()), 201);
    }

    public function recalculate(int $id): JsonResponse
    {
        $this->run($id, forWriting: true);

        return response()->json($this->service->recalculate($id));
    }

    public function addLine(Request $request, int $payslipId): JsonResponse
    {
        $this->run((int) Payslip::findOrFail($payslipId)->payroll_run_id, forWriting: true);

        $data = $request->validate([
            'kind' => ['required', Rule::in(['earning', 'deduction'])],
            'label' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1', 'max:100000000000'],
        ]);

        return response()->json($this->service->addLine($payslipId, $data['kind'], $data['label'], $data['amount']), 201);
    }

    public function removeLine(int $lineId): JsonResponse
    {
        $this->run((int) Payslip::findOrFail(PayslipLine::findOrFail($lineId)->payslip_id)->payroll_run_id, forWriting: true);
        $this->service->removeLine($lineId);

        return response()->json(null, 204);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->run($id, forWriting: true);

        return response()->json($this->service->approve($id, $request->user()));
    }

    public function pay(Request $request, int $id): JsonResponse
    {
        $this->run($id, forWriting: true);
        $data = $request->validate(['method' => ['required', Rule::in(['cash', 'bank'])]]);

        return response()->json($this->service->pay($id, $data['method'], $request->user()));
    }

    public function void(Request $request, int $id): JsonResponse
    {
        $this->run($id, forWriting: true);
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return response()->json($this->service->void($id, $data['reason'], $request->user()));
    }

    /**
     * [store id, branch ids this person may run payroll for — or null for head office, who may do any branch or the whole business].
     *
     * @return array{0: int, 1: list<int>|null}
     */
    private function scope(): array
    {
        $user = request()->user();
        $locked = $this->access->isBranchLocked();
        if (! $locked) {
            $this->access->widenToWholeBusiness();
        }

        return [$this->access->requireStoreId(), $locked ? $this->access->allowedBranches($user) : null];
    }

    /** The payroll run, if this person may work on it (a branch user only gets runs for their own branch). */
    /**
     * The run, if this person may open it. A run belonging to another branch stays shut; one covering the whole
     * business opens for everybody, because it pays their staff too. What they then see inside it is narrowed by
     * {@see self::slipsFor()}.
     */
    private function run(int $id, bool $forWriting = false): PayrollRun
    {
        [, $allowed] = $this->scope();
        $run = PayrollRun::findOrFail($id);

        abort_if($allowed !== null && $run->branch_id !== null && ! in_array((int) $run->branch_id, $allowed, true), 403,
            'This payroll run is for another branch.');

        // Looking is one thing; changing a run that covers every branch is head office's to do.
        abort_if($forWriting && $allowed !== null && $run->branch_id === null, 403,
            'This payroll run covers the whole business, so only head office can change it.');

        return $run;
    }

    /**
     * The payslips on a run that this person may see: on a whole-business run, a branch login sees the staff of its
     * own branches and no one else's.
     */
    private function slipsFor(PayrollRun $run)
    {
        [, $allowed] = $this->scope();

        return $run->payslips()
            ->when($allowed !== null && $run->branch_id === null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('branch_id', $allowed)))
            ->with(['employee:id,name,staff_no,job_title,phone,bank_name,account_number,account_name', 'lines'])
            ->get()->sortBy(fn ($s) => $s->employee->name)->values();
    }
}
