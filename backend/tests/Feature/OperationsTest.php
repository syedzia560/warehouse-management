<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Decimal;
use App\Services\OperationalAlerts;
use App\Services\Operations;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $a;

    private int $b;

    private int $locA;

    private int $locB;

    private int $supplier;

    private int $species;

    private int $vehicle;

    private int $employee;

    private int $customer;

    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::create(['name' => 'Test owner', 'email' => 'ops@example.test', 'password' => 'TestPassword123!', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
        $this->actingAs($this->owner)->postJson('/api/onboarding', ['name' => 'Operations test', 'address' => 'Test', 'warehouse_name' => 'Warehouse A', 'warehouse_address' => 'A', 'financial_year_month' => 1, 'vat_registered' => false])->assertCreated();
        $this->owner->refresh();
        $this->a = DB::table('warehouses')->value('id');
        $this->b = $this->create('warehouses', ['name' => 'Warehouse B', 'address' => 'B']);
        $this->locA = $this->master('locations', ['name' => 'Area A', 'code' => 'A', 'warehouse_id' => $this->a]);
        $this->locB = $this->master('locations', ['name' => 'Area B', 'code' => 'B', 'warehouse_id' => $this->b]);
        $this->supplier = $this->master('suppliers', ['name' => 'Test slaughterhouse']);
        $this->species = $this->master('species', ['name' => 'Cow']);
        $this->vehicle = $this->master('vehicles', ['name' => 'Test truck', 'plate_number' => 'TEST', 'capacity_kg' => '5000']);
        $this->customer = $this->master('customers', ['name' => 'Test buyer', 'country' => 'Pakistan']);
        $this->bank = DB::table('accounts')->where('system_key', 'bank')->value('id');
        $this->employee = $this->create('employees', ['warehouse_id' => $this->a, 'name' => 'Test driver and worker', 'job_title' => 'Driver', 'starts_on' => '2026-12-01', 'payment_basis' => 'monthly', 'rate' => '2000.00']);
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function master(string $r, array $d): int
    {
        return $this->postJson('/api/records/'.$r, $d)->assertCreated()->json('id');
    }

    private function create(string $r, array $d): int
    {
        return $this->postJson('/api/ops/'.$r, ['idempotency_key' => $this->key(), ...$d])->assertCreated()->json('id');
    }

    private function trip(string $basis = 'piece', string $rate = '10.00'): int
    {
        return $this->create('trips', ['warehouse_id' => $this->a, 'date' => '2026-12-01', 'driver_id' => $this->employee, 'vehicle_id' => $this->vehicle, 'allocation_basis' => 'pieces', 'pickups' => [['supplier_id' => $this->supplier, 'species_id' => $this->species, 'collected_pieces' => 100, 'collected_kg' => '200.000', 'purchase_basis' => $basis, 'rate' => $rate]]]);
    }

    private function receive(int $trip): int
    {
        $item = DB::table('collection_items')->where('trip_id', $trip)->value('id');
        $this->postJson('/api/ops/trips/'.$trip.'/receive', ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locA, 'items' => [['collection_item_id' => $item, 'received_pieces' => 100, 'accepted_pieces' => 100, 'received_kg' => '200.000', 'accepted_kg' => '200.000']]])->assertOk();

        return DB::table('inventory_batches')->where('receipt_item_id', DB::table('goods_receipt_items')->where('collection_item_id', $item)->value('id'))->value('id');
    }

    private function finished(): int
    {
        $batch = $this->receive($this->trip());
        $p = $this->create('processing', ['warehouse_id' => $this->a, 'date' => '2026-12-03', 'inputs' => [['batch_id' => $batch, 'pieces' => 100, 'weight_kg' => '200.000']], 'materials' => []]);
        $this->postJson('/api/ops/processing/'.$p.'/complete', ['idempotency_key' => $this->key(), 'date' => '2026-12-04', 'inspection_passed' => true, 'normal_loss_pieces' => 0, 'abnormal_loss_pieces' => 0, 'outputs' => [['location_id' => $this->locA, 'pieces' => 100, 'weight_kg' => '190.000', 'grade' => 'A']]])->assertOk();

        return DB::table('processing_outputs')->where('processing_id', $p)->value('batch_id');
    }

    private function sale(string $recognition = 'dispatch', string $currency = 'AED', string $rate = '1', string $amount = '3000.00'): int
    {
        return $this->create('sales', ['warehouse_id' => $this->a, 'date' => '2026-12-04', 'customer_id' => $this->customer, 'destination' => 'Pakistan', 'currency' => $currency, 'exchange_rate' => $rate, 'amount' => $amount, 'recognition' => $recognition]);
    }

    private function container(int $sale, int $batch, string $revenue = '3000.00', int $pieces = 100, string $kg = '190.000'): int
    {
        return $this->create('containers', ['warehouse_id' => $this->a, 'sale_id' => $sale, 'date' => '2026-12-05', 'container_number' => 'TEST-'.Str::random(5), 'revenue' => $revenue, 'items' => [['batch_id' => $batch, 'pieces' => $pieces, 'weight_kg' => $kg]]]);
    }

    private function dispatch(int $container): void
    {
        $this->postJson('/api/ops/containers/'.$container.'/dispatch', ['idempotency_key' => $this->key(), 'date' => '2026-12-06', 'documents_verified' => true, 'authorization_note' => 'Authorized test dispatch after external document checks'])->assertOk();
    }

    private function control(string $resource, array $data): int
    {
        return $this->postJson('/api/controls/'.$resource, ['idempotency_key' => $this->key(), ...$data])->assertCreated()->json('id');
    }

    public function test_partial_receipts_allocate_fixed_purchase_and_transport_once(): void
    {
        $trip = $this->trip('fixed', '1000.00');
        $this->create('costs', ['warehouse_id' => $this->a, 'date' => '2026-12-01', 'trip_id' => $trip, 'category' => 'transport', 'description' => 'Trip cost', 'amount' => '100.00']);
        $item = DB::table('collection_items')->where('trip_id', $trip)->value('id');
        $payload = ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locA, 'items' => [['collection_item_id' => $item, 'received_pieces' => 40, 'accepted_pieces' => 40, 'received_kg' => '80.000', 'accepted_kg' => '80.000', 'final' => false]]];
        $this->postJson('/api/ops/trips/'.$trip.'/receive', $payload)->assertOk();
        $this->postJson('/api/ops/trips/'.$trip.'/receive', $payload)->assertOk();
        $this->assertSame(1, DB::table('goods_receipts')->count());
        $this->assertEquals('440.00', DB::table('stock_movements')->sum('value_aed'));
        $this->assertEquals('collecting', DB::table('collection_trips')->where('id', $trip)->value('status'));
        $this->postJson('/api/ops/costs', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-02', 'trip_id' => $trip, 'category' => 'transport', 'description' => 'Late cost', 'amount' => '10.00'])->assertUnprocessable();
        $payload['idempotency_key'] = $this->key();
        $payload['items'][0] = ['collection_item_id' => $item, 'received_pieces' => 60, 'accepted_pieces' => 60, 'received_kg' => '120.000', 'accepted_kg' => '120.000', 'final' => true];
        $this->postJson('/api/ops/trips/'.$trip.'/receive', $payload)->assertOk();
        $this->assertEquals('received', DB::table('collection_trips')->where('id', $trip)->value('status'));
        $this->assertEquals('1100.00', DB::table('stock_movements')->sum('value_aed'));
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('warehouses.0.reconciliation_difference', '0.00');
    }

    public function test_approved_count_supplier_return_invoice_and_payment_do_not_duplicate_costs(): void
    {
        $batch = $this->receive($this->trip());
        $return = $this->control('adjustments', ['warehouse_id' => $this->a, 'batch_id' => $batch, 'date' => '2026-12-03', 'kind' => 'supplier_return', 'pieces' => 10, 'weight_kg' => '20.000', 'reason' => 'Rejected quality returned to slaughterhouse']);
        $this->postJson('/api/controls/adjustments/'.$return.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-03'])->assertOk();
        $item = DB::table('inventory_batches')->where('id', $batch)->value('receipt_item_id');
        $invoice = $this->control('invoices', ['warehouse_id' => $this->a, 'supplier_id' => $this->supplier, 'date' => '2026-12-03', 'due_on' => '2026-12-31', 'reference' => 'INV-A', 'amount' => '900.00', 'receipt_items' => [$item], 'material_lots' => []]);
        $this->control('payments', ['warehouse_id' => $this->a, 'invoice_id' => $invoice, 'date' => '2026-12-04', 'amount' => '400.00', 'funding_account_id' => $this->bank]);
        $this->postJson('/api/controls/payments', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'invoice_id' => $invoice, 'date' => '2026-12-04', 'amount' => '501.00', 'funding_account_id' => $this->bank])->assertUnprocessable();
        $this->getJson('/api/controls/invoices')->assertOk()->assertJsonPath('data.0.outstanding', '500.00');
        $count = $this->control('adjustments', ['warehouse_id' => $this->a, 'batch_id' => $batch, 'date' => '2026-12-05', 'kind' => 'count', 'pieces' => 80, 'weight_kg' => '160.000', 'reason' => 'Physical count discovered ten missing skins']);
        $this->postJson('/api/controls/adjustments/'.$count.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-05'])->assertOk();
        $this->assertEquals(80, Operations::balance($batch)->pieces);
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('warehouses.0.reconciliation_difference', '0.00');
    }

    public function test_payroll_uses_accrued_earnings_and_deductions_reduce_available_wages(): void
    {
        $work = $this->create('work', ['warehouse_id' => $this->a, 'employee_id' => $this->employee, 'date' => '2026-12-01', 'job_type' => 'Salary', 'basis' => 'monthly', 'quantity' => '1', 'rate' => '2000.00']);
        $run = $this->control('payroll', ['warehouse_id' => $this->a, 'date' => '2026-12-31', 'period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'lines' => [['employee_id' => $this->employee, 'work_entry_id' => $work, 'deductions' => '100.00', 'deduction_note' => 'Agreed statutory withholding']]]);
        $this->postJson('/api/controls/payroll/'.$run.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-31'])->assertOk();
        $this->assertEquals('1900.00', (new Operations($this->owner))->employeeBalance($this->employee, $this->a)['payable']);
        $this->postJson('/api/ops/employee-payments', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'employee_id' => $this->employee, 'date' => '2026-12-31', 'kind' => 'wages', 'amount' => '2000.00', 'funding_account_id' => $this->bank])->assertUnprocessable();
        $pdf = $this->get('/api/exports/payroll/'.$run.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $xlsx = $this->get('/api/exports/payroll/'.$run.'/xlsx')->assertOk()->getContent();
        $this->assertStringStartsWith('PK', $xlsx);
    }

    public function test_shipment_checklist_requires_verified_unexpired_private_evidence(): void
    {
        Storage::fake('local');
        $batch = $this->finished();
        $c = $this->container($this->sale(), $batch);
        $this->postJson('/api/shipments/'.$c.'/requirements', ['kind' => 'health_certificate', 'required' => true])->assertOk();
        $dispatch = ['idempotency_key' => $this->key(), 'date' => '2026-12-06', 'documents_verified' => true, 'authorization_note' => 'External documents checked by authorized supervisor'];
        $this->postJson('/api/ops/containers/'.$c.'/dispatch', $dispatch)->assertUnprocessable();
        $doc = $this->post('/api/shipments/'.$c.'/documents', ['kind' => 'health_certificate', 'expires_on' => '2026-12-31', 'file' => UploadedFile::fake()->image('certificate.png')], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->postJson('/api/shipment-documents/'.$doc.'/verify', ['verified' => true, 'verification_note' => 'Checked original authority certificate and container identity'])->assertOk();
        $this->get('/api/shipment-documents/'.$doc.'/download')->assertOk();
        $this->getJson('/api/shipments/'.$c.'/documents')->assertOk()->assertJsonMissingPath('documents.0.path');
        $this->postJson('/api/ops/containers/'.$c.'/dispatch', $dispatch)->assertOk();
        $this->get('/api/exports/packing/'.$c.'/pdf')->assertOk();
        $this->get('/api/exports/invoice/'.$c.'/pdf')->assertOk();
    }

    public function test_delivered_customer_return_restores_stock_and_unpaid_credit_reduces_receivable(): void
    {
        $batch = $this->finished();
        $container = $this->container($this->sale(), $batch);
        $this->dispatch($container);
        $this->postJson('/api/ops/containers/'.$container.'/deliver', ['idempotency_key' => $this->key(), 'date' => '2026-12-07'])->assertOk();
        $reservation = DB::table('stock_reservations')->where('container_id', $container)->value('id');
        $this->postJson('/api/customer-adjustments/returns', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-08', 'reservation_id' => $reservation, 'pieces' => 10, 'weight_kg' => '19.000', 'credit_original' => '300.00', 'reason' => 'Approved quality return inspected and accepted', 'inspection_passed' => true])->assertCreated();
        $this->assertEquals(10, Operations::balance($batch)->pieces);
        $this->postJson('/api/ops/containers/'.$container.'/receipt', ['idempotency_key' => $this->key(), 'date' => '2026-12-09', 'amount' => '2700.00', 'exchange_rate' => '1', 'funding_account_id' => $this->bank])->assertOk();
        $this->postJson('/api/ops/containers/'.$container.'/close', ['idempotency_key' => $this->key(), 'date' => '2026-12-09'])->assertOk();
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.revenue', '2700.00')->assertJsonPath('totals.cogs', '900.00')->assertJsonPath('totals.reconciliation_difference', '0.00');
        $this->getJson('/api/ops/containers/'.$container)->assertOk()->assertJsonPath('contribution_profit', '1800.00');
    }

    public function test_paid_customer_return_requires_refund_and_supplier_return_creates_refundable_credit(): void
    {
        $batch = $this->finished();
        $container = $this->container($this->sale(), $batch);
        $this->dispatch($container);
        $this->postJson('/api/ops/containers/'.$container.'/receipt', ['idempotency_key' => $this->key(), 'date' => '2026-12-06', 'amount' => '3000.00', 'exchange_rate' => '1', 'funding_account_id' => $this->bank])->assertOk();
        $this->postJson('/api/ops/containers/'.$container.'/deliver', ['idempotency_key' => $this->key(), 'date' => '2026-12-07'])->assertOk();
        $reservation = DB::table('stock_reservations')->where('container_id', $container)->value('id');
        $return = $this->postJson('/api/customer-adjustments/returns', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-08', 'reservation_id' => $reservation, 'pieces' => 10, 'weight_kg' => '19.000', 'credit_original' => '300.00', 'reason' => 'Agreed customer return after quality inspection', 'inspection_passed' => true])->assertCreated()->json('id');
        $this->postJson('/api/ops/containers/'.$container.'/close', ['idempotency_key' => $this->key(), 'date' => '2026-12-09'])->assertUnprocessable();
        $this->postJson('/api/customer-adjustments/refunds', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-09', 'return_id' => $return, 'amount' => '300.00', 'exchange_rate' => '1', 'funding_account_id' => $this->bank])->assertCreated();
        $this->postJson('/api/ops/containers/'.$container.'/close', ['idempotency_key' => $this->key(), 'date' => '2026-12-09'])->assertOk();
        $raw = $this->receive($this->trip());
        $item = DB::table('inventory_batches')->where('id', $raw)->value('receipt_item_id');
        $invoice = $this->control('invoices', ['warehouse_id' => $this->a, 'supplier_id' => $this->supplier, 'reference' => 'PAID-RETURN', 'date' => '2026-12-03', 'due_on' => '2026-12-31', 'amount' => '1000.00', 'receipt_items' => [$item], 'material_lots' => []]);
        $this->control('payments', ['warehouse_id' => $this->a, 'invoice_id' => $invoice, 'date' => '2026-12-04', 'amount' => '1000.00', 'funding_account_id' => $this->bank]);
        $adjustment = $this->control('adjustments', ['warehouse_id' => $this->a, 'batch_id' => $raw, 'date' => '2026-12-05', 'kind' => 'supplier_return', 'pieces' => 10, 'weight_kg' => '20.000', 'reason' => 'Agreed return of ten purchased skins']);
        $this->postJson('/api/controls/adjustments/'.$adjustment.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-05'])->assertOk();
        $this->getJson('/api/controls/invoices')->assertOk()->assertJsonPath('data.0.outstanding', '-100.00');
        $this->control('refunds', ['warehouse_id' => $this->a, 'invoice_id' => $invoice, 'date' => '2026-12-06', 'amount' => '100.00', 'funding_account_id' => $this->bank]);
        $this->getJson('/api/controls/invoices')->assertOk()->assertJsonPath('data.0.outstanding', '0.00');
    }

    public function test_consumable_counts_cancelled_reservations_and_scoped_cost_redaction(): void
    {
        $material = $this->create('materials', ['name' => 'Countable salt', 'kind' => 'salt', 'unit' => 'kg', 'reorder_level' => '50']);
        $lot = $this->create('material-lots', ['warehouse_id' => $this->a, 'material_id' => $material, 'date' => '2026-12-01', 'quantity' => '100.000', 'unit_cost' => '2.00']);
        $count = $this->control('material-counts', ['warehouse_id' => $this->a, 'lot_id' => $lot, 'date' => '2026-12-02', 'kind' => 'count', 'quantity' => '90.000', 'reason' => 'Ten kilograms damaged in storage']);
        $this->postJson('/api/controls/material-counts/'.$count.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-02'])->assertOk();
        $this->assertEquals('90.000', Operations::materialBalance($lot)->quantity);
        $batch = $this->finished();
        $sale = $this->sale();
        $c = $this->container($sale, $batch);
        $this->postJson('/api/ops/containers/'.$c.'/cancel', ['idempotency_key' => $this->key(), 'date' => '2026-12-06', 'reason' => 'Customer requested different container'])->assertOk();
        $this->container($sale, $batch);
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
        $this->get('/api/batch-labels/'.$batch)->assertOk()->assertSee('HIDES:BATCH:'.$batch);
        $id = $this->postJson('/api/users', ['name' => 'Count supervisor', 'email' => 'count@example.test', 'password' => 'SupervisorPassword123', 'role_id' => DB::table('roles')->where('name', 'Warehouse Supervisor')->value('id'), 'all_warehouses' => false, 'warehouse_ids' => [$this->a]])->assertCreated()->json('id');
        $this->actingAs(User::findOrFail($id))->getJson('/api/controls/material-counts')->assertOk()->assertJsonMissingPath('data.0.value_aed');
        $this->getJson('/api/customer-adjustments/returns')->assertForbidden();
    }

    public function test_stale_count_rolls_back_and_reweigh_does_not_change_cost(): void
    {
        $batch = $this->receive($this->trip());
        $stale = $this->control('adjustments', ['warehouse_id' => $this->a, 'batch_id' => $batch, 'date' => '2026-12-03', 'kind' => 'count', 'pieces' => 90, 'weight_kg' => '180.000', 'reason' => 'Initial physical count request']);
        $reweigh = $this->control('adjustments', ['warehouse_id' => $this->a, 'batch_id' => $batch, 'date' => '2026-12-03', 'kind' => 'count', 'pieces' => 100, 'weight_kg' => '190.000', 'reason' => 'Scale check confirmed ten kg moisture loss']);
        $this->postJson('/api/controls/adjustments/'.$reweigh.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-03'])->assertOk();
        $this->postJson('/api/controls/adjustments/'.$stale.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-03'])->assertUnprocessable();
        $this->assertEquals(100, Operations::balance($batch)->pieces);
        $this->assertEquals('1000.00', Operations::balance($batch)->value_aed);
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_payroll_aggregates_daily_jobs_without_posting_duplicate_expenses_and_alerts_are_deduplicated(): void
    {
        $one = $this->create('work', ['warehouse_id' => $this->a, 'employee_id' => $this->employee, 'date' => '2026-12-01', 'job_type' => 'Loading', 'basis' => 'day', 'quantity' => '1', 'rate' => '100.00']);
        $two = $this->create('work', ['warehouse_id' => $this->a, 'employee_id' => $this->employee, 'date' => '2026-12-02', 'job_type' => 'Loading', 'basis' => 'day', 'quantity' => '1', 'rate' => '100.00']);
        $run = $this->control('payroll', ['warehouse_id' => $this->a, 'date' => '2026-12-31', 'period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'lines' => [['employee_id' => $this->employee, 'work_entry_ids' => [$one, $two], 'deductions' => '0.00']]]);
        $this->postJson('/api/controls/payroll/'.$run.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-31'])->assertOk();
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.expenses', '200.00');
        $this->assertEquals('200.00', DB::table('payroll_lines')->where('run_id', $run)->value('gross'));
        $this->create('materials', ['name' => 'Alert salt', 'kind' => 'salt', 'unit' => 'kg', 'reorder_level' => '50']);
        $first = OperationalAlerts::generate();
        $second = OperationalAlerts::generate();
        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $second);
    }

    public function test_partial_foreign_currency_customer_refunds_clear_the_book_balance_exactly(): void
    {
        $this->postJson('/api/settings/currencies', ['code' => 'USD', 'name' => 'US Dollar'])->assertCreated();
        $batch = $this->finished();
        $c = $this->container($this->sale('dispatch', 'USD', '3.67', '3.00'), $batch, '3.00');
        $this->dispatch($c);
        $this->postJson('/api/ops/containers/'.$c.'/receipt', ['idempotency_key' => $this->key(), 'date' => '2026-12-06', 'amount' => '3.00', 'exchange_rate' => '3.67', 'funding_account_id' => $this->bank])->assertOk();
        $this->postJson('/api/ops/containers/'.$c.'/deliver', ['idempotency_key' => $this->key(), 'date' => '2026-12-07'])->assertOk();
        $return = $this->postJson('/api/customer-adjustments/returns', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-08', 'reservation_id' => DB::table('stock_reservations')->where('container_id', $c)->value('id'), 'pieces' => 10, 'weight_kg' => '19.000', 'credit_original' => '1.00', 'inspection_passed' => true, 'reason' => 'Inspected customer return with agreed currency credit'])->assertCreated()->json('id');
        foreach (['0.33', '0.67'] as $amount) {
            $this->postJson('/api/customer-adjustments/refunds', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-09', 'return_id' => $return, 'amount' => $amount, 'exchange_rate' => '3.68', 'funding_account_id' => $this->bank])->assertCreated();
        }
        $this->assertEquals('3.67', DB::table('customer_refunds')->sum('book_aed'));
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.exchange_loss', '0.01')->assertJsonPath('totals.reconciliation_difference', '0.00');
        $this->get('/api/exports/credit/'.$return.'/pdf')->assertOk();
    }

    public function test_cancelling_unposted_payroll_releases_earnings_for_a_corrected_run(): void
    {
        $work = $this->create('work', ['warehouse_id' => $this->a, 'employee_id' => $this->employee, 'date' => '2026-12-01', 'job_type' => 'Loading', 'basis' => 'day', 'quantity' => '1', 'rate' => '100.00']);
        $data = ['warehouse_id' => $this->a, 'date' => '2026-12-31', 'period_from' => '2026-12-01', 'period_to' => '2026-12-31', 'lines' => [['employee_id' => $this->employee, 'work_entry_ids' => [$work], 'deductions' => '0.00']]];
        $draft = $this->control('payroll', $data);
        $this->postJson('/api/controls/payroll/'.$draft.'/cancel', ['idempotency_key' => $this->key(), 'date' => '2026-12-31', 'reason' => 'Correcting draft payroll selection'])->assertOk();
        $corrected = $this->control('payroll', $data);
        $this->postJson('/api/controls/payroll/'.$corrected.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-31'])->assertOk();
        $this->assertSame(1, DB::table('payroll_line_earnings')->where('active', true)->count());
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.expenses', '100.00');
    }

    public function test_postgres_approved_control_records_cannot_be_modified_directly(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL control immutability triggers.');
        }
        $batch = $this->receive($this->trip());
        $adjustment = $this->control('adjustments', ['warehouse_id' => $this->a, 'batch_id' => $batch, 'date' => '2026-12-03', 'kind' => 'writeoff', 'pieces' => 10, 'weight_kg' => '20.000', 'reason' => 'Approved stock damage write-off']);
        $this->postJson('/api/controls/adjustments/'.$adjustment.'/approve', ['idempotency_key' => $this->key(), 'date' => '2026-12-03'])->assertOk();
        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('stock_adjustments')->where('id', $adjustment)->update(['reason' => 'Changed after approval']));
    }

    public function test_hr_choices_and_employee_login_links_do_not_cross_warehouse_scope(): void
    {
        $make = function (string $role, string $email, int $warehouse) {
            return $this->postJson('/api/users', ['name' => $role, 'email' => $email, 'password' => 'WarehousePassword123', 'role_id' => DB::table('roles')->where('name', $role)->value('id'), 'all_warehouses' => false, 'warehouse_ids' => [$warehouse]])->assertCreated()->json('id');
        };
        $other = $make('Driver', 'driver-other@example.test', $this->b);
        $manager = $make('Warehouse Manager', 'manager-scope@example.test', $this->a);
        $this->actingAs(User::findOrFail($manager));
        $choices = $this->getJson('/api/ops/options')->assertOk()->json('users');
        $this->assertNotContains($other, array_column($choices, 'id'));
        $this->postJson('/api/ops/employees', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'user_id' => $other, 'name' => 'Wrong linked warehouse', 'job_title' => 'Driver', 'starts_on' => '2026-12-01', 'payment_basis' => 'day', 'rate' => '10.00'])->assertUnprocessable();
        $this->assertDatabaseMissing('employees', ['name' => 'Wrong linked warehouse']);
    }

    public function test_complete_lifecycle_costs_payroll_shipping_and_profit_reconcile(): void
    {
        $trip = $this->trip();
        $this->create('costs', ['warehouse_id' => $this->a, 'date' => '2026-12-01', 'category' => 'fuel', 'description' => 'Trip transport', 'amount' => '100.00', 'trip_id' => $trip, 'funding_account_id' => $this->bank]);
        $raw = $this->receive($trip);
        $this->assertSame('1100.00', number_format((float) Operations::balance($raw)->value_aed, 2, '.', ''));
        $salt = $this->create('materials', ['name' => 'Industrial salt', 'kind' => 'salt', 'unit' => 'kg', 'reorder_level' => '50.000']);
        $lot = $this->create('material-lots', ['warehouse_id' => $this->a, 'date' => '2026-12-02', 'material_id' => $salt, 'quantity' => '200.000', 'unit_cost' => '2.00', 'funding_account_id' => $this->bank]);
        $p = $this->create('processing', ['warehouse_id' => $this->a, 'date' => '2026-12-03', 'inputs' => [['batch_id' => $raw, 'pieces' => 100, 'weight_kg' => '200.000']], 'materials' => [['lot_id' => $lot, 'quantity' => '50.000']]]);
        $this->create('work', ['warehouse_id' => $this->a, 'date' => '2026-12-03', 'employee_id' => $this->employee, 'job_type' => 'Salting', 'basis' => 'job', 'quantity' => '1', 'rate' => '200.00', 'processing_id' => $p]);
        $this->create('costs', ['warehouse_id' => $this->a, 'date' => '2026-12-03', 'category' => 'electricity', 'description' => 'Processing electricity allocation', 'amount' => '100.00', 'processing_id' => $p, 'funding_account_id' => $this->bank]);
        $this->postJson('/api/ops/processing/'.$p.'/complete', ['idempotency_key' => $this->key(), 'date' => '2026-12-04', 'inspection_passed' => true, 'normal_loss_pieces' => 4, 'abnormal_loss_pieces' => 1, 'outputs' => [['location_id' => $this->locA, 'pieces' => 95, 'weight_kg' => '180.000', 'grade' => 'A']]])->assertOk();
        $finished = DB::table('processing_outputs')->where('processing_id', $p)->value('batch_id');
        $this->assertEquals(0, Operations::balance($raw)->pieces);
        $this->assertEquals(1485, Operations::balance($finished)->value_aed);
        $this->assertEquals(150, Operations::materialBalance($lot)->quantity);
        $this->create('employee-payments', ['warehouse_id' => $this->a, 'date' => '2026-12-04', 'employee_id' => $this->employee, 'kind' => 'advance', 'amount' => '50.00', 'funding_account_id' => $this->bank]);
        $this->create('employee-payments', ['warehouse_id' => $this->a, 'date' => '2026-12-04', 'employee_id' => $this->employee, 'kind' => 'wages', 'amount' => '150.00', 'funding_account_id' => $this->bank]);
        $this->create('employee-payments', ['warehouse_id' => $this->a, 'date' => '2026-12-04', 'employee_id' => $this->employee, 'kind' => 'advance_recovery', 'amount' => '50.00']);
        $this->getJson('/api/ops/employees/'.$this->employee.'/statement')->assertOk()->assertJsonPath('balances.0.payable', '0.00')->assertJsonPath('balances.0.advances', '0.00');
        $container = $this->container($this->sale(), $finished, '3000.00', 95, '180.000');
        $this->create('costs', ['warehouse_id' => $this->a, 'date' => '2026-12-05', 'category' => 'freight', 'description' => 'Container freight', 'amount' => '300.00', 'container_id' => $container, 'funding_account_id' => $this->bank]);
        $this->dispatch($container);
        $this->getJson('/api/ops/containers/'.$container)->assertOk()->assertJsonPath('contribution_profit', '1215.00')->assertJsonPath('profit_status', 'Recognized; costs open');
        $this->postJson('/api/ops/containers/'.$container.'/deliver', ['idempotency_key' => $this->key(), 'date' => '2026-12-10'])->assertOk();
        $this->postJson('/api/ops/containers/'.$container.'/receipt', ['idempotency_key' => $this->key(), 'date' => '2026-12-10', 'amount' => '3000.00', 'exchange_rate' => '1', 'funding_account_id' => $this->bank])->assertOk();
        $this->postJson('/api/ops/containers/'.$container.'/close', ['idempotency_key' => $this->key(), 'date' => '2026-12-10'])->assertOk();
        $report = $this->getJson('/api/ops/report?warehouse_id='.$this->a)->assertOk()->json();
        $this->assertSame('1200.00', $report['totals']['net_profit']);
        $this->assertSame('0.00', $report['totals']['reconciliation_difference']);
        $this->assertSame('300.00', $report['totals']['subledger_inventory']);
        $this->assertDatabaseCount('batch_lineage', 1);
    }

    public function test_each_container_is_restricted_to_its_warehouse_and_transfer_preserves_value(): void
    {
        $batch = $this->finished();
        $t = $this->create('transfers', ['warehouse_id' => $this->a, 'destination_warehouse_id' => $this->b, 'location_id' => $this->locB, 'date' => '2026-12-04', 'batch_id' => $batch, 'pieces' => 20, 'weight_kg' => '38.000']);
        $child = DB::table('stock_transfers')->where('id', $t)->value('batch_id');
        $this->assertEquals(80, Operations::balance($batch)->pieces);
        $this->assertEquals(20, Operations::balance($child)->pieces);
        $sale = $this->sale();
        $this->postJson('/api/ops/containers', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'sale_id' => $sale, 'date' => '2026-12-05', 'container_number' => 'WRONG', 'revenue' => '500.00', 'items' => [['batch_id' => $child, 'pieces' => 10, 'weight_kg' => '19.000']]])->assertUnprocessable();
        $this->assertDatabaseCount('containers', 0);
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_receiving_and_dispatch_are_idempotent_and_stock_cannot_be_oversold(): void
    {
        $trip = $this->trip();
        $item = DB::table('collection_items')->where('trip_id', $trip)->value('id');
        $d = ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locA, 'items' => [['collection_item_id' => $item, 'received_pieces' => 100, 'accepted_pieces' => 100, 'received_kg' => '200', 'accepted_kg' => '200']]];
        $this->postJson('/api/ops/trips/'.$trip.'/receive', $d)->assertOk();
        $this->postJson('/api/ops/trips/'.$trip.'/receive', $d)->assertOk();
        $this->postJson('/api/ops/trips/'.$trip.'/receive', [...$d, 'idempotency_key' => $this->key()])->assertUnprocessable();
        $this->assertDatabaseCount('goods_receipts', 1);
        $batch = $this->finished();
        $sale = $this->sale();
        $container = $this->container($sale, $batch, '2000.00', 60, '114.000');
        $this->postJson('/api/ops/containers', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'sale_id' => $sale, 'date' => '2026-12-05', 'container_number' => 'OVER', 'revenue' => '1000.00', 'items' => [['batch_id' => $batch, 'pieces' => 50, 'weight_kg' => '95.000']]])->assertUnprocessable();
        $d = ['idempotency_key' => $this->key(), 'date' => '2026-12-06', 'documents_verified' => true, 'authorization_note' => 'Test'];
        $this->postJson('/api/ops/containers/'.$container.'/dispatch', $d)->assertOk();
        $this->postJson('/api/ops/containers/'.$container.'/dispatch', $d)->assertOk();
        $this->assertEquals(40, Operations::balance($batch)->pieces);
    }

    public function test_material_overconsumption_and_invalid_processing_output_roll_back(): void
    {
        $batch = $this->receive($this->trip());
        $m = $this->create('materials', ['name' => 'Chemical', 'kind' => 'chemical', 'unit' => 'litre', 'reorder_level' => '1']);
        $lot = $this->create('material-lots', ['warehouse_id' => $this->a, 'date' => '2026-12-02', 'material_id' => $m, 'quantity' => '10', 'unit_cost' => '5']);
        $d = ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-03', 'inputs' => [['batch_id' => $batch, 'pieces' => 100, 'weight_kg' => '200']], 'materials' => [['lot_id' => $lot, 'quantity' => '11']]];
        $before = DB::table('journal_entries')->count();
        $this->postJson('/api/ops/processing', $d)->assertUnprocessable();
        $this->assertEquals(100, Operations::balance($batch)->pieces);
        $this->assertDatabaseCount('processing_orders', 0);
        $this->assertDatabaseCount('journal_entries', $before);
        $d['materials'][0]['quantity'] = '5';
        $p = $this->postJson('/api/ops/processing', $d)->assertCreated()->json('id');
        $this->postJson('/api/ops/processing/'.$p.'/complete', ['idempotency_key' => $this->key(), 'date' => '2026-12-04', 'inspection_passed' => true, 'normal_loss_pieces' => 0, 'abnormal_loss_pieces' => 0, 'outputs' => [['location_id' => $this->locA, 'pieces' => 101, 'weight_kg' => '190']]])->assertUnprocessable();
        $this->assertDatabaseCount('processing_outputs', 0);
    }

    public function test_flexible_purchase_and_job_rates_are_snapshotted(): void
    {
        $batch = $this->receive($this->trip('kg', '3.50'));
        $this->assertEquals(700, Operations::balance($batch)->value_aed);
        $this->create('employee-rates', ['employee_id' => $this->employee, 'job_type' => 'Loading', 'basis' => 'piece', 'rate' => '0.50']);
        $this->create('work', ['warehouse_id' => $this->a, 'date' => '2026-12-04', 'employee_id' => $this->employee, 'job_type' => 'Loading', 'basis' => 'piece', 'quantity' => '100']);
        $this->assertDatabaseHas('work_entries', ['amount' => 50]);
        $this->create('employee-rates', ['employee_id' => $this->employee, 'job_type' => 'Loading', 'basis' => 'piece', 'rate' => '0.75']);
        $this->assertDatabaseHas('work_entries', ['rate' => 0.50, 'amount' => 50]);
    }

    public function test_delivery_recognition_customer_advances_and_exchange_differences(): void
    {
        $this->postJson('/api/settings/currencies', ['code' => 'USD', 'name' => 'US Dollar'])->assertCreated();
        $batch = $this->finished();
        $container = $this->container($this->sale('delivery', 'USD', '3.50', '100.00'), $batch, '100.00');
        $this->postJson('/api/ops/containers/'.$container.'/receipt', ['idempotency_key' => $this->key(), 'date' => '2026-12-05', 'amount' => '40.00', 'exchange_rate' => '3.60', 'funding_account_id' => $this->bank])->assertOk();
        $this->dispatch($container);
        $this->getJson('/api/ops/report?warehouse_id='.$this->a)->assertJsonPath('totals.revenue', '0.00')->assertJsonPath('totals.cogs', '0.00')->assertJsonPath('totals.reconciliation_difference', '0.00');
        $this->postJson('/api/ops/containers/'.$container.'/deliver', ['idempotency_key' => $this->key(), 'date' => '2026-12-10'])->assertOk();
        $this->getJson('/api/ops/containers/'.$container)->assertJsonPath('receivable_aed', '210.00');
        $this->postJson('/api/ops/containers/'.$container.'/receipt', ['idempotency_key' => $this->key(), 'date' => '2026-12-10', 'amount' => '60.00', 'exchange_rate' => '3.40', 'funding_account_id' => $this->bank])->assertOk();
        $this->getJson('/api/ops/containers/'.$container)->assertJsonPath('receivable_aed', '0.00')->assertJsonPath('outstanding_original', '0.00');
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00')->assertJsonPath('totals.revenue', '350.00')->assertJsonPath('totals.exchange_gain', '4.00')->assertJsonPath('totals.exchange_loss', '6.00')->assertJsonPath('totals.net_profit', '-652.00');
    }

    public function test_warehouse_access_and_salary_confidentiality_are_enforced_on_backend(): void
    {
        $id = $this->postJson('/api/users', ['name' => 'Supervisor', 'email' => 'supervisor@example.test', 'password' => 'SupervisorPassword123', 'role_id' => DB::table('roles')->where('name', 'Warehouse Supervisor')->value('id'), 'all_warehouses' => false, 'warehouse_ids' => [$this->a]])->assertCreated()->json('id');
        $u = User::find($id);
        $batch = $this->finished();
        $this->actingAs($u)->getJson('/api/ops/warehouses')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/ops/warehouses/'.$this->b)->assertForbidden();
        $this->getJson('/api/ops/employees')->assertForbidden();
        $this->getJson('/api/ops/report')->assertForbidden();
        $this->getJson('/api/ops/batches/'.$batch)->assertOk()->assertJsonMissingPath('value_aed');
        $this->getJson('/api/ops/options')->assertOk()->assertJsonPath('employees', []);
        $this->postJson('/api/ops/trips', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->b, 'date' => '2026-12-01', 'driver_id' => $this->employee, 'vehicle_id' => $this->vehicle, 'allocation_basis' => 'pieces', 'pickups' => [['supplier_id' => $this->supplier, 'species_id' => $this->species, 'collected_pieces' => 1, 'collected_kg' => '1', 'purchase_basis' => 'free', 'rate' => '0']]])->assertForbidden();
    }

    public function test_monthly_wages_cannot_be_accrued_twice_and_salary_payments_do_not_repeat_expense(): void
    {
        $d = ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-01', 'employee_id' => $this->employee, 'job_type' => 'Monthly salary', 'basis' => 'monthly', 'quantity' => '1'];
        $this->postJson('/api/ops/work', $d)->assertCreated();
        $this->postJson('/api/ops/work', $d)->assertCreated();
        $this->postJson('/api/ops/work', [...$d, 'idempotency_key' => $this->key()])->assertUnprocessable();
        $this->create('employee-payments', ['warehouse_id' => $this->a, 'date' => '2026-12-02', 'employee_id' => $this->employee, 'kind' => 'wages', 'amount' => '2000.00', 'funding_account_id' => $this->bank]);
        $this->getJson('/api/ops/report?warehouse_id='.$this->a)->assertJsonPath('totals.expenses', '2000.00');
        $this->postJson('/api/ops/employee-payments', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-02', 'employee_id' => $this->employee, 'kind' => 'wages', 'amount' => '1.00', 'funding_account_id' => $this->bank])->assertUnprocessable();
    }

    public function test_generic_financial_reversal_cannot_break_inventory_postings(): void
    {
        $this->receive($this->trip());
        $j = DB::table('journal_entries')->where('source_type', 'operation_receiving')->value('id');
        $this->postJson('/api/journals/'.$j.'/reverse', ['idempotency_key' => $this->key(), 'date' => '2026-12-03', 'description' => 'Invalid inventory reversal'])->assertStatus(409);
    }

    public function test_shared_bill_allocations_match_total_and_cannot_be_posted_twice(): void
    {
        $raw = $this->receive($this->trip());
        $p = $this->create('processing', ['warehouse_id' => $this->a, 'date' => '2026-12-03', 'inputs' => [['batch_id' => $raw, 'pieces' => 100, 'weight_kg' => '200']], 'materials' => []]);
        $d = ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-03', 'bill_reference' => 'ELECTRIC-001', 'category' => 'electricity', 'description' => 'Shared electricity', 'total_amount' => '300.00', 'funding_account_id' => $this->bank, 'allocations' => [['amount' => '200.00', 'processing_id' => $p], ['amount' => '50.00']]];
        $this->postJson('/api/ops/bills', $d)->assertUnprocessable();
        $this->assertDatabaseCount('expense_bills', 0);
        $d['allocations'][1]['amount'] = '100.00';
        $this->postJson('/api/ops/bills', $d)->assertCreated();
        $this->postJson('/api/ops/bills', $d)->assertCreated();
        $this->postJson('/api/ops/bills', [...$d, 'idempotency_key' => $this->key()])->assertUnprocessable();
        $this->assertDatabaseCount('expense_bills', 1);
        $this->assertDatabaseCount('operation_costs', 2);
        $this->getJson('/api/ops/processing/'.$p)->assertJsonPath('total_cost', '1200.00');
        $this->getJson('/api/ops/report?warehouse_id='.$this->a)->assertJsonPath('totals.expenses', '100.00')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_daily_material_issues_feed_processing_and_shipment_cost_once(): void
    {
        $raw = $this->receive($this->trip());
        $m = $this->create('materials', ['name' => 'Daily salt', 'kind' => 'salt', 'unit' => 'kg', 'reorder_level' => '10']);
        $lot = $this->create('material-lots', ['warehouse_id' => $this->a, 'date' => '2026-12-02', 'material_id' => $m, 'quantity' => '100', 'unit_cost' => '2']);
        $p = $this->create('processing', ['warehouse_id' => $this->a, 'date' => '2026-12-03', 'inputs' => [['batch_id' => $raw, 'pieces' => 100, 'weight_kg' => '200']], 'materials' => []]);
        $d = ['idempotency_key' => $this->key(), 'date' => '2026-12-03', 'quantity' => '20', 'purpose' => 'Additional salting', 'processing_id' => $p];
        $this->postJson('/api/ops/material-lots/'.$lot.'/issue', $d)->assertOk();
        $this->postJson('/api/ops/material-lots/'.$lot.'/issue', $d)->assertOk();
        $this->getJson('/api/ops/processing/'.$p)->assertJsonPath('total_cost', '1040.00');
        $this->postJson('/api/ops/processing/'.$p.'/complete', ['idempotency_key' => $this->key(), 'date' => '2026-12-04', 'inspection_passed' => true, 'normal_loss_pieces' => 0, 'abnormal_loss_pieces' => 0, 'outputs' => [['location_id' => $this->locA, 'pieces' => 100, 'weight_kg' => '190']]])->assertOk();
        $batch = DB::table('processing_outputs')->where('processing_id', $p)->value('batch_id');
        $container = $this->container($this->sale(), $batch);
        $this->postJson('/api/ops/material-lots/'.$lot.'/issue', ['idempotency_key' => $this->key(), 'date' => '2026-12-05', 'quantity' => '5', 'purpose' => 'Shipment consumables', 'container_id' => $container])->assertOk();
        $this->dispatch($container);
        $this->getJson('/api/ops/containers/'.$container)->assertJsonPath('shipment_expenses', '10.00')->assertJsonPath('contribution_profit', '1950.00');
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
        $this->assertEquals(75, Operations::materialBalance($lot)->quantity);
    }

    public function test_reserved_batches_cannot_transfer_and_partial_dispatch_preserves_residual_cost(): void
    {
        $batch = $this->finished();
        $sale = $this->sale();
        $first = $this->container($sale, $batch, '1500.00', 50, '95.000');
        $this->postJson('/api/ops/transfers', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'destination_warehouse_id' => $this->b, 'location_id' => $this->locB, 'date' => '2026-12-05', 'batch_id' => $batch, 'pieces' => 60, 'weight_kg' => '114'])->assertUnprocessable();
        $second = $this->container($sale, $batch, '1500.00', 50, '95.000');
        $this->dispatch($first);
        $this->assertEquals(50, Operations::balance($batch)->pieces);
        $this->assertEquals(500, Operations::balance($batch)->value_aed);
        $this->dispatch($second);
        $this->assertEquals(0, Operations::balance($batch)->pieces);
        $this->assertEquals(0, Operations::balance($batch)->value_aed);
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_scoped_accountant_cannot_read_other_warehouse_or_unallocated_figures(): void
    {
        $batch = $this->finished();
        $this->dispatch($this->container($this->sale(), $batch));
        $u = $this->postJson('/api/users', ['name' => 'B accountant', 'email' => 'b-accountant@example.test', 'password' => 'AccountantPassword123', 'role_id' => DB::table('roles')->where('name', 'Accountant')->value('id'), 'all_warehouses' => false, 'warehouse_ids' => [$this->b]])->assertCreated()->json('id');
        $user = User::find($u);
        $this->actingAs($user)->getJson('/api/dashboard')->assertOk()->assertJsonPath('finance.revenue', '0.00')->assertJsonPath('recent', []);
        $this->getJson('/api/ops/report')->assertJsonPath('totals.revenue', '0.00')->assertJsonPath('unallocated_company_activity', []);
        $this->getJson('/api/ops/batches/'.$batch)->assertForbidden();
        $this->getJson('/api/records/journal_entries')->assertJsonPath('total', 0);
    }

    public function test_receiving_discrepancies_require_reason_and_multiple_pickups_keep_provenance(): void
    {
        $s2 = $this->master('suppliers', ['name' => 'Second source']);
        $trip = $this->create('trips', ['warehouse_id' => $this->a, 'date' => '2026-12-01', 'driver_id' => $this->employee, 'vehicle_id' => $this->vehicle, 'allocation_basis' => 'kg', 'pickups' => [['supplier_id' => $this->supplier, 'species_id' => $this->species, 'collected_pieces' => 10, 'collected_kg' => '20', 'purchase_basis' => 'fixed', 'rate' => '100.00'], ['supplier_id' => $s2, 'species_id' => $this->species, 'collected_pieces' => 5, 'collected_kg' => '10', 'purchase_basis' => 'free', 'rate' => '0']]]);
        $pickups = DB::table('collection_items')->where('trip_id', $trip)->orderBy('id')->get();
        $d = ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locA, 'items' => [['collection_item_id' => $pickups[0]->id, 'received_pieces' => 9, 'accepted_pieces' => 9, 'received_kg' => '18', 'accepted_kg' => '18'], ['collection_item_id' => $pickups[1]->id, 'received_pieces' => 5, 'accepted_pieces' => 5, 'received_kg' => '10', 'accepted_kg' => '10']]];
        $this->postJson('/api/ops/trips/'.$trip.'/receive', $d)->assertUnprocessable();
        $d['items'][0]['discrepancy_reason'] = 'One missing at unloading';
        $this->postJson('/api/ops/trips/'.$trip.'/receive', $d)->assertOk();
        $this->assertDatabaseHas('inventory_batches', ['supplier_id' => $this->supplier]);
        $this->assertDatabaseHas('inventory_batches', ['supplier_id' => $s2]);
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_completed_processing_rejects_late_costs_and_closed_period_rejects_new_stock(): void
    {
        $batch = $this->finished();
        $processing = DB::table('processing_outputs')->where('batch_id', $batch)->value('processing_id');
        $this->postJson('/api/ops/costs', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-05', 'category' => 'labour', 'description' => 'Late duplicate cost', 'amount' => '10.00', 'processing_id' => $processing])->assertUnprocessable();
        $this->postJson('/api/periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'])->assertCreated();
        $trip = $this->trip();
        $item = DB::table('collection_items')->where('trip_id', $trip)->value('id');
        $count = DB::table('stock_movements')->count();
        $this->postJson('/api/ops/trips/'.$trip.'/receive', ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locA, 'items' => [['collection_item_id' => $item, 'received_pieces' => 100, 'accepted_pieces' => 100, 'received_kg' => '200', 'accepted_kg' => '200']]])->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', $count);
    }

    public function test_transfers_balance_each_warehouse_and_do_not_leak_other_warehouse_lines(): void
    {
        $batch = $this->finished();
        $this->create('transfers', ['warehouse_id' => $this->a, 'destination_warehouse_id' => $this->b, 'location_id' => $this->locB, 'date' => '2026-12-04', 'batch_id' => $batch, 'pieces' => 20, 'weight_kg' => '38']);
        $id = $this->postJson('/api/users', ['name' => 'Scoped accountant', 'email' => 'scoped@example.test', 'password' => 'AccountantPassword123', 'role_id' => DB::table('roles')->where('name', 'Accountant')->value('id'), 'all_warehouses' => false, 'warehouse_ids' => [$this->b]])->assertCreated()->json('id');
        $this->actingAs(User::find($id));
        $rows = $this->getJson('/api/reports/trial-balance')->assertOk()->json('data');
        $debit = Decimal::sum(array_column($rows, 'debit'));
        $credit = Decimal::sum(array_column($rows, 'credit'));
        $this->assertSame($debit, $credit);
        $this->assertSame('200.00', $debit);
        $journals = $this->getJson('/api/records/journal_entries')->assertOk()->json('data');
        $this->assertCount(1, $journals);
        foreach ($journals[0]['lines'] as $line) {
            $this->assertSame($this->b, $line['warehouse_id']);
        }$this->assertCount(2, $journals[0]['lines']);
    }

    public function test_zero_value_stock_is_still_protected_by_financial_period_lock(): void
    {
        $trip = $this->trip('free', '0');
        $this->postJson('/api/periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'])->assertCreated();
        $item = DB::table('collection_items')->where('trip_id', $trip)->value('id');
        $this->postJson('/api/ops/trips/'.$trip.'/receive', ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locA, 'items' => [['collection_item_id' => $item, 'received_pieces' => 100, 'accepted_pieces' => 100, 'received_kg' => '200', 'accepted_kg' => '200']]])->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_strict_warehouse_roles_and_single_warehouse_isolation_are_enforced(): void
    {
        $managerRole = DB::table('roles')->where('name', 'Warehouse Manager')->value('id');
        $operatorRole = DB::table('roles')->where('name', 'Warehouse Operator')->value('id');
        $accountantRole = DB::table('roles')->where('name', 'Accountant')->value('id');

        // Non-Super-Admin accounts cannot be granted all_warehouses or multiple warehouses.
        $this->postJson('/api/users', ['name' => 'Bad all', 'email' => 'bad-all@example.test', 'password' => 'StrongPass1234', 'role_id' => $managerRole, 'all_warehouses' => true, 'warehouse_ids' => []])->assertUnprocessable();
        $this->postJson('/api/users', ['name' => 'Bad multi', 'email' => 'bad-multi@example.test', 'password' => 'StrongPass1234', 'role_id' => $accountantRole, 'all_warehouses' => false, 'warehouse_ids' => [$this->a, $this->b]])->assertUnprocessable();

        $empB = $this->create('employees', ['warehouse_id' => $this->b, 'name' => 'Warehouse B Driver', 'job_title' => 'Driver', 'starts_on' => '2026-12-01', 'payment_basis' => 'monthly', 'rate' => '1500.00']);
        $managerId = $this->postJson('/api/users', ['name' => 'Manager A', 'email' => 'mgr-a@example.test', 'password' => 'StrongPass1234', 'role_id' => $managerRole, 'all_warehouses' => false, 'warehouse_ids' => [$this->a]])->assertCreated()->json('id');
        $operatorId = $this->postJson('/api/users', ['name' => 'Operator B', 'email' => 'op-b@example.test', 'password' => 'StrongPass1234', 'role_id' => $operatorRole, 'all_warehouses' => false, 'warehouse_ids' => [$this->b]])->assertCreated()->json('id');

        // Cross-warehouse employee assignments are rejected even by Super Admin.
        $this->postJson('/api/ops/trips', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->b, 'date' => '2026-12-01', 'driver_id' => $this->employee, 'vehicle_id' => $this->vehicle, 'allocation_basis' => 'pieces', 'pickups' => [['supplier_id' => $this->supplier, 'species_id' => $this->species, 'collected_pieces' => 5, 'collected_kg' => '10', 'purchase_basis' => 'free', 'rate' => '0']]])->assertUnprocessable();
        $this->postJson('/api/ops/work', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->b, 'date' => '2026-12-01', 'employee_id' => $this->employee, 'job_type' => 'Loading', 'basis' => 'day', 'quantity' => '1', 'rate' => '100.00'])->assertUnprocessable();
        $this->postJson('/api/ops/attendance', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->b, 'date' => '2026-12-01', 'employee_id' => $this->employee, 'hours' => '8'])->assertUnprocessable();
        $this->postJson('/api/ops/employee-payments', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->b, 'date' => '2026-12-01', 'employee_id' => $this->employee, 'kind' => 'advance', 'amount' => '50.00', 'funding_account_id' => $this->bank])->assertUnprocessable();

        $tripA = $this->trip();
        $tripB = $this->create('trips', ['warehouse_id' => $this->b, 'date' => '2026-12-01', 'driver_id' => $empB, 'vehicle_id' => $this->vehicle, 'allocation_basis' => 'pieces', 'pickups' => [['supplier_id' => $this->supplier, 'species_id' => $this->species, 'collected_pieces' => 10, 'collected_kg' => '20', 'purchase_basis' => 'free', 'rate' => '0']]]);

        // Super Admin gets combined report & multi-warehouse dashboard queue.
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('can_view_combined', true);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonCount(2, 'queue.trips_to_receive');
        $this->getJson('/api/dashboard?warehouse_id='.$this->a)->assertOk()->assertJsonCount(1, 'queue.trips_to_receive');

        // Warehouse Operator in Warehouse B: can log trips in B, blocked from approvals/HR/finance/Warehouse A.
        $this->actingAs(User::find($operatorId));
        $this->getJson('/api/bootstrap')->assertOk()->assertJsonPath('is_super_admin', false);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonCount(1, 'queue.trips_to_receive')->assertJsonPath('queue.trips_to_receive.0.id', $tripB);
        $this->getJson('/api/dashboard?warehouse_id='.$this->a)->assertForbidden();
        $this->postJson('/api/ops/trips/'.$tripB.'/receive', ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locB, 'items' => []])->assertForbidden();
        $this->getJson('/api/ops/employees')->assertForbidden();
        $this->getJson('/api/ops/report')->assertForbidden();

        // Warehouse Manager in Warehouse A: can manage HR/attendance & approve receiving in A, blocked from B, finance, and combined reports.
        $this->actingAs(User::find($managerId));
        $this->getJson('/api/dashboard')->assertOk()->assertJsonCount(1, 'queue.trips_to_receive')->assertJsonPath('queue.trips_to_receive.0.id', $tripA);
        $this->getJson('/api/ops/employees')->assertOk()->assertJsonPath('total', 1);
        $this->postJson('/api/ops/attendance', ['idempotency_key' => $this->key(), 'warehouse_id' => $this->a, 'date' => '2026-12-02', 'employee_id' => $this->employee, 'hours' => '8'])->assertCreated();
        $this->getJson('/api/ops/employees/'.$empB.'/statement')->assertForbidden();
        $this->getJson('/api/ops/report')->assertForbidden();
        $this->patchJson('/api/settings', ['name' => 'Nope', 'address' => 'Nope', 'vat_registered' => false, 'financial_year_month' => 1])->assertForbidden();
    }

    public function test_tier_two_bulk_attendance_bulk_work_and_multi_batch_labels_enforce_warehouse_isolation(): void
    {
        $empA2 = $this->create('employees', ['warehouse_id' => $this->a, 'name' => 'Worker A2', 'job_title' => 'Salter', 'starts_on' => '2026-12-01', 'payment_basis' => 'piece', 'rate' => '1.50']);
        $empB = $this->create('employees', ['warehouse_id' => $this->b, 'name' => 'Worker B', 'job_title' => 'Salter', 'starts_on' => '2026-12-01', 'payment_basis' => 'piece', 'rate' => '2.00']);

        // Bulk attendance in Warehouse A succeeds atomically and updates idempotently.
        $attPayload = [
            'idempotency_key' => $this->key(),
            'warehouse_id' => $this->a,
            'date' => '2026-12-03',
            'entries' => [
                ['employee_id' => $this->employee, 'hours' => '8.00', 'notes' => 'Morning shift'],
                ['employee_id' => $empA2, 'hours' => '7.50'],
            ],
        ];
        $this->postJson('/api/ops/attendance/bulk', $attPayload)->assertCreated()->assertJsonPath('count', 2);
        $this->postJson('/api/ops/attendance/bulk', $attPayload)->assertCreated()->assertJsonPath('count', 2);
        $this->assertDatabaseCount('employee_attendance', 2);

        // Cross-warehouse employee in bulk attendance fails atomically.
        $this->postJson('/api/ops/attendance/bulk', [
            'idempotency_key' => $this->key(),
            'warehouse_id' => $this->a,
            'date' => '2026-12-04',
            'entries' => [
                ['employee_id' => $this->employee, 'hours' => '8'],
                ['employee_id' => $empB, 'hours' => '8'],
            ],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('employee_attendance', 2);

        // Bulk work accrues multiple employees in one atomic request with distinct balanced journals.
        $workPayload = [
            'idempotency_key' => $this->key(),
            'warehouse_id' => $this->a,
            'date' => '2026-12-03',
            'job_type' => 'Salting',
            'basis' => 'piece',
            'entries' => [
                ['employee_id' => $this->employee, 'quantity' => '10', 'rate' => '2.00'],
                ['employee_id' => $empA2, 'quantity' => '20'],
            ],
        ];
        $this->postJson('/api/ops/work/bulk', $workPayload)->assertCreated()->assertJsonPath('count', 2);
        $this->postJson('/api/ops/work/bulk', $workPayload)->assertCreated()->assertJsonPath('count', 2);
        $this->assertDatabaseCount('work_entries', 2);
        $this->assertEquals('20.00', (new Operations($this->owner))->employeeBalance($this->employee, $this->a)['accrued']);
        $this->assertEquals('30.00', (new Operations($this->owner))->employeeBalance($empA2, $this->a)['accrued']);

        // Cross-warehouse employee in bulk work rolls back the entire batch.
        $this->postJson('/api/ops/work/bulk', [
            'idempotency_key' => $this->key(),
            'warehouse_id' => $this->a,
            'date' => '2026-12-03',
            'job_type' => 'Salting',
            'basis' => 'piece',
            'entries' => [
                ['employee_id' => $this->employee, 'quantity' => '5', 'rate' => '1.00'],
                ['employee_id' => $empB, 'quantity' => '5', 'rate' => '1.00'],
            ],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('work_entries', 2);

        // Multi-batch QR label print sheet enforces warehouse isolation.
        $batchA = $this->receive($this->trip());
        $tripB = $this->create('trips', ['warehouse_id' => $this->b, 'date' => '2026-12-01', 'driver_id' => $empB, 'vehicle_id' => $this->vehicle, 'allocation_basis' => 'pieces', 'pickups' => [['supplier_id' => $this->supplier, 'species_id' => $this->species, 'collected_pieces' => 5, 'collected_kg' => '10', 'purchase_basis' => 'free', 'rate' => '0']]]);
        $itemB = DB::table('collection_items')->where('trip_id', $tripB)->value('id');
        $this->postJson('/api/ops/trips/'.$tripB.'/receive', ['idempotency_key' => $this->key(), 'date' => '2026-12-02', 'location_id' => $this->locB, 'items' => [['collection_item_id' => $itemB, 'received_pieces' => 5, 'accepted_pieces' => 5, 'received_kg' => '10', 'accepted_kg' => '10']]])->assertOk();
        $batchB = DB::table('inventory_batches')->where('warehouse_id', $this->b)->value('id');

        $this->get('/api/batch-labels?ids='.$batchA.','.$batchB)->assertOk()->assertSee('HIDES:BATCH:'.$batchA)->assertSee('HIDES:BATCH:'.$batchB);

        $mgrRole = DB::table('roles')->where('name', 'Warehouse Manager')->value('id');
        $mgrA = User::find($this->postJson('/api/users', ['name' => 'Mgr A', 'email' => 'mgra-labels@example.test', 'password' => 'StrongPass1234', 'role_id' => $mgrRole, 'all_warehouses' => false, 'warehouse_ids' => [$this->a]])->assertCreated()->json('id'));
        $this->actingAs($mgrA)->get('/api/batch-labels?ids='.$batchA)->assertOk()->assertSee('HIDES:BATCH:'.$batchA);
        $this->get('/api/batch-labels?ids='.$batchA.','.$batchB)->assertForbidden();
    }

    public function test_operations_index_preloads_batches_without_n_plus_one_queries(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->receive($this->trip());
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->getJson('/api/ops/batches')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $res->assertJsonCount(6, 'data')
            ->assertJsonPath('data.0.warehouse', 'Warehouse A')
            ->assertJsonPath('data.0.species', 'Cow')
            ->assertJsonPath('data.0.location', 'Area A')
            ->assertJsonPath('data.0.available_pieces', 100);
        $this->assertLessThanOrEqual(20, $queries, 'Expected preloaded batch index queries to stay bounded.');
    }
}
