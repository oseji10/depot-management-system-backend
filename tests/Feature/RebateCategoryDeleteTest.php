<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Getting rid of a rebate category that was set up by mistake, and what happens when one is already in use. */
class RebateCategoryDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unused_rebate_category_is_deleted_and_leaves_the_agreement_editor(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $junk = $this->postJson('/api/v1/rebate-categories', ['code' => 'REBATE_1', 'name' => 'REBATE 1'])->assertCreated()->json('id');
        $this->postJson('/api/v1/rebate-categories', ['code' => 'RGB2', 'name' => 'Returnable glass'])->assertCreated();

        $names = fn () => array_column($this->getJson('/api/v1/rebate-categories')->assertOk()->json('data'), 'name');
        $this->assertContains('REBATE 1', $names());

        // Nothing uses it, so it goes.
        $this->deleteJson("/api/v1/rebate-categories/{$junk}")->assertNoContent();
        $this->assertNotContains('REBATE 1', $names(), 'a deleted category no longer feeds the agreement editor');
        $this->assertContains('Returnable glass', $names(), 'the others are untouched');

        // Its code is freed, so the same code can be used again.
        $this->postJson('/api/v1/rebate-categories', ['code' => 'REBATE_1', 'name' => 'Rebate one'])->assertCreated();
    }

    public function test_a_rebate_category_in_use_is_refused_with_a_reason(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        Sanctum::actingAs($owner->refresh());

        $cat = $this->postJson('/api/v1/rebate-categories', ['code' => 'RGB2', 'name' => 'Returnable glass'])->assertCreated()->json('id');
        $this->postJson('/api/v1/rebate-agreements', [
            'name' => 'NBC 2026', 'effective_from' => now()->startOfYear()->toDateString(), 'method' => 'all_units',
            'accounting_treatment' => 'income', 'is_active' => true,
            'clusters' => [['name' => 'Standard', 'sort_order' => 1, 'tiers' => [['rebate_category_id' => $cat, 'from_cases' => 0, 'to_cases' => null, 'rate' => 5]]]],
        ])->assertCreated();

        $this->deleteJson("/api/v1/rebate-categories/{$cat}")->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'cannot be deleted') && str_contains((string) $m, 'inactive'));
        $this->assertDatabaseHas('rebate_categories', ['id' => $cat, 'deleted_at' => null]);

        // Switching it off instead is always allowed, and that is what takes it out of the agreement editor.
        $this->putJson("/api/v1/rebate-categories/{$cat}", ['name' => 'Returnable glass', 'is_active' => false])->assertOk();
        $this->assertFalse((bool) DB::table('rebate_categories')->where('id', $cat)->value('is_active'));
    }
}
