<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Fuel vouchers to anyone (including someone not on the system), the top-up history and the usage figures. */
class FuelUsageTest extends TestCase
{
    use RefreshDatabase;

    public function test_vouchers_history_and_usage(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);

        $st = $this->postJson('/api/v1/fuel-stations', ['name' => 'Total', 'price_per_litre' => 90000])->assertCreated()->json('id');
        $this->postJson("/api/v1/fuel-stations/{$st}/top-up", ['amount' => 9_000_000, 'litres' => 100, 'method' => 'cash'])->assertSuccessful();
        $this->postJson('/api/v1/fuel-vouchers', ['fuel_station_id' => $st, 'recipient_type' => 'other', 'recipient_name' => 'Ali', 'litres' => 10, 'vehicle' => 'KJA-1'])->assertCreated();
        $mine = $this->postJson('/api/v1/fuel-vouchers', ['fuel_station_id' => $st, 'recipient_type' => 'user', 'driver_id' => $owner->id, 'litres' => 2])->assertCreated()->json('id');
        $this->postJson("/api/v1/fuel-vouchers/{$mine}/void", ['reason' => 'unused'])->assertOk();

        $this->assertContains($owner->id, collect($this->getJson('/api/v1/fuel-vouchers/people')->assertOk()->json('data'))->pluck('id')->all());

        $h = $this->getJson('/api/v1/fuel-history')->assertOk()->json('totals');
        $this->assertSame([9_000_000, 900_000, 8_100_000], [$h['topped_up'], $h['used'], $h['left']]);

        $u = $this->getJson('/api/v1/fuel-usage')->assertOk()->json();
        $this->assertSame('month', $u['by']);
        $this->assertCount(6, $u['points']);
        $this->assertSame(900_000, $u['total']['amount']);
        $this->assertEquals(10, $u['total']['litres']);
        $this->assertSame(1, $u['total']['vouchers']);
        $this->assertSame(90_000, $u['total']['average_price']);
        $this->assertSame('Ali', $u['top_people'][0]['name']);
        $this->assertSame('KJA-1', $u['top_vehicles'][0]['name']);

        foreach ([1 => 'day', 3 => 'month', 12 => 'month'] as $n => $by) {
            $p = $this->getJson("/api/v1/fuel-usage?period={$n}")->assertOk()->json();
            $this->assertSame($by, $p['by']);
            $this->assertSame(900_000, $p['total']['amount']);
            $this->assertSame(0, $p['previous']['amount']);
        }
        $this->assertCount(12, $this->getJson('/api/v1/fuel-usage?period=12')->json('points'));

        $m = $this->getJson('/api/v1/fuel-usage?month='.now()->format('Y-m'))->assertOk()->json();
        $this->assertSame('day', $m['by']);
        $this->assertCount(now()->daysInMonth, $m['points']);
        $this->assertSame(900_000, $m['total']['amount']);
        $this->assertEquals(10, collect($m['points'])->sum('litres'));
        $this->assertSame(0, $this->getJson('/api/v1/fuel-usage?month='.now()->subMonthNoOverflow()->format('Y-m'))->json('total.amount'));
        $this->getJson('/api/v1/fuel-usage?period=5')->assertStatus(422);
    }
}
