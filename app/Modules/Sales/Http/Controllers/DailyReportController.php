<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Reports\DailyReportSender;
use App\Modules\Sales\Reports\DailySalesReport;
use App\Support\Tenancy\AccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/** Settings for the automatic daily sales report, a test send, and the PDF for any day. */
class DailyReportController extends Controller
{
    public function __construct(private AccessScope $access, private DailyReportSender $sender)
    {
    }

    public function show(): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $members = DB::table('user_stores')->where('store_id', $storeId)->pluck('user_id');
        $settings = $this->sender->settings($storeId);
        $users = DB::table('users')->whereIn('id', $members)->where('is_active', true)->whereNotNull('email')->orderBy('name')->get(['id', 'name', 'email']);
        // Each person's roles here, so the page can show who a ticked role already covers.
        $roleIds = DB::table('model_has_roles')->whereIn('model_id', $users->pluck('id'))->where('model_type', 'like', '%User')
            ->whereIn('role_id', DB::table('roles')->where('store_id', $storeId)->select('id'))->get(['model_id', 'role_id'])->groupBy('model_id');
        $ownerRoles = DB::table('roles')->where('store_id', $storeId)
            ->where(fn ($q) => Schema::hasColumn('roles', 'system_key') ? $q->where('system_key', 'owner')->orWhere('name', 'Owner') : $q->where('name', 'Owner'))->pluck('id')->all();

        return response()->json([
            'settings' => collect($settings)->except(['last_sent', 'last_run'])->all(),
            'last_sent' => $settings['last_sent'],
            'last_run' => $settings['last_run'] ?? null,
            'recipients' => $this->sender->recipients($storeId),
            'pdf_ready' => class_exists(\Dompdf\Dompdf::class),
            'timezone' => DB::table('stores')->where('id', $storeId)->value('timezone') ?: 'Africa/Lagos',
            'roles' => DB::table('roles')->where('store_id', $storeId)->orderBy('name')->get(['id', 'name']),
            'users' => $users->map(function ($u) use ($roleIds, $ownerRoles) {
                $ids = collect($roleIds[$u->id] ?? [])->pluck('role_id')->map(fn ($v) => (int) $v)->values()->all();

                return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role_ids' => $ids, 'owner' => array_intersect($ids, $ownerRoles) !== []];
            })->values(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'time' => ['required', 'date_format:H:i'],
            'day' => ['required', 'in:today,yesterday'],
            'owners' => ['required', 'boolean'],
            'user_ids' => ['array', 'max:100'], 'user_ids.*' => ['integer'],
            'role_ids' => ['array', 'max:50'], 'role_ids.*' => ['integer', Rule::exists('roles', 'id')->where('store_id', $storeId)],
            'emails' => ['array', 'max:30'], 'emails.*' => ['email', 'max:150'],
        ]);

        $this->sender->save($storeId, $data);

        return $this->show();
    }

    /** Send the report now: to everyone set up, or only to the person asking (a test). */
    public function send(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'only_me' => ['sometimes', 'boolean']]);

        $to = ($data['only_me'] ?? false) ? [$request->user()->email] : null;
        $sent = $this->sender->send($storeId, $data['date'] ?? null, $to, false);
        $failed = $this->sender->settings($storeId)['last_run']['failed'] ?? [];

        if ($sent === []) {
            abort(422, $failed ? 'The email could not be sent: '.$failed[0]['reason'] : 'Nobody is set to receive the report.');
        }

        return response()->json(['sent_to' => $sent, 'failed' => $failed]);
    }

    /** Dry run: what would happen now and who would get it. Nothing is sent. */
    public function dryRun(Request $request): JsonResponse
    {
        $storeId = $this->access->requireStoreId();
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $d = $this->sender->dryRun($storeId, $data['date'] ?? null);
        unset($d['pdf_data']);

        return response()->json($d);
    }

    /** The PDF for one day (or the HTML version when the PDF library is not installed yet). */
    public function pdf(Request $request, DailySalesReport $report)
    {
        $storeId = $this->access->requireStoreId();
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $r = $report->build($storeId, $this->sender->reportDate($storeId, $data['date'] ?? null));
        $pdf = $this->sender->pdf($r);

        return $pdf !== null
            ? response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="daily-sales-report-'.$r['date'].'.pdf"'])
            : response(view('reports.daily-sales', ['r' => $r])->render(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
