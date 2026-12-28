<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DailyAccountsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $warehouse;

    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::create(['name' => 'Owner', 'email' => 'simple@example.test', 'password' => 'SimplePassword123', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
        $this->actingAs($this->owner)->postJson('/api/onboarding', ['name' => 'Simple business', 'address' => 'Test', 'warehouse_name' => 'A', 'warehouse_address' => 'Test', 'financial_year_month' => 1, 'vat_registered' => false])->assertCreated();
        $this->owner->refresh();
        $this->warehouse = DB::table('warehouses')->value('id');
        $this->bank = DB::table('accounts')->where('system_key', 'bank')->value('id');
    }

    private function payload(array $data = []): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'warehouse_id' => $this->warehouse, 'date' => '2026-12-08', ...$data];
    }

    private function receive(string $qty = '10', string $cost = '100.00'): void
    {
        $this->postJson('/api/simple/stock', $this->payload(['name' => 'Cow skins', 'unit' => 'piece', 'quantity' => $qty, 'total_cost' => $cost, 'funding_account_id' => $this->bank]))->assertCreated();
    }

    private function employee(): int
    {
        return $this->postJson('/api/ops/employees', $this->payload(['name' => 'Worker', 'job_title' => 'Staff', 'starts_on' => '2026-12-01', 'payment_basis' => 'monthly', 'rate' => '100.00']))->assertCreated()->json('id');
    }

    private function party(string $type): int
    {
        return $this->postJson('/api/records/'.$type, ['name' => 'Test partner', 'reference' => 'PARTNER', 'active' => true])->assertCreated()->json('id');
    }

    private function delivery(string $quantity = '4', string $sale = '80.00', bool $paid = true, ?int $customer = null): int
    {
        return $this->postJson('/api/simple/deliveries', $this->payload(['stock_key' => 'material:'.DB::table('material_items')->value('id'), 'quantity' => $quantity, 'destination' => 'Pakistan', 'sale_amount' => $sale, 'paid' => $paid, 'funding_account_id' => $this->bank, 'customer_id' => $customer]))->assertCreated()->json('id');
    }

    public function test_credit_purchase_matches_supplier_and_supports_partial_settlement(): void
    {
        $supplier = $this->party('suppliers');
        $payload = $this->payload(['name' => 'Skins', 'unit' => 'kg', 'quantity' => '10.500', 'total_cost' => '100.00', 'supplier_id' => $supplier, 'invoice_reference' => 'INV-1', 'due_on' => '2026-12-20']);
        $this->postJson('/api/simple/stock', $payload)->assertCreated();
        $p = DB::table('simple_purchases')->first();
        $this->getJson('/api/simple/purchases')->assertOk()->assertJsonPath('data.0.amount_due', '100.00');
        $payment = $this->payload(['amount' => '40.00', 'funding_account_id' => $this->bank]);
        $this->postJson('/api/simple/purchases/'.$p->id.'/payment', $payment)->assertCreated();
        $this->postJson('/api/simple/purchases/'.$p->id.'/payment', $payment)->assertCreated();
        $this->getJson('/api/simple/purchases')->assertJsonPath('data.0.amount_due', '60.00');
        $this->postJson('/api/simple/purchases/'.$p->id.'/payment', $this->payload(['amount' => '61.00', 'funding_account_id' => $this->bank]))->assertUnprocessable();
        $this->postJson('/api/simple/stock', [...$payload, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('supplier_payments', 1);
    }

    public function test_partial_returns_then_cancellation_restore_stock_sales_and_cash_once(): void
    {
        $this->receive();
        $customer = $this->party('customers');
        $id = $this->delivery(customer: $customer);
        $return = $this->payload(['quantity' => '1', 'reason' => 'Customer returned one skin', 'funding_account_id' => $this->bank]);
        $this->postJson('/api/simple/deliveries/'.$id.'/return', $return)->assertCreated();
        $this->postJson('/api/simple/deliveries/'.$id.'/return', $return)->assertCreated();
        $this->getJson('/api/simple/stock')->assertJsonPath('data.0.available', '7.000')->assertJsonPath('data.0.received', '10.000')->assertJsonPath('data.0.delivered', '3.000');
        $this->getJson('/api/simple/summary')->assertJsonPath('finance.income', '60.00')->assertJsonPath('finance.stock_cost', '30.00');
        $this->getJson('/api/simple/deliveries')->assertJsonPath('data.0.customer', 'Test partner')->assertJsonPath('data.0.amount_due', '0.00');
        $cancel = $this->payload(['cancel' => true, 'reason' => 'Cancel remaining delivery', 'funding_account_id' => $this->bank]);
        $this->postJson('/api/simple/deliveries/'.$id.'/return', $cancel)->assertCreated();
        $this->getJson('/api/simple/stock')->assertJsonPath('data.0.available', '10.000')->assertJsonPath('data.0.delivered', '0.000');
        $this->getJson('/api/simple/summary')->assertJsonPath('finance.income', '0.00')->assertJsonPath('finance.stock_cost', '0.00');
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
        $this->postJson('/api/simple/deliveries/'.$id.'/payment', $this->payload(['amount' => '1.00', 'funding_account_id' => $this->bank]))->assertUnprocessable();
    }

    public function test_unpaid_return_reduces_customer_due_and_requires_no_refund(): void
    {
        $this->receive();
        $id = $this->delivery(paid: false);
        $this->postJson('/api/simple/deliveries/'.$id.'/return', $this->payload(['quantity' => '2', 'reason' => 'Half shipment returned']))->assertCreated();
        $this->getJson('/api/simple/deliveries')->assertJsonPath('data.0.amount_due', '40.00');
        $this->postJson('/api/simple/deliveries/'.$id.'/payment', $this->payload(['amount' => '41.00', 'funding_account_id' => $this->bank]))->assertUnprocessable();
    }

    public function test_correction_reverses_unmoved_purchase_and_blocks_used_purchase(): void
    {
        $this->receive();
        $purchase = DB::table('simple_purchases')->value('id');
        $this->delivery();
        $this->postJson('/api/simple/corrections/purchase/'.$purchase, $this->payload(['reason' => 'Wrong purchase record']))->assertUnprocessable();
        $this->postJson('/api/simple/stock', $this->payload(['name' => 'Salt', 'unit' => 'kg', 'quantity' => '5.000', 'total_cost' => '25.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $p = DB::table('simple_purchases')->orderByDesc('id')->first();
        $this->postJson('/api/simple/corrections/purchase/'.$p->id, $this->payload(['reason' => 'Incorrect receipt entry']))->assertCreated();
        $this->getJson('/api/simple/purchases')->assertJsonPath('data.0.cancelled', true);
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_salary_corrections_preserve_originals_and_allow_correct_salary_reentry(): void
    {
        $employee = $this->employee();
        $this->postJson('/api/simple/salaries', $this->payload(['employee_id' => $employee, 'kind' => 'salary', 'salary_amount' => '100.00', 'paid_amount' => '50.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $work = DB::table('work_entries')->value('id');
        $payment = DB::table('employee_payments')->value('id');
        $this->postJson('/api/simple/corrections/work/'.$work, $this->payload(['reason' => 'Wrong monthly amount']))->assertUnprocessable();
        $this->postJson('/api/simple/corrections/employee-payment/'.$payment, $this->payload(['reason' => 'Payment was entered incorrectly']))->assertCreated();
        $this->postJson('/api/simple/corrections/work/'.$work, $this->payload(['reason' => 'Wrong monthly amount']))->assertCreated();
        $this->getJson('/api/simple/salaries')->assertJsonPath('data.0.payable', '0.00')->assertJsonPath('data.0.paid', '0.00');
        $this->getJson('/api/simple/summary')->assertJsonPath('finance.expenses', '0.00');
        $this->postJson('/api/simple/salaries', $this->payload(['employee_id' => $employee, 'kind' => 'salary', 'salary_amount' => '120.00', 'paid_amount' => '0.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->getJson('/api/simple/salaries')->assertJsonPath('data.0.payable', '120.00');
        $this->assertDatabaseCount('work_entries', 2);
        $this->getJson('/api/simple/employees/'.$employee.'/history')->assertOk();
    }

    public function test_stock_usage_transfer_count_and_loss_keep_inventory_reconciled(): void
    {
        $this->receive();
        $key = 'material:'.DB::table('material_items')->value('id');
        $base = ['stock_key' => $key, 'total_cost' => '0.00', 'reason' => 'Daily warehouse stock action'];
        $this->postJson('/api/simple/stock-actions', $this->payload([...$base, 'kind' => 'usage', 'quantity' => '2']))->assertCreated();
        $warehouse = $this->postJson('/api/ops/warehouses', $this->payload(['name' => 'B', 'address' => 'Test']))->assertCreated()->json('id');
        $this->postJson('/api/simple/stock-actions', $this->payload([...$base, 'kind' => 'transfer', 'quantity' => '3', 'destination_warehouse_id' => $warehouse]))->assertCreated();
        $this->getJson('/api/simple/stock?warehouse_id='.$this->warehouse)->assertJsonPath('data.0.available', '5.000');
        $this->getJson('/api/simple/stock?warehouse_id='.$warehouse)->assertJsonPath('data.0.available', '3.000');
        $this->postJson('/api/simple/stock-actions', $this->payload([...$base, 'kind' => 'count', 'quantity' => '6', 'total_cost' => '10.00']))->assertCreated();
        $this->postJson('/api/simple/stock-actions', $this->payload([...$base, 'kind' => 'loss', 'quantity' => '1']))->assertCreated();
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_cashbook_matching_date_reports_and_exports_are_scoped(): void
    {
        $this->receive();
        $id = $this->postJson('/api/simple/expenses', $this->payload(['category' => 'Power', 'description' => 'Electricity', 'amount' => '25.00', 'funding_account_id' => $this->bank]))->assertCreated()->json('id');
        $this->getJson('/api/simple/expenses?from=2026-12-09&to=2026-12-10')->assertJsonCount(0, 'data');
        $cash = $this->getJson('/api/simple/cashbook')->assertOk()->json();
        $line = $cash['data'][0];
        $this->postJson('/api/simple/cashbook/'.$line['id'].'/match', $this->payload(['reference' => 'Statement 1', 'amount' => '25.00']))->assertCreated();
        $this->getJson('/api/simple/cashbook')->assertJsonPath('data.0.statement_reference', 'Statement 1');
        $this->postJson('/api/simple/corrections/expense/'.$id, $this->payload(['reason' => 'Duplicate expense entry']))->assertCreated();
        $this->getJson('/api/simple/expenses')->assertJsonPath('data.0.cancelled', true);
        $this->getJson('/api/simple/export/stock/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson('/api/simple/export/stock/xlsx')->assertOk();
        $this->getJson('/api/simple/export/expenses/pdf')->assertOk();
        $this->getJson('/api/simple/history')->assertOk();
        $this->getJson('/api/simple/summary?from=2026-12-09&to=2026-12-08')->assertUnprocessable();
    }

    public function test_payment_corrections_restore_supplier_and_customer_balances(): void
    {
        $supplier = $this->party('suppliers');
        $this->postJson('/api/simple/stock', $this->payload(['name' => 'Credit stock', 'unit' => 'piece', 'quantity' => '10', 'total_cost' => '100.00', 'supplier_id' => $supplier, 'invoice_reference' => 'CREDIT-1']))->assertCreated();
        $purchase = DB::table('simple_purchases')->value('id');
        $this->postJson('/api/simple/purchases/'.$purchase.'/payment', $this->payload(['amount' => '40.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $payment = DB::table('supplier_payments')->value('id');
        $this->postJson('/api/simple/corrections/supplier-payment/'.$payment, $this->payload(['reason' => 'Supplier payment entered twice']))->assertCreated();
        $this->getJson('/api/simple/purchases')->assertJsonPath('data.0.amount_due', '100.00');
        $customer = $this->party('customers');
        $delivery = $this->delivery(customer: $customer);
        $receipt = DB::table('simple_delivery_receipts')->value('id');
        $this->postJson('/api/simple/corrections/receipt/'.$receipt, $this->payload(['reason' => 'Wrong customer payment record']))->assertCreated();
        $this->getJson('/api/simple/customer-balances')->assertJsonPath('data.0.amount_due', '80.00');
        $this->getJson('/api/simple/payments/delivery/'.$delivery)->assertJsonPath('data.0.cancelled', true);
        $pdf = $this->getJson('/api/simple/export/invoice/pdf?id='.$delivery)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringContainsString('(UNPAID)', $pdf);
        $this->assertStringContainsString('(80.00)', $pdf);
        $this->assertStringContainsString('Balance due', $pdf);
        $this->getJson('/api/simple/export/customer-balances/xlsx')->assertOk();
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_closed_period_and_foreign_warehouse_corrections_are_rejected(): void
    {
        $this->receive();
        $delivery = $this->delivery();
        $operator = User::create(['name' => 'Operator', 'email' => 'restricted@example.test', 'password' => 'SimplePassword123', 'company_id' => $this->owner->company_id, 'role_id' => DB::table('roles')->where('name', 'Warehouse Operator')->value('id')]);
        DB::table('user_warehouses')->insert(['user_id' => $operator->id, 'warehouse_id' => $this->warehouse]);
        $this->actingAs($operator)->postJson('/api/simple/deliveries/'.$delivery.'/return', $this->payload(['quantity' => '1', 'reason' => 'Not authorised return']))->assertForbidden();
        $this->postJson('/api/simple/stock-actions', $this->payload(['stock_key' => 'material:'.DB::table('material_items')->value('id'), 'kind' => 'loss', 'quantity' => '1', 'total_cost' => '0.00', 'reason' => 'Unauthorised stock writeoff']))->assertForbidden();
        $this->getJson('/api/simple/cashbook')->assertForbidden();
        $this->getJson('/api/simple/export/invoice/pdf?id='.$delivery)->assertForbidden();
        $role = DB::table('roles')->insertGetId(['name' => 'Scoped reviewer', 'company_id' => $this->owner->company_id]);
        foreach (DB::table('permissions')->whereIn('name', ['finance.view', 'finance.reverse', 'operations.manage', 'operations.view'])->pluck('id') as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        $this->actingAs($this->owner);
        $other = $this->postJson('/api/ops/warehouses', $this->payload(['name' => 'Restricted B', 'address' => 'Test']))->assertCreated()->json('id');
        $operator->update(['role_id' => $role]);
        DB::table('user_warehouses')->where('user_id', $operator->id)->update(['warehouse_id' => $other]);
        $this->actingAs($operator->fresh())->postJson('/api/simple/deliveries/'.$delivery.'/return', $this->payload(['quantity' => '1', 'reason' => 'Foreign warehouse return', 'funding_account_id' => $this->bank]))->assertForbidden();
        $this->getJson('/api/simple/cashbook?warehouse_id='.$this->warehouse)->assertForbidden();
        $this->actingAs($this->owner);
        DB::table('financial_periods')->insert(['company_id' => $this->owner->company_id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'locked' => true, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/simple/deliveries/'.$delivery.'/return', $this->payload(['quantity' => '1', 'reason' => 'Period locked return', 'funding_account_id' => $this->bank]))->assertUnprocessable();
        $this->getJson('/api/simple/stock')->assertJsonPath('data.0.available', '6.000');
    }

    public function test_statement_match_can_be_undone_and_closing_balance_compared(): void
    {
        $this->receive();
        $line = $this->getJson('/api/simple/cashbook')->json('data.0.id');
        $payload = $this->payload(['reference' => 'BANK-1', 'amount' => '100.00']);
        $this->postJson('/api/simple/cashbook/'.$line.'/match', $payload)->assertCreated();
        $this->postJson('/api/simple/cashbook/'.$line.'/unmatch', $this->payload(['reason' => 'Incorrect statement reference']))->assertCreated();
        $this->getJson('/api/simple/cashbook')->assertJsonPath('data.0.statement_reference', null);
        $this->postJson('/api/simple/cashbook/'.$line.'/match', [...$payload, 'idempotency_key' => (string) Str::uuid()])->assertCreated();
        $this->postJson('/api/simple/statement-check', $this->payload(['account_id' => $this->bank, 'reference' => 'CLOSING-1', 'statement_balance' => '-100.00']))->assertCreated()->assertJsonPath('difference', '0.00');
        $this->postJson('/api/simple/statement-check', $this->payload(['account_id' => $this->bank, 'reference' => 'CLOSING-2', 'statement_balance' => '-99.00']))->assertCreated()->assertJsonPath('difference', '1.00');
    }

    public function test_small_fractional_returns_preserve_last_cent_and_block_overreturns(): void
    {
        $this->postJson('/api/simple/stock', $this->payload(['name' => 'Skins weight', 'unit' => 'kg', 'quantity' => '1.500', 'total_cost' => '0.05', 'funding_account_id' => $this->bank]))->assertCreated();
        $delivery = $this->delivery('1.500', '0.05', true);
        foreach (['0.500', '1.000'] as $q) {
            $this->postJson('/api/simple/deliveries/'.$delivery.'/return', $this->payload(['quantity' => $q, 'reason' => 'Returned measured stock', 'funding_account_id' => $this->bank]))->assertCreated();
        }
        $this->getJson('/api/simple/summary')->assertJsonPath('finance.income', '0.00')->assertJsonPath('finance.stock_cost', '0.00');
        $this->getJson('/api/simple/stock')->assertJsonPath('data.0.available', '1.500')->assertJsonPath('data.0.value_aed', '0.05');
        $this->postJson('/api/simple/deliveries/'.$delivery.'/return', $this->payload(['quantity' => '0.001', 'reason' => 'Excess returned stock', 'funding_account_id' => $this->bank]))->assertUnprocessable();
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_salary_statement_export_and_period_profit_filters(): void
    {
        $employee = $this->employee();
        $this->postJson('/api/simple/salaries', $this->payload(['employee_id' => $employee, 'kind' => 'salary', 'salary_amount' => '100.00', 'paid_amount' => '0.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->getJson('/api/simple/export/salary/pdf?id='.$employee.'&from=2026-12-01&to=2026-12-31')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson('/api/simple/export/salary/xlsx?id='.$employee)->assertOk();
        $this->getJson('/api/simple/summary?from=2027-01-01&to=2027-01-31')->assertJsonPath('finance.expenses', '0.00')->assertJsonPath('salary_due', '100.00');
        $this->getJson('/api/simple/employees/'.$employee.'/history?from=2027-01-01&to=2027-01-31')->assertJsonCount(0, 'data');
    }

    public function test_earnings_in_prepared_payroll_cannot_be_cancelled_until_run_is_cancelled(): void
    {
        $employee = $this->employee();
        $this->postJson('/api/simple/salaries', $this->payload(['employee_id' => $employee, 'kind' => 'salary', 'salary_amount' => '100.00', 'paid_amount' => '0.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $work = DB::table('work_entries')->value('id');
        $run = $this->postJson('/api/controls/payroll', $this->payload(['period_from' => '2026-12-01', 'period_to' => '2026-12-08', 'lines' => [['employee_id' => $employee, 'work_entry_ids' => [$work], 'deductions' => '0.00']]]))->assertCreated()->json('id');
        $this->postJson('/api/simple/corrections/work/'.$work, $this->payload(['reason' => 'Incorrect amount in payroll']))->assertUnprocessable();
        $this->postJson('/api/controls/payroll/'.$run.'/cancel', $this->payload(['reason' => 'Cancel draft payroll for correction']))->assertOk();
        $this->postJson('/api/simple/corrections/work/'.$work, $this->payload(['reason' => 'Incorrect amount in payroll']))->assertCreated();
        $this->getJson('/api/simple/salaries')->assertJsonPath('data.0.payable', '0.00');
    }

    public function test_supply_usage_appears_in_expenses_and_reconciles_without_double_counting(): void
    {
        $this->postJson('/api/simple/supplies', $this->payload([
            'kind' => 'salt',
            'name' => 'Industrial area 2',
            'unit' => 'kg',
            'quantity' => '5000',
            'total_cost' => '25000.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        $supplyKey = $this->getJson('/api/simple/supplies')->assertOk()->json('data.0.key');
        $this->getJson('/api/simple/expenses')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/simple/summary')->assertOk()->assertJsonPath('finance.expenses', '0.00')->assertJsonPath('expense_total', '0.00');

        $this->postJson('/api/simple/stock-actions', $this->payload([
            'stock_key' => $supplyKey,
            'kind' => 'usage',
            'quantity' => '5',
            'total_cost' => '0.00',
            'reason' => 'Treated raw goat skins',
        ]))->assertCreated();

        $this->getJson('/api/simple/supplies')
            ->assertOk()
            ->assertJsonPath('data.0.used', '5.000')
            ->assertJsonPath('data.0.available', '4995.000')
            ->assertJsonPath('data.0.value_aed', '24975.00');

        $this->getJson('/api/simple/expenses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source', 'supply-usage')
            ->assertJsonPath('data.0.category', 'Salt')
            ->assertJsonPath('data.0.amount', '25.00')
            ->assertJsonPath('data.0.amount_due', '0.00')
            ->assertJsonPath('data.0.payment_account', 'Supplies inventory')
            ->assertJsonPath('data.0.description', 'Used 5 kg Industrial area 2 · Treated raw goat skins');

        $summary = $this->getJson('/api/simple/summary')
            ->assertOk()
            ->assertJsonPath('finance.expenses', '25.00')
            ->assertJsonPath('expense_total', '25.00')
            ->json();

        $saltBucket = collect($summary['expense_breakdown'])->firstWhere('category', 'Salt');
        $this->assertSame(1, $saltBucket['count']);
        $this->assertSame('25.00', $saltBucket['amount']);
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_stock_collections_filter_by_date_slaughterhouse_and_export(): void
    {
        $rak = $this->postJson('/api/records/suppliers', ['name' => 'RAK Slaughterhouse', 'type' => 'slaughterhouse', 'active' => true])->assertCreated()->json('id');
        $dubai = $this->postJson('/api/records/suppliers', ['name' => 'Dubai Slaughterhouse', 'type' => 'slaughterhouse', 'active' => true])->assertCreated()->json('id');

        $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-12-05',
            'supplier_id' => $rak,
            'invoice_reference' => 'RAK-001',
            'funding_account_id' => $this->bank,
            'items' => [
                ['name' => 'Goat', 'quantity' => '20', 'unit_price' => '10.00'],
                ['name' => 'Cow', 'quantity' => '5', 'unit_price' => '7.00'],
            ],
        ]))->assertCreated();

        $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-12-12',
            'supplier_id' => $dubai,
            'invoice_reference' => 'DXB-001',
            'funding_account_id' => $this->bank,
            'items' => [
                ['name' => 'Goat', 'quantity' => '10', 'unit_price' => '12.00'],
            ],
        ]))->assertCreated();

        $this->postJson('/api/simple/stock', $this->payload([
            'date' => '2026-12-15',
            'name' => 'Sheep',
            'unit' => 'piece',
            'quantity' => '4',
            'total_cost' => '12.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        // Supplies must never appear in skin collections.
        $this->postJson('/api/simple/supplies', $this->payload([
            'date' => '2026-12-15',
            'kind' => 'salt',
            'name' => 'Salt',
            'unit' => 'kg',
            'quantity' => '100',
            'total_cost' => '500.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        $all = $this->getJson('/api/simple/collections')->assertOk()->json();
        $this->assertCount(3, $all['data']);
        $this->assertTrue($all['has_unassigned']);
        $this->assertSame('39.000', $all['totals']['pieces']);
        $this->assertSame('367.00', $all['totals']['amount']);

        $rakOnly = $this->getJson('/api/simple/collections?supplier_id='.$rak)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.date', '2026-12-05')
            ->assertJsonPath('data.0.supplier', 'RAK Slaughterhouse')
            ->assertJsonPath('data.0.invoice_reference', 'RAK-001')
            ->assertJsonPath('totals.pieces', '25.000')
            ->assertJsonPath('totals.amount', '235.00')
            ->json();
        $rakGoat = collect($rakOnly['totals']['by_category'])->firstWhere('name', 'Goat');
        $this->assertSame('20.000', $rakGoat['pieces_in']);
        $this->assertSame('200.00', $rakGoat['purchase_total']);

        $this->getJson('/api/simple/collections?from=2026-12-10&to=2026-12-13')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.supplier', 'Dubai Slaughterhouse')
            ->assertJsonPath('totals.pieces', '10.000');

        $this->getJson('/api/simple/collections?supplier_id=unassigned')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.supplier', 'Direct / Unassigned')
            ->assertJsonPath('totals.pieces', '4.000');

        $this->getJson('/api/simple/collections?supplier_id='.$rak.'&category=Goat')
            ->assertOk()
            ->assertJsonPath('totals.pieces', '20.000')
            ->assertJsonPath('totals.amount', '200.00');

        $this->get('/api/simple/export/collections/pdf?supplier_id='.$rak)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/simple/export/collections/xlsx?supplier_id='.$rak)->assertOk();
    }

    public function test_company_assets_lifecycle_accounting_and_exports(): void
    {
        $paidId = $this->postJson('/api/simple/assets', $this->payload([
            'date' => '2026-12-10',
            'name' => 'Toyota Hilux Pickup',
            'category' => 'Vehicles',
            'quantity' => 1,
            'purchase_cost' => '45000.00',
            'acquisition_mode' => 'paid',
            'funding_account_id' => $this->bank,
            'serial_number' => 'RAK-55412',
            'vendor' => 'Al Futtaim',
        ]))->assertCreated()->json('id');

        $creditId = $this->postJson('/api/simple/assets', $this->payload([
            'date' => '2026-12-12',
            'name' => 'Cold Storage Unit',
            'category' => 'Cold Storage & Processing',
            'quantity' => 1,
            'purchase_cost' => '12000.00',
            'acquisition_mode' => 'credit',
            'vendor' => 'CoolTech UAE',
        ]))->assertCreated()->json('id');

        $existingId = $this->postJson('/api/simple/assets', $this->payload([
            'date' => '2026-12-14',
            'name' => 'Industrial Scales',
            'category' => 'Machinery & Equipment',
            'quantity' => 2,
            'purchase_cost' => '3000.00',
            'acquisition_mode' => 'existing',
        ]))->assertCreated()->json('id');

        // Assets must sit on the balance sheet (Equipment 1500), never inflate operating expenses.
        $this->getJson('/api/simple/summary')
            ->assertOk()
            ->assertJsonPath('finance.expenses', '0.00')
            ->assertJsonPath('expense_total', '0.00');

        $this->getJson('/api/simple/assets')
            ->assertOk()
            ->assertJsonPath('summary.count', 3)
            ->assertJsonPath('summary.units', 4)
            ->assertJsonPath('summary.total_cost', '60000.00')
            ->assertJsonPath('summary.total_value', '60000.00')
            ->assertJsonPath('summary.total_due', '12000.00');

        // Settle part of the credit asset.
        $this->postJson('/api/simple/assets/'.$creditId.'/payment', $this->payload([
            'date' => '2026-12-15',
            'amount' => '5000.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        $this->getJson('/api/simple/assets')
            ->assertOk()
            ->assertJsonPath('summary.total_due', '7000.00');

        // Update valuation and status on the paid vehicle.
        $this->patchJson('/api/simple/assets/'.$paidId, [
            'name' => 'Toyota Hilux Pickup',
            'category' => 'Vehicles',
            'warehouse_id' => $this->warehouse,
            'quantity' => 1,
            'current_value' => '42000.00',
            'status' => 'maintenance',
            'serial_number' => 'RAK-55412',
            'location' => 'Service Bay',
        ])->assertOk();

        // Reverse/cancel the existing asset.
        $this->postJson('/api/simple/assets/'.$existingId.'/cancel', $this->payload([
            'date' => '2026-12-16',
            'reason' => 'Duplicate opening asset entry',
        ]))->assertCreated();

        $this->getJson('/api/simple/assets')
            ->assertOk()
            ->assertJsonPath('summary.count', 2)
            ->assertJsonPath('summary.total_cost', '57000.00')
            ->assertJsonPath('summary.total_value', '54000.00');

        $this->get('/api/simple/export/assets/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/simple/export/assets/xlsx')->assertOk();
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_financial_statements_reconcile_across_income_balance_sheet_and_cash_flow(): void
    {
        // 1. Owner capital contribution (+100,000 Bank -> Financing)
        $this->postJson('/api/capital', [
            'idempotency_key' => (string) Str::uuid(),
            'date' => '2026-12-02',
            'kind' => 'contribution',
            'amount' => '100000.00',
            'funding_account_id' => $this->bank,
            'description' => 'Owner capital injection',
        ])->assertCreated();

        // 2. Company asset purchase (-20,000 Bank -> Investing & Fixed Assets)
        $this->postJson('/api/simple/assets', $this->payload([
            'date' => '2026-12-03',
            'name' => 'Delivery Van',
            'category' => 'Vehicles',
            'quantity' => 1,
            'purchase_cost' => '20000.00',
            'acquisition_mode' => 'paid',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        // 3. Stock purchase (-1,000 Bank -> Operating)
        $this->postJson('/api/simple/stock', $this->payload([
            'date' => '2026-12-04',
            'name' => 'Goat',
            'unit' => 'piece',
            'quantity' => '10',
            'total_cost' => '1000.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();
        $stockKey = $this->getJson('/api/simple/stock')->assertOk()->json('data.0.key');

        // 4. Customer delivery: 6 pcs sold for 1,500 (COGS 600), 900 paid now (+900 Bank -> Operating, 600 AR)
        $this->postJson('/api/simple/deliveries', $this->payload([
            'date' => '2026-12-05',
            'destination' => 'Dubai Buyer',
            'stock_key' => $stockKey,
            'quantity' => '6',
            'sale_amount' => '1500.00',
            'paid_amount' => '900.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        // 5. Operating expense (-300 Bank -> Operating)
        $this->postJson('/api/simple/expenses', $this->payload([
            'date' => '2026-12-06',
            'category' => 'Fuel / Petrol',
            'description' => 'Delivery fuel',
            'amount' => '300.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        // Income statement: Revenue 1,500 - COGS 600 = Gross Profit 900 (60%) - Expenses 300 = Net 600 (40%)
        $this->getJson('/api/simple/statements/income-statement?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('total_revenue', '1500.00')
            ->assertJsonPath('total_cogs', '600.00')
            ->assertJsonPath('gross_profit', '900.00')
            ->assertJsonPath('gross_margin_pct', '60.0')
            ->assertJsonPath('total_expenses', '300.00')
            ->assertJsonPath('net_income', '600.00')
            ->assertJsonPath('net_margin_pct', '40.0');

        // Balance sheet as of 2026-12-31: Fixed assets 20,000, unclosed earnings 600, A = L + E balanced!
        $bs = $this->getJson('/api/simple/statements/balance-sheet?as_of=2026-12-31')
            ->assertOk()
            ->assertJsonPath('assets.total_fixed', '20000.00')
            ->assertJsonPath('equity.current_earnings', '600.00')
            ->assertJsonPath('balanced', true)
            ->assertJsonPath('difference', '0.00')
            ->json();
        $this->assertSame($bs['assets']['total'], $bs['total_liabilities_and_equity']);

        // Cash flow (2026-12-02 to 2026-12-31): Operating -400 (+900 -1000 -300), Investing -20,000, Financing +100,000
        $this->getJson('/api/simple/statements/cash-flow?from=2026-12-02&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('operating.total', '-400.00')
            ->assertJsonPath('investing.total', '-20000.00')
            ->assertJsonPath('financing.total', '100000.00')
            ->assertJsonPath('net_change', '79600.00')
            ->assertJsonPath('reconciled', true)
            ->assertJsonPath('difference', '0.00');

        foreach (['income-statement', 'balance-sheet', 'cash-flow'] as $stmt) {
            $this->get('/api/simple/statements/'.$stmt.'/export/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->get('/api/simple/statements/'.$stmt.'/export/xlsx')->assertOk();
        }
    }

    public function test_expense_paid_by_person_is_stored_on_direct_and_credit_settlement(): void
    {
        $directId = $this->postJson('/api/simple/expenses', $this->payload([
            'date' => '2026-12-10',
            'category' => 'Fuel / Petrol',
            'description' => 'Truck diesel fill',
            'paid_by_name' => 'Ahmed Ali',
            'amount' => '180.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated()->json('id');

        $creditId = $this->postJson('/api/simple/expenses', $this->payload([
            'date' => '2026-12-11',
            'category' => 'Maintenance',
            'description' => 'Brake pads replacement',
            'amount' => '320.00',
            'funding_account_id' => null,
        ]))->assertCreated()->json('id');

        $this->postJson('/api/simple/expenses/'.$creditId.'/payment', $this->payload([
            'date' => '2026-12-12',
            'amount' => '320.00',
            'funding_account_id' => $this->bank,
            'paid_by_name' => 'Bilal Khan',
        ]))->assertCreated();

        $list = collect($this->getJson('/api/simple/expenses')->assertOk()->json('data'));
        $directRow = $list->firstWhere('id', $directId);
        $creditRow = $list->firstWhere('id', $creditId);

        $this->assertSame('Ahmed Ali', $directRow['paid_by_name']);
        $this->assertSame('Bilal Khan', $creditRow['paid_by_name']);

        $this->getJson('/api/simple/payments/expense/'.$directId)
            ->assertOk()
            ->assertJsonPath('data.0.paid_by_name', 'Ahmed Ali');
        $this->getJson('/api/simple/payments/expense/'.$creditId)
            ->assertOk()
            ->assertJsonPath('data.0.paid_by_name', 'Bilal Khan');

        // Edit existing paid expense to update paid_by_name, category, and description.
        $this->patchJson('/api/simple/expenses/'.$directId, [
            'category' => 'Vehicle',
            'description' => 'Truck diesel fill (updated)',
            'paid_by_name' => 'Mustafa Hafeez',
        ])->assertOk();

        // Edit existing credit expense to override paid_by_name cleanly.
        $this->patchJson('/api/simple/expenses/'.$creditId, [
            'category' => 'Maintenance',
            'description' => 'Brake pads replacement',
            'paid_by_name' => 'Zia',
        ])->assertOk();

        $updated = collect($this->getJson('/api/simple/expenses')->assertOk()->json('data'));
        $this->assertSame('Mustafa Hafeez', $updated->firstWhere('id', $directId)['paid_by_name']);
        $this->assertSame('Vehicle', $updated->firstWhere('id', $directId)['category']);
        $this->assertSame('Truck diesel fill (updated)', $updated->firstWhere('id', $directId)['description']);
        $this->assertSame('Zia', $updated->firstWhere('id', $creditId)['paid_by_name']);

        // Cancelled expenses cannot be edited.
        $this->postJson('/api/simple/corrections/expense/'.$directId, $this->payload([
            'date' => '2026-12-13',
            'reason' => 'Duplicate fuel entry',
        ]))->assertCreated();
        $this->patchJson('/api/simple/expenses/'.$directId, [
            'category' => 'Vehicle',
            'description' => 'Should fail',
            'paid_by_name' => 'Anyone',
        ])->assertUnprocessable();

        $this->get('/api/simple/export/expenses/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/simple/export/expenses/xlsx')->assertOk();
    }

    public function test_fixed_asset_depreciation_posts_as_expense_reconciles_statements_and_reverses_cleanly(): void
    {
        // Seed bank capital so we can buy an asset paid via bank.
        $this->postJson('/api/capital', [
            'idempotency_key' => (string) Str::uuid(),
            'date' => '2026-10-01',
            'kind' => 'contribution',
            'amount' => '100000.00',
            'funding_account_id' => $this->bank,
            'description' => 'Initial capital',
        ])->assertCreated();

        // 1. Create fixed asset with useful life -> auto-calculates monthly depreciation: (60,000 - 0) / 60 = 1,000.00
        $truckRes = $this->postJson('/api/simple/assets', $this->payload([
            'date' => '2026-10-05',
            'name' => 'Isuzu Delivery Truck',
            'category' => 'Vehicles',
            'quantity' => 1,
            'purchase_cost' => '60000.00',
            'salvage_value' => '0.00',
            'useful_life_months' => 60,
            'acquisition_mode' => 'paid',
            'funding_account_id' => $this->bank,
        ]))->assertCreated()->json();
        $truckId = $truckRes['id'];

        // 2. Create second fixed asset with explicit monthly depreciation + immediate initial depreciation (2026-10).
        $chillerRes = $this->postJson('/api/simple/assets', $this->payload([
            'date' => '2026-10-10',
            'name' => 'Cold Room Chiller',
            'category' => 'Cold Storage & Processing',
            'quantity' => 1,
            'purchase_cost' => '12000.00',
            'salvage_value' => '2000.00',
            'depreciation_amount' => '500.00',
            'record_initial_depreciation' => true,
            'acquisition_mode' => 'existing',
        ]))->assertCreated()->json();
        $chillerId = $chillerRes['id'];
        $this->assertNotNull($chillerRes['initial_depreciation_event_id']);

        $assetsAfterCreate = collect($this->getJson('/api/simple/assets')->assertOk()->json('data'));
        $truckRow = $assetsAfterCreate->firstWhere('id', $truckId);
        $chillerRow = $assetsAfterCreate->firstWhere('id', $chillerId);
        $this->assertSame('1000.00', $truckRow['depreciation_amount']);
        $this->assertSame('0.00', $truckRow['accumulated_depreciation']);
        $this->assertSame('60000.00', $truckRow['current_value']);
        $this->assertSame('500.00', $chillerRow['accumulated_depreciation']);
        $this->assertSame('11500.00', $chillerRow['current_value']);
        $this->assertFalse($chillerRow['can_cancel']);

        // 3. Per-asset depreciation on Truck for 2026-10 -> 1,000.00
        $octDeprId = $this->postJson('/api/simple/assets/'.$truckId.'/depreciate', $this->payload([
            'date' => '2026-10-31',
            'amount' => '1000.00',
            'period_month' => '2026-10',
            'notes' => 'October depreciation',
        ]))->assertCreated()->json('id');

        // Duplicate period_month on same asset is rejected.
        $this->postJson('/api/simple/assets/'.$truckId.'/depreciate', $this->payload([
            'date' => '2026-10-31',
            'amount' => '1000.00',
            'period_month' => '2026-10',
        ]))->assertUnprocessable();

        // Over-depreciating beyond remaining depreciable value is rejected.
        $this->postJson('/api/simple/assets/'.$truckId.'/depreciate', $this->payload([
            'date' => '2026-11-30',
            'amount' => '59500.00',
            'period_month' => '2026-11',
        ]))->assertUnprocessable();

        // 4. Bulk monthly depreciation run for 2026-11 posts both Truck (1,000) and Chiller (500) = 1,500.00
        $this->postJson('/api/simple/assets/depreciate-monthly', $this->payload([
            'date' => '2026-11-30',
            'period_month' => '2026-11',
        ]))
            ->assertCreated()
            ->assertJsonPath('posted_count', 2)
            ->assertJsonPath('total_amount', '1500.00');

        // Re-running the same month rejects because no eligible assets remain for 2026-11.
        $this->postJson('/api/simple/assets/depreciate-monthly', $this->payload([
            'date' => '2026-11-30',
            'period_month' => '2026-11',
        ]))->assertUnprocessable();

        // Total depreciation posted so far: Truck (1,000 + 1,000 = 2,000) + Chiller (500 + 500 = 1,000) = 3,000.00
        $this->getJson('/api/simple/assets')
            ->assertOk()
            ->assertJsonPath('summary.total_cost', '72000.00')
            ->assertJsonPath('summary.total_accumulated_depreciation', '3000.00')
            ->assertJsonPath('summary.total_value', '69000.00');

        // 5. Expenses list automatically includes asset depreciation rows under 'Depreciation' (non-cash).
        $expensesRes = $this->getJson('/api/simple/expenses?from=2026-10-01&to=2026-11-30')->assertOk()->json();
        $deprExpenses = collect($expensesRes['data'])->where('source', 'asset-depreciation');
        $this->assertCount(4, $deprExpenses);
        $this->assertSame('3000.00', number_format($deprExpenses->where('cancelled', false)->sum(fn ($r) => (float) $r['amount']), 2, '.', ''));
        $this->assertSame('Depreciation', $deprExpenses->first()['category']);
        $this->assertSame('Fixed asset depreciation (Non-cash)', $deprExpenses->first()['payment_account']);

        // 6. Overview summary, Income Statement, Balance Sheet, and Cash Flow all reconcile.
        $this->getJson('/api/simple/summary?from=2026-10-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('finance.expenses', '3000.00')
            ->assertJsonPath('expense_total', '3000.00');

        $this->getJson('/api/simple/statements/income-statement?from=2026-10-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('total_expenses', '3000.00')
            ->assertJsonPath('net_income', '-3000.00');

        // Balance sheet Fixed Assets = 72,000 Equipment - 3,000 Accumulated depreciation = 69,000 Net Book Value
        $this->getJson('/api/simple/statements/balance-sheet?as_of=2026-11-30')
            ->assertOk()
            ->assertJsonPath('assets.total_fixed', '69000.00')
            ->assertJsonPath('balanced', true)
            ->assertJsonPath('difference', '0.00');

        // Cash flow: depreciation has 0.00 cash impact (only +100,000 capital and -60,000 truck purchase = +40,000)
        $this->getJson('/api/simple/statements/cash-flow?from=2026-10-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('operating.total', '0.00')
            ->assertJsonPath('investing.total', '-60000.00')
            ->assertJsonPath('financing.total', '100000.00')
            ->assertJsonPath('net_change', '40000.00')
            ->assertJsonPath('reconciled', true)
            ->assertJsonPath('difference', '0.00');

        // 7. Asset with posted depreciation cannot be cancelled until depreciation is reversed.
        $this->postJson('/api/simple/assets/'.$truckId.'/cancel', $this->payload([
            'date' => '2026-11-30',
            'reason' => 'Trying to cancel before reversing depreciation',
        ]))->assertUnprocessable();

        // 8. Depreciation history & reversal restores accumulated depreciation, net book value, and expenses.
        $this->getJson('/api/simple/assets/'.$truckId.'/depreciation')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->postJson('/api/simple/assets/'.$truckId.'/depreciation/'.$octDeprId.'/cancel', $this->payload([
            'date' => '2026-11-30',
            'reason' => 'Posted October depreciation in error',
        ]))->assertCreated();

        $this->getJson('/api/simple/assets')
            ->assertOk()
            ->assertJsonPath('summary.total_accumulated_depreciation', '2000.00')
            ->assertJsonPath('summary.total_value', '70000.00');

        $afterRevExp = collect($this->getJson('/api/simple/expenses?from=2026-10-01&to=2026-11-30')->assertOk()->json('data'))
            ->where('source', 'asset-depreciation')
            ->where('cancelled', false);
        $this->assertCount(3, $afterRevExp);
        $this->assertSame('2000.00', number_format($afterRevExp->sum(fn ($r) => (float) $r['amount']), 2, '.', ''));

        $this->getJson('/api/simple/statements/balance-sheet?as_of=2026-11-30')
            ->assertOk()
            ->assertJsonPath('assets.total_fixed', '70000.00')
            ->assertJsonPath('balanced', true)
            ->assertJsonPath('difference', '0.00');

        $this->get('/api/simple/export/assets/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/simple/export/assets/xlsx')->assertOk();
        $this->getJson('/api/ops/report')->assertJsonPath('totals.reconciliation_difference', '0.00');
    }
}
