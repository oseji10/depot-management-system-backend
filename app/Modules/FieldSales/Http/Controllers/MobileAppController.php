<?php

namespace App\Modules\FieldSales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\FieldSales\Models\AppDevice;
use App\Modules\FieldSales\Models\AppMessage;
use App\Modules\FieldSales\Models\AppMessageRecipient;
use App\Modules\FieldSales\Models\AppRelease;
use App\Modules\FieldSales\Services\ExpoPush;
use App\Modules\Organization\Models\Store;
use App\Modules\Organization\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The van salesman mobile app. Managers share the APK and see who downloaded and installed it, and send notifications;
 * the app registers its phone, and reads its notifications.
 */
class MobileAppController extends Controller
{
    // ---- managers ----

    /** Everything the Van app page shows: versions and downloads, the phones it is on, and notifications sent. */
    public function overview(Request $request): JsonResponse
    {
        $store = Store::findOrFail($request->user()->store_id ?? app(\App\Support\Tenancy\AccessScope::class)->requireStoreId());
        $releases = AppRelease::orderByDesc('created_at')->get();
        $current = $releases->firstWhere('is_current', true);

        $reps = $this->vanSalesmen();
        $devices = AppDevice::whereIn('user_id', $reps->keys())->orderByDesc('last_seen_at')->get()->groupBy('user_id');
        $since = now()->subDays(30);

        return response()->json([
            'download_url' => url("/api/v1/app/download/{$store->slug}"),
            'current' => $current ? $this->release($current) : null,
            'releases' => $releases->map(fn ($r) => $this->release($r))->values(),
            'downloads' => [
                'total' => (int) $releases->sum('downloads'),
                'last_30_days' => DB::table('van_app_downloads')->where('store_id', $store->id)->where('created_at', '>=', $since)->count(),
                'by_day' => DB::table('van_app_downloads')->where('store_id', $store->id)->where('created_at', '>=', now()->subDays(13)->startOfDay())
                    ->selectRaw('DATE(created_at) AS day, COUNT(*) AS n')->groupByRaw('DATE(created_at)')->pluck('n', 'day'),
            ],
            'installs' => $reps->map(function (User $u) use ($devices, $current) {
                $mine = $devices[$u->id] ?? collect();
                $latest = $mine->first();

                return [
                    'user' => ['id' => $u->id, 'name' => $u->name, 'phone' => $u->phone],
                    'installed' => $mine->isNotEmpty(),
                    'devices' => $mine->map(fn (AppDevice $d) => [
                        'id' => $d->id, 'model' => $d->model, 'device_name' => $d->device_name, 'os_version' => $d->os_version, 'app_version' => $d->app_version,
                        'push' => (bool) $d->push_token, 'first_seen_at' => $d->first_seen_at?->toIso8601String(), 'last_seen_at' => $d->last_seen_at?->toIso8601String(),
                        'outdated' => $current && $d->app_version && version_compare($d->app_version, $current->version, '<'),
                    ])->values(),
                    'last_seen_at' => $latest?->last_seen_at?->toIso8601String(),
                ];
            })->sortByDesc(fn ($r) => $r['last_seen_at'] ?? '')->values(),
            'notifications' => AppMessage::with('sender:id,name')->withCount(['recipients', 'recipients as read_count' => fn ($q) => $q->whereNotNull('read_at')])
                ->orderByDesc('created_at')->limit(50)->get()->map(fn (AppMessage $n) => [
                    'id' => $n->id, 'title' => $n->title, 'body' => $n->body, 'audience' => $n->audience, 'sent_at' => $n->created_at->toIso8601String(),
                    'sent_by' => $n->sender?->name, 'recipients' => $n->recipients_count, 'read' => $n->read_count, 'pushed' => $n->pushed, 'push_failed' => $n->push_failed,
                ]),
        ]);
    }

