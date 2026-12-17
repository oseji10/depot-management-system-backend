<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use App\Support\Phone;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** One customer per phone number, however the number happens to be written. */
class CustomerPhoneTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): array
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        return [$store, $owner];
    }

    public function test_the_same_number_written_differently_is_the_same_number(): void
    {
        $this->assertSame('08030001111', Phone::key('08030001111'));
        $this->assertSame('08030001111', Phone::key('+234 803 000 1111'));
        $this->assertSame('08030001111', Phone::key('2348030001111'));
        $this->assertSame('08030001111', Phone::key('0803-000-1111'));
        $this->assertSame('08030001111', Phone::key('8030001111'));
        $this->assertNull(Phone::key(''));
        $this->assertNull(Phone::key(null));
        // A number from somewhere else is still only compared against itself.
        $this->assertSame('441632960961', Phone::key('+44 1632 960961'));
    }

    public function test_a_second_customer_cannot_take_a_number_already_on_file(): void
    {
        $this->signIn();

        $first = $this->postJson('/api/v1/customers', ['first_name' => 'Chidi', 'phone' => '08030001111', 'address' => 'Jeje road'])
            ->assertCreated()->json('id');

        foreach (['08030001111', '+2348030001111', '0803 000 1111', '8030001111'] as $spelling) {
            $this->postJson('/api/v1/customers', ['first_name' => 'Someone', 'phone' => $spelling, 'address' => 'Loko road'])
                ->assertStatus(422)
                ->assertJsonPath('errors.phone.0', fn ($m) => str_contains((string) $m, 'already on file'));
        }

        // A different number is fine, and the one typed is what gets stored.
        $second = $this->postJson('/api/v1/customers', ['first_name' => 'Ngozi', 'phone' => '+234 805 222 3333', 'address' => 'Loko road'])
            ->assertCreated()->json('id');
        $this->assertSame('+234 805 222 3333', DB::table('customers')->where('id', $second)->value('phone'));
        $this->assertSame('08052223333', DB::table('customers')->where('id', $second)->value('phone_key'));

        // Editing is checked the same way: Ngozi cannot be moved onto Chidi's number.
        $this->putJson("/api/v1/customers/{$second}", ['phone' => '0803-000-1111'])->assertStatus(422);
        // But keeping her own number, in any spelling, is allowed.
        $this->putJson("/api/v1/customers/{$second}", ['phone' => '08052223333'])->assertOk();
        $this->assertSame('08052223333', DB::table('customers')->where('id', $second)->value('phone'));

        // And the first customer can still be edited without tripping over themselves.
        $this->putJson("/api/v1/customers/{$first}", ['phone' => '+2348030001111'])->assertOk();
    }

    public function test_a_deleted_customer_frees_their_number(): void
    {
        $this->signIn();

        $id = $this->postJson('/api/v1/customers', ['first_name' => 'Chidi', 'phone' => '08030001111', 'address' => 'Jeje road'])->assertCreated()->json('id');
        $this->deleteJson("/api/v1/customers/{$id}")->assertSuccessful();

        $this->postJson('/api/v1/customers', ['first_name' => 'New person', 'phone' => '08030001111', 'address' => 'Jeje road'])->assertCreated();
    }

    public function test_the_repair_migration_fills_in_the_matching_number(): void
    {
        [$store] = $this->signIn();

        $id = DB::table('customers')->insertGetId(['store_id' => $store->id, 'name' => 'Old record', 'first_name' => 'Old',
            'phone' => '+234 803 000 2222', 'address' => 'Somewhere', 'credit_limit' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('customers')->where('id', $id)->update(['phone_key' => null]);

        (require base_path('database/migrations/2026_12_17_100001_customers_phone_key.php'))->up();

        $this->assertSame('08030002222', DB::table('customers')->where('id', $id)->value('phone_key'));
        $this->postJson('/api/v1/customers', ['first_name' => 'Copy', 'phone' => '08030002222', 'address' => 'Elsewhere'])->assertStatus(422);
    }
}
