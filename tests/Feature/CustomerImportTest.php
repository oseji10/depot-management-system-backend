<?php

namespace Tests\Feature;

use App\Modules\Organization\Services\StoreProvisioner;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Customers from a Bumpa export: duplicates and placeholders are skipped, and every skipped row says why. */
class CustomerImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_upload_skips_duplicates_and_reports_them(): void
    {
        $this->seed(PermissionSeeder::class);
        [$store, $owner] = app(StoreProvisioner::class)->provision(['name' => 'A', 'owner_name' => 'Ada', 'owner_email' => 'ada@a.test', 'owner_password' => 'password123']);
        $owner->refresh();
        Sanctum::actingAs($owner);

        $rows = [
            ['_row' => 2, 'Customer ID' => '2872893', 'Name' => 'Mrs Favour Kehinde', 'Phone' => '08100002255', 'Date Added' => '2026-07-01'],
            ['_row' => 3, 'Customer ID' => '2818142', 'Name' => 'Deleted Customer'],
            ['_row' => 4, 'Customer ID' => '2935155', 'Name' => 'Madam Peace', 'Phone' => '08153731044'],
            ['_row' => 5, 'Customer ID' => '2986571', 'Name' => 'Ujah Ladi', 'Phone' => '08153731044'],
            ['_row' => 6, 'Customer ID' => '3232451', 'Name' => 'Muhammad Sani', 'Phone' => '0706541287'],
            ['_row' => 7, 'Customer ID' => '3164398', 'Name' => 'walk-in customer', 'Phone' => '+2341234567890'],
            ['_row' => 8, 'Customer ID' => '2874367', 'Name' => 'Jamiu VSM'],
        ];
        $batch = ['id' => 'abc123', 'file_name' => 'customers.xlsx', 'total' => 7];

        $r = $this->postJson('/api/v1/imports/customers', ['batch' => $batch, 'rows' => $rows])->assertOk()->json();
        $this->assertSame(4, $r['counts']['customers_created']);
        $this->assertSame(1, $r['counts']['skipped_deleted']);
        $this->assertSame(1, $r['counts']['skipped_walk_in']);
        $this->assertSame(1, $r['counts']['duplicates']);
        $this->assertSame(1, $r['counts']['phone_dropped']);
        $this->assertSame(5, $r['skipped'][0]['row']);
        $this->assertStringContainsString('Duplicate, skipped: Madam Peace', $r['skipped'][0]['message']);
        $this->assertSame(6, $r['skipped'][1]['row']);
        $this->assertStringContainsString('0706541287', $r['skipped'][1]['message']);
        $this->assertNull(DB::table('customers')->where('name', 'Muhammad Sani')->value('phone'));
        $this->assertSame('2026-07-01', substr((string) DB::table('customers')->where('name', 'Mrs Favour Kehinde')->value('created_at'), 0, 10));
        $this->assertSame(0, DB::table('customers')->where('name', 'Deleted Customer')->count());

        // The same file again: everything is a duplicate, nothing new.
        $again = $this->postJson('/api/v1/imports/customers', ['batch' => ['id' => 'def456'] + $batch, 'rows' => $rows])->assertOk()->json();
        $this->assertArrayNotHasKey('customers_created', $again['counts']);
        $this->assertSame(5, $again["counts"]["duplicates"]);
        $this->assertStringContainsString('same Customer ID', $again['skipped'][0]['message']);
    }
}