    /** Share a new version: the APK file itself, or a link to where it is kept (e.g. the Expo build page). */
    public function storeRelease(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:20', 'regex:/^\d+(\.\d+){0,3}$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'file' => ['required_without:external_url', 'nullable', 'file', 'max:204800'], // 200 MB
            'external_url' => ['required_without:file', 'nullable', 'url', 'max:500'],
            'is_current' => ['sometimes', 'boolean'],
        ], ['version.regex' => 'Use numbers like 1.0.2.', 'file.max' => 'The APK can be up to 200 MB.']);

        $file = $request->file('file');
        if ($file && strtolower($file->getClientOriginalExtension()) !== 'apk') {
            return response()->json(['message' => 'Choose the .apk file.', 'errors' => ['file' => ['Choose the .apk file.']]], 422);
        }

        $release = DB::transaction(function () use ($data, $file, $request) {
            $current = $data['is_current'] ?? true;
            if ($current) {
                AppRelease::query()->update(['is_current' => false]);
            }
            $path = $file?->storeAs('app-releases/'.$request->user()->store_id, 'depotpro-van-'.$data['version'].'-'.now()->format('YmdHis').'.apk', 'local');

            return AppRelease::create([
                'version' => $data['version'], 'notes' => $data['notes'] ?? null, 'file_path' => $path, 'file_name' => $file ? 'DepotPro-Van-'.$data['version'].'.apk' : null,
                'file_size' => $file?->getSize(), 'external_url' => $file ? null : $data['external_url'], 'is_current' => $current, 'uploaded_by' => $request->user()->id,
            ]);
        });

        return response()->json($this->release($release), 201);
    }

    public function makeCurrent(int $id): JsonResponse
    {
        $release = AppRelease::findOrFail($id);
        DB::transaction(function () use ($release) {
            AppRelease::query()->update(['is_current' => false]);
            $release->update(['is_current' => true]);
        });

        return response()->json($this->release($release->fresh()));
    }

    public function destroyRelease(int $id): JsonResponse
    {
        $release = AppRelease::findOrFail($id);
        if ($release->file_path) {
            Storage::disk('local')->delete($release->file_path);
        }
        $release->delete();

        return response()->json(null, 204);
    }

    /** Send a notification to every van salesman, or the ones picked. It shows in the app, and as a push on their phone. */
    public function notify(Request $request, ExpoPush $push): JsonResponse
    {
        $reps = $this->vanSalesmen();
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:1000'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['integer', Rule::in($reps->keys()->all())],
        ], ['user_ids.*.in' => 'Pick van salesmen of this business only.']);

        $to = empty($data['user_ids']) ? $reps->keys()->all() : array_values(array_unique($data['user_ids']));
        abort_if($to === [], 422, 'There are no van salesmen to send to yet.');

        $n = DB::transaction(function () use ($data, $to, $request) {
            $n = AppMessage::create(['title' => $data['title'], 'body' => $data['body'], 'audience' => empty($data['user_ids']) ? 'all' : 'selected', 'sent_by' => $request->user()->id]);
            AppMessageRecipient::insert(array_map(fn ($u) => ['van_app_message_id' => $n->id, 'user_id' => $u], $to));

            return $n;
        });

        $result = $push->send(AppDevice::whereIn('user_id', $to)->whereNotNull('push_token')->get(), $data['title'], $data['body'], ['notification_id' => $n->id]);
        if ($result['users']) {
            AppMessageRecipient::where('van_app_message_id', $n->id)->whereIn('user_id', array_keys($result['users']))->update(['pushed_at' => now()]);
        }
        $n->update(['pushed' => $result['sent'], 'push_failed' => $result['failed']]);

        return response()->json(['id' => $n->id, 'recipients' => count($to), 'pushed' => $result['sent'], 'push_failed' => $result['failed'],
            'no_app' => count($to) - AppDevice::whereIn('user_id', $to)->distinct('user_id')->count('user_id')], 201);
    }

    /** Who a notification went to, and who has read it. */
    public function notification(int $id): JsonResponse
    {
        $n = AppMessage::findOrFail($id);

        return response()->json([
            'id' => $n->id, 'title' => $n->title, 'body' => $n->body, 'sent_at' => $n->created_at->toIso8601String(),
            'recipients' => $n->recipients()->with('user:id,name')->get()->map(fn ($r) => [
                'user' => $r->user?->only(['id', 'name']), 'pushed_at' => $r->pushed_at?->toIso8601String(), 'read_at' => $r->read_at?->toIso8601String(),
            ])->sortBy(fn ($r) => $r['user']['name'] ?? '')->values(),
        ]);
    }

    // ---- the app ----

    /** The app says which phone it is on (and its push token) after signing in, and again now and then. */
    public function registerDevice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:100'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'os_version' => ['nullable', 'string', 'max:40'],
            'app_version' => ['nullable', 'string', 'max:20'],
            'push_token' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $request->user();
        abort_unless($user->store_id, 422, 'Sign in with a business account.');

        $device = AppDevice::withoutGlobalScopes()->firstOrNew(['user_id' => $user->id, 'device_id' => $data['device_id']]);
        $device->fill([...$data, 'store_id' => $user->store_id, 'last_seen_at' => now()]);
        $device->first_seen_at ??= now();
        $device->save();
        // The same push token on another account (phone handed over) is dropped there, so pushes reach the right person.
        if (! empty($data['push_token'])) {
            AppDevice::withoutGlobalScopes()->where('push_token', $data['push_token'])->where('id', '!=', $device->id)->update(['push_token' => null]);
        }

        $current = AppRelease::where('is_current', true)->first();

        return response()->json([
            'ok' => true,
            'latest' => $current ? ['version' => $current->version, 'notes' => $current->notes, 'download_url' => url('/api/v1/app/download/'.Store::find($user->store_id)?->slug)] : null,
        ]);
    }

    /** The signed-in van salesman's notifications, newest first. */
    public function mine(Request $request): JsonResponse
    {
        $rows = AppMessageRecipient::where('user_id', $request->user()->id)->with('notification:id,title,body,created_at')
            ->orderByDesc('id')->limit(100)->get()->filter(fn ($r) => $r->notification);

        return response()->json([
            'unread' => $rows->whereNull('read_at')->count(),
            'data' => $rows->map(fn ($r) => ['id' => $r->notification->id, 'title' => $r->notification->title, 'body' => $r->notification->body,
                'sent_at' => $r->notification->created_at->toIso8601String(), 'read_at' => $r->read_at?->toIso8601String()])->values(),
        ]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        AppMessageRecipient::where('user_id', $request->user()->id)->where('van_app_message_id', $id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function readAll(Request $request): JsonResponse
    {
        AppMessageRecipient::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    // ---- public ----

    /** The share link: counts the download, then hands over the current APK (or sends to where it is kept). */
    public function download(Request $request, string $slug): Response
    {
        $store = Store::where('slug', $slug)->firstOrFail();
        $release = AppRelease::withoutGlobalScopes()->where('store_id', $store->id)->where('is_current', true)->first();
        abort_unless($release, 404, 'The app is not available to download yet.');

        $release->increment('downloads');
        DB::table('van_app_downloads')->insert(['store_id' => $store->id, 'van_app_release_id' => $release->id, 'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255), 'created_at' => now()]);

        if ($release->external_url) {
            return redirect()->away($release->external_url);
        }
        abort_unless($release->file_path && Storage::disk('local')->exists($release->file_path), 404, 'The app file is missing. Ask your manager to upload it again.');

        return Storage::disk('local')->download($release->file_path, $release->file_name, ['Content-Type' => 'application/vnd.android.package-archive']);
    }

    // ---- helpers ----

    /** @return \Illuminate\Support\Collection<int, User> keyed by id */
    private function vanSalesmen()
    {
        $ids = Warehouse::where('type', 'van')->whereNotNull('assigned_user_id')->pluck('assigned_user_id')->unique();

        return User::query()->whereIn('id', $ids)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone'])->keyBy('id');
    }

    private function release(AppRelease $r): array
    {
        return ['id' => $r->id, 'version' => $r->version, 'notes' => $r->notes, 'file_name' => $r->file_name, 'file_size' => $r->file_size, 'external_url' => $r->external_url,
            'is_current' => $r->is_current, 'downloads' => $r->downloads, 'uploaded_at' => $r->created_at?->toIso8601String()];
    }
}
