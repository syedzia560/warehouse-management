<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DocumentExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DataImportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::create(['name' => 'Import owner', 'email' => 'import@example.test', 'password' => 'ImportPassword123', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
        $this->actingAs($this->owner)->postJson('/api/onboarding', ['name' => 'Import company', 'address' => 'Test', 'warehouse_name' => 'A', 'warehouse_address' => 'Test', 'financial_year_month' => 1, 'vat_registered' => false])->assertCreated();
        $this->owner->refresh();
        $this->warehouse = DB::table('warehouses')->value('id');
    }

    private function preview(string $resource, string $content, string $filename = 'records.csv')
    {
        return $this->post('/api/imports/'.$resource.'/preview', ['file' => UploadedFile::fake()->createWithContent($filename, $content), 'warehouse_id' => $this->warehouse, 'date' => '2026-12-08'], ['Accept' => 'application/json']);
    }

    public function test_preview_has_no_business_effect_and_confirmation_is_idempotent(): void
    {
        $body = "name,contact_person,email,phone,country,address\nReal Supplier,Ali,ali@example.test,123,Pakistan,Karachi\n";
        $id = $this->preview('suppliers', $body)->assertCreated()->assertJsonPath('can_commit', true)->json('id');
        $this->assertDatabaseCount('suppliers', 0);
        $this->postJson('/api/imports/'.$id.'/commit')->assertOk()->assertJsonPath('count', 1);
        $this->postJson('/api/imports/'.$id.'/commit')->assertOk()->assertJsonPath('count', 1);
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'import_committed', 'entity' => 'data_imports']);
    }

    public function test_stale_unique_values_roll_back_all_rows_and_invalid_rows_cannot_commit(): void
    {
        $id = $this->preview('vehicles', "name,plate_number,capacity_kg\nTruck A,AA,1000\nTruck B,BB,2000\n")->assertCreated()->json('id');
        $this->postJson('/api/records/vehicles', ['name' => 'Existing', 'plate_number' => 'BB', 'capacity_kg' => '1'])->assertCreated();
        $this->postJson('/api/imports/'.$id.'/commit')->assertUnprocessable();
        $this->assertDatabaseMissing('vehicles', ['plate_number' => 'AA']);
        $bad = $this->preview('employees', "name,job_title,starts_on,payment_basis,rate,phone\nJoe,Worker,not-date,piece,-1,\n")->assertCreated()->assertJsonPath('can_commit', false)->json('id');
        $this->postJson('/api/imports/'.$bad.'/commit')->assertUnprocessable();
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_unicode_xlsx_roster_is_imported_once_with_warehouse_scope(): void
    {
        $headers = ['name', 'job_title', 'starts_on', 'payment_basis', 'rate', 'phone'];
        $book = DocumentExport::xlsx([$headers, ['علی', 'Worker', '2026-12-01', 'monthly', '2000.00', '123']]);
        $id = $this->preview('employees', $book, 'roster.xlsx')->assertCreated()->assertJsonPath('can_commit', true)->json('id');
        $this->postJson('/api/imports/'.$id.'/commit')->assertOk();
        $this->assertDatabaseHas('employees', ['name' => 'علی', 'warehouse_id' => $this->warehouse]);
        $this->preview('employees', $book, 'roster.xlsx')->assertCreated()->assertJsonPath('can_commit', false);
        $this->get('/api/imports/employees/template/xlsx')->assertOk();
    }

    public function test_opening_balances_reject_unbalanced_and_control_accounts_and_duplicate_postings(): void
    {
        $bad = $this->preview('opening-balances', "account_code,debit,credit\n1010,10.00,0.00\n3000,0.00,9.00\n")->assertCreated()->assertJsonPath('can_commit', false)->json('id');
        $this->postJson('/api/imports/'.$bad.'/commit')->assertUnprocessable();
        $this->preview('opening-balances', "account_code,debit,credit\n1200,10.00,0.00\n3000,0.00,10.00\n")->assertCreated()->assertJsonPath('can_commit', false);
        $body = "account_code,debit,credit\n1010,10.00,0.00\n3000,0.00,10.00\n";
        $id = $this->preview('opening-balances', $body)->assertCreated()->json('id');
        $this->postJson('/api/imports/'.$id.'/commit')->assertOk();
        $this->assertDatabaseCount('journal_entries', 1);
        $same = $this->preview('opening-balances', $body)->assertCreated()->json('id');
        $this->postJson('/api/imports/'.$same.'/commit')->assertConflict();
        $reordered = $this->preview('opening-balances', "account_code,debit,credit\n3000,0,10.0\n1010,10.0,0\n")->assertCreated()->json('id');
        $this->postJson('/api/imports/'.$reordered.'/commit')->assertConflict();
        $this->assertDatabaseCount('journal_entries', 1);
    }

    public function test_only_super_admin_can_import_and_expired_previews_cannot_commit(): void
    {
        $id = $this->preview('suppliers', "name,contact_person,email,phone,country,address\nSupplier,,,,,\n")->assertCreated()->json('id');
        $this->travel(61)->minutes();
        $this->postJson('/api/imports/'.$id.'/commit')->assertConflict();
        $op = User::create(['name' => 'Operator', 'email' => 'op@example.test', 'password' => 'OperatorPassword123', 'company_id' => $this->owner->company_id, 'role_id' => DB::table('roles')->where('name', 'Warehouse Operator')->value('id')]);
        $this->actingAs($op)->get('/api/imports/suppliers/template/csv')->assertForbidden();
        $this->postJson('/api/imports/'.$id.'/commit')->assertForbidden();
    }

    public function test_unknown_headers_xml_entities_and_unknown_label_assets_are_rejected(): void
    {
        $this->preview('vehicles', "password,name,capacity_kg\n123,Truck,5\n")->assertUnprocessable();
        $path = tempnam(sys_get_temp_dir(), 'hides-xxe-');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', '<!DOCTYPE worksheet [<!ENTITY secret SYSTEM "file:///etc/passwd">]><worksheet>&secret;</worksheet>');
        $zip->close();
        try {
            $this->preview('vehicles', file_get_contents($path), 'bad.xlsx')->assertUnprocessable();
        } finally {
            unlink($path);
        }
        $this->get('/api/labels/assets/labels.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=utf-8');
        $this->get('/api/labels/assets/secret.env')->assertNotFound();
    }

    public function test_employees_with_same_name_can_be_imported_into_different_warehouses(): void
    {
        $other = DB::table('warehouses')->insertGetId(['company_id' => $this->owner->company_id, 'name' => 'B', 'address' => 'B', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $csv = "name,job_title,starts_on,payment_basis,rate,phone\nSame Name,Worker,2026-12-01,monthly,1500.00,123\n";
        $first = $this->preview('employees', $csv)->assertCreated()->assertJsonPath('can_commit', true)->json('id');
        $this->postJson('/api/imports/'.$first.'/commit')->assertOk();
        $this->preview('employees', $csv)->assertCreated()->assertJsonPath('can_commit', false);
        $second = $this->post('/api/imports/employees/preview', ['file' => UploadedFile::fake()->createWithContent('whb.csv', $csv), 'warehouse_id' => $other, 'date' => '2026-12-08'], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('can_commit', true)->json('id');
        $this->postJson('/api/imports/'.$second.'/commit')->assertOk();
        $this->assertDatabaseHas('employees', ['name' => 'Same Name', 'warehouse_id' => $this->warehouse]);
        $this->assertDatabaseHas('employees', ['name' => 'Same Name', 'warehouse_id' => $other]);
    }
}
