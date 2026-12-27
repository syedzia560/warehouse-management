<?php

namespace Tests\Feature;

use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class FileAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $warehouseA;

    private int $warehouseB;

    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Cache::flush();

        $this->owner = User::create([
            'name' => 'Owner',
            'email' => 'files-owner@example.test',
            'password' => 'SimplePassword123',
            'role_id' => DB::table('roles')->where('name', 'Owner')->value('id'),
        ]);
        $this->actingAs($this->owner)->postJson('/api/onboarding', [
            'name' => 'Al Khayal Hides',
            'address' => 'Dubai',
            'warehouse_name' => 'Warehouse A',
            'warehouse_address' => 'Al Qusais',
            'financial_year_month' => 1,
            'vat_registered' => false,
        ])->assertCreated();
        $this->owner->refresh();

        $this->warehouseA = (int) DB::table('warehouses')->where('company_id', $this->owner->company_id)->value('id');
        $this->warehouseB = (int) $this->postJson('/api/ops/warehouses', [
            'idempotency_key' => (string) Str::uuid(),
            'name' => 'Warehouse B',
            'address' => 'Sharjah',
            'code' => 'WHB',
        ])->assertCreated()->json('id');
        $this->bank = (int) DB::table('accounts')->where('company_id', $this->owner->company_id)->where('system_key', 'bank')->value('id');
    }

    private function makeUserWithPermissions(array $permissions, ?int $warehouseId = null): User
    {
        $roleId = (int) DB::table('roles')->insertGetId([
            'company_id' => $this->owner->company_id,
            'name' => 'Custom-'.Str::random(6),
            'is_system' => false,
        ]);
        foreach ($permissions as $perm) {
            $permId = DB::table('permissions')->where('name', $perm)->value('id');
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permId]);
        }
        $user = User::create([
            'name' => 'Scoped User',
            'email' => Str::random(8).'@example.test',
            'password' => 'SimplePassword123',
            'company_id' => $this->owner->company_id,
            'role_id' => $roleId,
        ]);
        if ($warehouseId !== null) {
            DB::table('user_warehouses')->insert(['user_id' => $user->id, 'warehouse_id' => $warehouseId]);
        }

        return $user;
    }

    private function fakeGoogleDrive(string $fileId = 'drv-file-1', string $downloadBody = '%PDF-1.4 fake bytes'): void
    {
        $folderSeq = 0;
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'test-access-token',
                'expires_in' => 3600,
            ], 200),
            'https://www.googleapis.com/drive/v3/files?*' => function (HttpRequest $req) use (&$folderSeq, $downloadBody) {
                if ($req->method() === 'GET') {
                    return Http::response(['files' => []], 200);
                }
                if ($req->method() === 'POST') {
                    $folderSeq++;

                    return Http::response([
                        'id' => 'folder-'.$folderSeq,
                        'name' => $req->data()['name'] ?? 'Folder',
                    ], 200);
                }
                if ($req->method() === 'DELETE') {
                    return Http::response('', 204);
                }

                return Http::response($downloadBody, 200);
            },
            'https://www.googleapis.com/drive/v3/files/'.rawurlencode($fileId).'*' => function (HttpRequest $req) use ($downloadBody) {
                if ($req->method() === 'DELETE') {
                    return Http::response('', 204);
                }

                return Http::response($downloadBody, 200);
            },
            'https://www.googleapis.com/upload/drive/v3/files*' => Http::response([
                'id' => $fileId,
                'name' => 'uploaded.pdf',
                'webViewLink' => 'https://drive.google.com/file/d/'.$fileId.'/view',
            ], 200),
        ]);
    }

    private function makePdf(string $name = 'receipt.pdf', string $bytes = '%PDF-1.4 test receipt'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function createExpense(int $warehouseId, string $amount = '50.00', bool $credit = false): int
    {
        $payload = [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $warehouseId,
            'date' => '2026-12-20',
            'category' => 'Fuel / Petrol',
            'description' => 'Truck fuel',
            'amount' => $amount,
        ];
        if (! $credit) {
            $payload['funding_account_id'] = $this->bank;
        }

        return (int) $this->postJson('/api/simple/expenses', $payload)->assertCreated()->json('id');
    }

    public function test_google_drive_upload_folder_hierarchy_private_proxy_and_permanent_delete(): void
    {
        Cache::flush();
        config([
            'google_drive.driver' => 'google_drive',
            'google_drive.client_id' => 'test-client-id',
            'google_drive.client_secret' => 'test-client-secret',
            'google_drive.refresh_token' => 'test-refresh-token',
            'google_drive.root_folder_id' => '',
            'google_drive.root_folder_name' => 'Warehouse_Management_Documents',
        ]);

        $pdfBytes = '%PDF-1.4 hello drive';
        $this->fakeGoogleDrive('drv-file-1', $pdfBytes);

        $expenseId = $this->createExpense($this->warehouseA);

        $upload = $this->post('/api/files', [
            'related_type' => 'expense',
            'related_id' => $expenseId,
            'notes' => 'Fuel receipt',
            'files' => [$this->makePdf('fuel-bill.pdf', $pdfBytes)],
        ], ['Accept' => 'application/json'])->assertCreated();

        $fileId = $upload->json('data.0.id');
        $this->assertNotNull($fileId);
        $this->assertSame('google_drive', $upload->json('data.0.disk'));
        $this->assertSame('Fuel receipt', $upload->json('data.0.notes'));
        $this->assertArrayNotHasKey('drive_web_view_link', $upload->json('data.0'));

        // Verify isolated root folder Warehouse_Management_Documents was created first.
        $folderCreations = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (HttpRequest $req) => $req->method() === 'POST' && str_contains($req->url(), 'https://www.googleapis.com/drive/v3/files'))
            ->map(fn (HttpRequest $req) => $req->data()['name'] ?? null)
            ->values()
            ->all();

        $this->assertSame([
            'Warehouse_Management_Documents',
            'Al Khayal Hides',
            'Warehouse A',
            'expense',
            '2026-12',
        ], $folderCreations);

        // Verify multipart upload happened.
        Http::assertSent(fn (HttpRequest $req) => $req->method() === 'POST'
            && str_contains($req->url(), 'https://www.googleapis.com/upload/drive/v3/files')
            && str_contains($req->body(), 'hello drive'));

        // Verify list hides drive_web_view_link and exposes proxy URLs.
        $list = $this->getJson('/api/files?related_type=expense&related_id='.$expenseId)
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertArrayNotHasKey('drive_web_view_link', $list->json('data.0'));
        $this->assertStringContainsString("/api/files/{$fileId}/download", $list->json('data.0.download_url'));
        $this->assertStringContainsString('inline=1', $list->json('data.0.preview_url'));

        // Verify attachment download & inline preview proxy exact bytes + nosniff.
        $download = $this->get("/api/files/{$fileId}/download")->assertOk();
        $this->assertSame($pdfBytes, $download->getContent());
        $this->assertStringStartsWith('attachment;', (string) $download->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));

        $preview = $this->get("/api/files/{$fileId}/download?inline=1")->assertOk();
        $this->assertSame($pdfBytes, $preview->getContent());
        $this->assertStringStartsWith('inline;', (string) $preview->headers->get('Content-Disposition'));

        // Verify expense list shows files_count = 1.
        $this->getJson('/api/simple/expenses?warehouse_id='.$this->warehouseA)
            ->assertOk()
            ->assertJsonPath('data.0.files_count', 1);

        // Permanent delete from Google Drive + soft delete in DB + audit entries.
        $this->deleteJson("/api/files/{$fileId}")->assertOk()->assertJson(['ok' => true]);

        Http::assertSent(fn (HttpRequest $req) => $req->method() === 'DELETE'
            && str_contains($req->url(), 'https://www.googleapis.com/drive/v3/files/drv-file-1'));

        $trashed = StoredFile::withTrashed()->find($fileId);
        $this->assertNotNull($trashed);
        $this->assertNotNull($trashed->deleted_at);
        $this->assertSame($this->owner->id, $trashed->deleted_by);

        $this->assertTrue(DB::table('audit_logs')->where('action', 'file_uploaded')->where('entity_id', $fileId)->exists());
        $this->assertTrue(DB::table('audit_logs')->where('action', 'file_deleted')->where('entity_id', $fileId)->exists());

        $this->getJson('/api/simple/expenses?warehouse_id='.$this->warehouseA)
            ->assertOk()
            ->assertJsonPath('data.0.files_count', 0);
    }

    public function test_google_drive_upload_rolls_back_remote_file_when_db_insert_fails(): void
    {
        Cache::flush();
        config([
            'google_drive.driver' => 'google_drive',
            'google_drive.client_id' => 'test-client-id',
            'google_drive.client_secret' => 'test-client-secret',
            'google_drive.refresh_token' => 'test-refresh-token',
            'google_drive.root_folder_id' => '',
            'google_drive.root_folder_name' => 'Warehouse_Management_Documents',
        ]);

        $this->fakeGoogleDrive('drv-orphan-1', '%PDF-1.4 orphan');
        $expenseId = $this->createExpense($this->warehouseA);

        StoredFile::creating(function () {
            throw new RuntimeException('Simulated DB insert failure');
        });

        try {
            $this->post('/api/files', [
                'related_type' => 'expense',
                'related_id' => $expenseId,
                'files' => [$this->makePdf('orphan.pdf', '%PDF-1.4 orphan')],
            ], ['Accept' => 'application/json'])->assertStatus(500);
        } finally {
            StoredFile::flushEventListeners();
        }

        Http::assertSent(fn (HttpRequest $req) => $req->method() === 'DELETE'
            && str_contains($req->url(), 'https://www.googleapis.com/drive/v3/files/drv-orphan-1'));
        $this->assertSame(0, StoredFile::withTrashed()->count());
    }

    public function test_multi_file_upload_and_invalid_extension_rejection(): void
    {
        Storage::fake('local');
        config(['google_drive.driver' => 'local']);

        $expenseId = $this->createExpense($this->warehouseA);

        $this->post('/api/files', [
            'related_type' => 'expense',
            'related_id' => $expenseId,
            'notes' => 'Batch receipts',
            'files' => [
                $this->makePdf('receipt1.pdf'),
                UploadedFile::fake()->image('photo2.png', 10, 10),
            ],
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonCount(2, 'data');

        $this->getJson('/api/simple/expenses?warehouse_id='.$this->warehouseA)
            ->assertOk()
            ->assertJsonPath('data.0.files_count', 2);

        $this->post('/api/files', [
            'related_type' => 'expense',
            'related_id' => $expenseId,
            'files' => [UploadedFile::fake()->createWithContent('bad.php', '<?php echo 1;')],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(2, StoredFile::count());
    }

    public function test_strict_warehouse_company_and_role_isolation(): void
    {
        config(['google_drive.driver' => 'local']);

        $expenseB = $this->createExpense($this->warehouseB);
        $uploaded = $this->post('/api/files', [
            'related_type' => 'expense',
            'related_id' => $expenseB,
            'files' => [$this->makePdf('whb-receipt.pdf')],
        ], ['Accept' => 'application/json'])->assertCreated();
        $fileIdB = (int) $uploaded->json('data.0.id');

        $expenseA = $this->createExpense($this->warehouseA);

        // Warehouse A accountant cannot list, upload, download, or delete Warehouse B files.
        $acctA = $this->makeUserWithPermissions(['finance.view', 'finance.post', 'operations.view'], $this->warehouseA);
        $this->actingAs($acctA)->getJson('/api/files?related_type=expense&related_id='.$expenseB)->assertStatus(403);
        $this->actingAs($acctA)->post('/api/files', [
            'related_type' => 'expense',
            'related_id' => $expenseB,
            'files' => [$this->makePdf('intrusion.pdf')],
        ], ['Accept' => 'application/json'])->assertStatus(403);
        $this->actingAs($acctA)->get("/api/files/{$fileIdB}/download")->assertStatus(403);
        $this->actingAs($acctA)->deleteJson("/api/files/{$fileIdB}")->assertStatus(403);

        // Read-only user in Warehouse A can list/download but cannot upload/delete.
        $uploadA = $this->actingAs($this->owner)->post('/api/files', [
            'related_type' => 'expense',
            'related_id' => $expenseA,
            'files' => [$this->makePdf('wha-receipt.pdf')],
        ], ['Accept' => 'application/json'])->assertCreated();
        $fileIdA = (int) $uploadA->json('data.0.id');

        $viewerA = $this->makeUserWithPermissions(['finance.view'], $this->warehouseA);
        $this->actingAs($viewerA)->getJson('/api/files?related_type=expense&related_id='.$expenseA)->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($viewerA)->get("/api/files/{$fileIdA}/download")->assertOk();
        $this->actingAs($viewerA)->post('/api/files', [
            'related_type' => 'expense',
            'related_id' => $expenseA,
            'files' => [$this->makePdf('blocked.pdf')],
        ], ['Accept' => 'application/json'])->assertStatus(403);
        $this->actingAs($viewerA)->deleteJson("/api/files/{$fileIdA}")->assertStatus(403);

        // Another company's owner gets 404 for Company 1 files.
        $otherCompanyId = (int) DB::table('companies')->insertGetId([
            'name' => 'Other Co',
            'address' => 'Abu Dhabi',
            'vat_registered' => false,
            'financial_year_month' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherOwner = User::create([
            'name' => 'Other Owner',
            'email' => 'other-company@example.test',
            'password' => 'SimplePassword123',
            'company_id' => $otherCompanyId,
            'role_id' => DB::table('roles')->where('name', 'Owner')->value('id'),
        ]);

        $this->actingAs($otherOwner)->getJson('/api/files?related_type=expense&related_id='.$expenseA)->assertStatus(404);
        $this->actingAs($otherOwner)->get("/api/files/{$fileIdA}/download")->assertStatus(404);
        $this->actingAs($otherOwner)->deleteJson("/api/files/{$fileIdA}")->assertStatus(404);
    }

    public function test_tier_one_two_three_targets_and_additive_purchase_id(): void
    {
        config(['google_drive.driver' => 'local']);

        $supplierId = (int) $this->postJson('/api/records/suppliers', ['name' => 'Facility One', 'active' => true])->assertCreated()->json('id');
        $customerId = (int) $this->postJson('/api/records/customers', ['name' => 'Export Buyer', 'country' => 'Pakistan', 'active' => true])->assertCreated()->json('id');
        $vehicleId = (int) $this->postJson('/api/records/vehicles', ['name' => 'Truck 1', 'plate_number' => 'DXB-101', 'capacity_kg' => '2000', 'active' => true])->assertCreated()->json('id');

        // Stock receipt returns additive purchase_id alongside id.
        $stockRes = $this->postJson('/api/simple/stock', [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouseA,
            'date' => '2026-12-20',
            'name' => 'Goat',
            'unit' => 'piece',
            'quantity' => '10',
            'total_cost' => '100.00',
            'supplier_id' => $supplierId,
            'invoice_reference' => 'INV-STK-1',
        ])->assertCreated();
        $this->assertNotNull($stockRes->json('id'));
        $this->assertNotNull($stockRes->json('purchase_id'));

        // Daily pickup returns additive purchase_id.
        $pickupRes = $this->postJson('/api/simple/pickups', [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouseA,
            'date' => '2026-12-20',
            'supplier_id' => $supplierId,
            'items' => [
                ['name' => 'Cow', 'unit' => 'piece', 'quantity' => '5', 'unit_price' => '20.00'],
            ],
        ])->assertCreated();
        $pickupPurchaseId = (int) $pickupRes->json('purchase_id');
        $this->assertGreaterThan(0, $pickupPurchaseId);

        // Supplier payment (Tier 2).
        $supplierPayId = (int) $this->postJson("/api/simple/purchases/{$pickupPurchaseId}/payment", [
            'idempotency_key' => (string) Str::uuid(),
            'date' => '2026-12-20',
            'amount' => '40.00',
            'funding_account_id' => $this->bank,
        ])->assertCreated()->json('id');

        // Delivery + receipt (Tier 1 & Tier 2).
        $goatMaterialId = (int) DB::table('material_items')->where('company_id', $this->owner->company_id)->where('name', 'Goat')->value('id');
        $deliveryId = (int) $this->postJson('/api/simple/deliveries', [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouseA,
            'date' => '2026-12-20',
            'stock_key' => 'material:'.$goatMaterialId,
            'quantity' => '2',
            'destination' => 'Karachi',
            'sale_amount' => '60.00',
            'paid' => false,
            'customer_id' => $customerId,
        ])->assertCreated()->json('id');
        $receiptId = (int) $this->postJson("/api/simple/deliveries/{$deliveryId}/payment", [
            'idempotency_key' => (string) Str::uuid(),
            'date' => '2026-12-20',
            'amount' => '30.00',
            'funding_account_id' => $this->bank,
        ])->assertCreated()->json('id');

        // Credit expense + expense payment (Tier 1 & Tier 2).
        $expenseId = $this->createExpense($this->warehouseA, '80.00', true);
        $expensePayId = (int) $this->postJson("/api/simple/expenses/{$expenseId}/payment", [
            'idempotency_key' => (string) Str::uuid(),
            'date' => '2026-12-20',
            'amount' => '30.00',
            'funding_account_id' => $this->bank,
        ])->assertCreated()->json('id');

        // Employee + work + employee payment (Tier 2).
        $employeeId = (int) $this->postJson('/api/ops/employees', [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouseA,
            'name' => 'Bilal',
            'job_title' => 'Driver',
            'starts_on' => '2026-12-01',
            'payment_basis' => 'monthly',
            'rate' => '1500.00',
        ])->assertCreated()->json('id');
        $workId = (int) $this->postJson('/api/ops/work', [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouseA,
            'employee_id' => $employeeId,
            'date' => '2026-12-20',
            'job_type' => 'Monthly salary',
            'basis' => 'monthly',
            'quantity' => '1',
            'amount' => '1500.00',
        ])->assertCreated()->json('id');
        $empPayId = (int) $this->postJson('/api/ops/employee-payments', [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouseA,
            'employee_id' => $employeeId,
            'date' => '2026-12-20',
            'kind' => 'wages',
            'amount' => '500.00',
            'funding_account_id' => $this->bank,
        ])->assertCreated()->json('id');

        // Simple event via stock action (Tier 1).
        $eventId = (int) $this->postJson('/api/simple/stock-actions', [
            'idempotency_key' => (string) Str::uuid(),
            'warehouse_id' => $this->warehouseA,
            'stock_key' => 'material:'.$goatMaterialId,
            'date' => '2026-12-20',
            'kind' => 'usage',
            'quantity' => '1',
            'total_cost' => '0.00',
            'reason' => 'Sample inspection',
        ])->assertCreated()->json('id');

        // Journal entry (Tier 3).
        $journalId = (int) DB::table('journal_entries')->where('company_id', $this->owner->company_id)->value('id');

        $targets = [
            ['purchase', $pickupPurchaseId],
            ['delivery', $deliveryId],
            ['expense', $expenseId],
            ['simple_event', $eventId],
            ['supplier_payment', $supplierPayId],
            ['delivery_receipt', $receiptId],
            ['expense_payment', $expensePayId],
            ['employee', $employeeId],
            ['employee_payment', $empPayId],
            ['work', $workId],
            ['journal_entry', $journalId],
            ['supplier', $supplierId],
            ['customer', $customerId],
            ['vehicle', $vehicleId],
            ['warehouse', $this->warehouseA],
        ];

        foreach ($targets as [$type, $id]) {
            $this->post('/api/files', [
                'related_type' => $type,
                'related_id' => $id,
                'files' => [$this->makePdf("{$type}-doc.pdf")],
            ], ['Accept' => 'application/json'])->assertCreated();
        }

        // Verify files_count surfaces on key list endpoints.
        $this->assertGreaterThanOrEqual(
            1,
            collect($this->getJson('/api/simple/purchases?warehouse_id='.$this->warehouseA)->assertOk()->json('data'))
                ->firstWhere('id', $pickupPurchaseId)['files_count'] ?? 0,
        );
        $this->assertSame(1, collect($this->getJson('/api/records/suppliers')->assertOk()->json('data'))->firstWhere('id', $supplierId)['files_count']);
        $this->assertSame(1, collect($this->getJson('/api/records/customers')->assertOk()->json('data'))->firstWhere('id', $customerId)['files_count']);
        $this->assertSame(1, collect($this->getJson('/api/records/vehicles')->assertOk()->json('data'))->firstWhere('id', $vehicleId)['files_count']);
        $this->assertSame(1, collect($this->getJson('/api/records/journal_entries')->assertOk()->json('data'))->firstWhere('id', $journalId)['files_count']);
        $this->assertSame(1, collect($this->getJson('/api/ops/warehouses')->assertOk()->json('data'))->firstWhere('id', $this->warehouseA)['files_count']);
    }
}
