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
}
