<?php

namespace App\Modules\FieldSales\Services;

use App\Modules\FieldSales\Models\AppDevice;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends push notifications to the van salesman app through Expo's push service. Phones that Expo says no longer
 * have the app (uninstalled, or the token was reset) lose their token, so they are not tried again.
 */
class ExpoPush
{
    /**
     * @param  iterable<AppDevice>  $devices  devices with a push token
     * @return array{sent: int, failed: int, users: array<int, true>}  users = whose phone accepted at least one
     */
    public function send(iterable $devices, string $title, string $body, array $data = []): array
    {
        $byToken = [];
        foreach ($devices as $d) {
            if ($d->push_token) {
                $byToken[$d->push_token] = $d;
            }
        }
        $sent = 0;
        $failed = 0;
        $users = [];

        foreach (array_chunk(array_keys($byToken), 100) as $tokens) {
            $messages = array_map(fn ($t) => ['to' => $t, 'title' => $title, 'body' => $body, 'data' => $data, 'sound' => 'default', 'channelId' => 'default', 'priority' => 'high'], $tokens);

            try {
                $req = Http::timeout(15)->acceptJson();
                if ($token = config('services.expo.access_token')) {
                    $req = $req->withToken($token);
                }
                $res = $req->post(config('services.expo.push_url'), $messages);
                $tickets = $res->json('data') ?? [];
            } catch (\Throwable $e) {
                Log::warning('Expo push failed: '.$e->getMessage());
                $failed += count($tokens);

                continue;
            }

            foreach ($tokens as $i => $t) {
                $ticket = $tickets[$i] ?? null;
                if (($ticket['status'] ?? null) === 'ok') {
                    $sent++;
                    $users[$byToken[$t]->user_id] = true;
                } else {
                    $failed++;
                    if (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered') {
                        AppDevice::withoutGlobalScopes()->where('push_token', $t)->update(['push_token' => null]);
                    }
                }
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'users' => $users];
    }
}
