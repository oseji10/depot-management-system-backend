<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Organization\Models\Warehouse;
use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The van salesman app: sharing the APK and counting downloads, phones registering, and notifications with read receipts. */
class MobileAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_share_install_and_notify(): void
    {
        Storage::fake('local');
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'a'], ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]])]);
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'Alpha Depot', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        $w = Warehouse::withoutGlobalScopes()->where('store_id', $store->id)->firstOrFail();

        Sanctum::actingAs($owner);
        $musa = $this->postJson('/api/v1/reps', ['name' => 'Musa', 'email' => 'musa@a.test', 'password' => 'password123', 'phone' => '0803', 'branch_id' => $w->branch_id])->assertCreated()->json('id');
        $ali = $this->postJson('/api/v1/reps', ['name' => 'Ali', 'email' => 'ali@a.test', 'password' => 'password123', 'phone' => '0805', 'branch_id' => $w->branch_id])->assertCreated()->json('id');

        // Share version 1.0.0 as an APK file.
        $this->postJson('/api/v1/mobile-app/releases', ['version' => '1.0.0', 'file' => UploadedFile::fake()->create('app.pdf', 10)])->assertStatus(422);
        $this->post('/api/v1/mobile-app/releases', ['version' => '1.0.0', 'notes' => 'First', 'file' => UploadedFile::fake()->create('app-release.apk', 500, 'application/vnd.android.package-archive')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('is_current', true);
        $o = $this->getJson('/api/v1/mobile-app')->assertOk()->json();
        $this->assertStringEndsWith('/api/v1/app/download/'.$store->slug, $o['download_url']);
        $this->assertCount(2, $o['installs']);
        $this->assertFalse($o['installs'][0]['installed']);

        // Anyone with the link downloads it; each download is counted.
        $this->get("/api/v1/app/download/{$store->slug}")->assertOk()->assertDownload('DepotPro-Van-1.0.0.apk');
        $this->get("/api/v1/app/download/{$store->slug}")->assertOk();
        $this->assertSame(2, $this->getJson('/api/v1/mobile-app')->json('downloads.total'));

        // A newer version kept elsewhere becomes the current one; the link now sends there.
        $this->postJson('/api/v1/mobile-app/releases', ['version' => '1.1.0', 'external_url' => 'https://expo.dev/artifacts/eas/abc.apk'])->assertCreated();
        $this->get("/api/v1/app/download/{$store->slug}")->assertRedirect('https://expo.dev/artifacts/eas/abc.apk');

        // Musa installs the app on two phones (one old version); Ali has not installed it.
        Sanctum::actingAs(User::findOrFail($musa));
        $this->postJson('/api/v1/app/devices', ['device_id' => 'A1', 'model' => 'Tecno Spark 10', 'os_version' => '13', 'app_version' => '1.0.0', 'push_token' => 'ExponentPushToken[aaa]'])
            ->assertOk()->assertJsonPath('latest.version', '1.1.0');
        $this->postJson('/api/v1/app/devices', ['device_id' => 'B2', 'model' => 'Itel A70', 'app_version' => '1.1.0', 'push_token' => 'ExponentPushToken[bbb]'])->assertOk();
        $this->postJson('/api/v1/app/devices', ['device_id' => 'A1', 'model' => 'Tecno Spark 10', 'app_version' => '1.0.0', 'push_token' => 'ExponentPushToken[aaa]'])->assertOk();
        $this->assertSame(2, DB::table('van_app_devices')->where('user_id', $musa)->count());

        Sanctum::actingAs($owner);
        $o = $this->getJson('/api/v1/mobile-app')->assertOk()->json();
        $m = collect($o['installs'])->firstWhere('user.id', $musa);
        $this->assertTrue($m['installed']);
        $this->assertCount(2, $m['devices']);
        $this->assertTrue(collect($m['devices'])->firstWhere('model', 'Tecno Spark 10')['outdated']);
        $this->assertFalse(collect($o['installs'])->firstWhere('user.id', $ali)['installed']);

        // A notification to everyone: pushed to Musa's phones (one has since uninstalled), Ali gets it in the app later.
        $this->postJson('/api/v1/mobile-app/notifications', ['title' => 'Price change', 'body' => 'Coke 50cl is now 6,500 a crate.', 'user_ids' => [999999]])->assertStatus(422);
        $r = $this->postJson('/api/v1/mobile-app/notifications', ['title' => 'Price change', 'body' => 'Coke 50cl is now 6,500 a crate.'])->assertCreated()->json();
        $this->assertSame([2, 1, 1, 1], [$r['recipients'], $r['pushed'], $r['push_failed'], $r['no_app']]);
        Http::assertSent(fn ($req) => str_contains($req->url(), 'exp.host') && count($req->data()) === 2 && $req->data()[0]['title'] === 'Price change');
        $this->assertSame(1, DB::table('van_app_devices')->whereNull('push_token')->count()); // the uninstalled one is not tried again

        // Musa reads it in the app.
        Sanctum::actingAs(User::findOrFail($musa));
        $this->getJson('/api/v1/app/notifications')->assertOk()->assertJsonPath('unread', 1)->assertJsonPath('data.0.title', 'Price change');
        $this->postJson("/api/v1/app/notifications/{$r['id']}/read")->assertOk();
        $this->getJson('/api/v1/app/notifications')->assertJsonPath('unread', 0);

        Sanctum::actingAs($owner);
        $this->getJson('/api/v1/mobile-app')->assertJsonPath('notifications.0.read', 1)->assertJsonPath('notifications.0.recipients', 2);
        $detail = $this->getJson("/api/v1/mobile-app/notifications/{$r['id']}")->assertOk()->json('recipients');
        $this->assertNotNull(collect($detail)->firstWhere('user.id', $musa)['read_at']);
        $this->assertNull(collect($detail)->firstWhere('user.id', $ali)['read_at']);

        // A van salesman cannot manage the app.
        Sanctum::actingAs(User::findOrFail($ali));
        $this->getJson('/api/v1/mobile-app')->assertForbidden();
    }
}
