<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SimpleWorkspaceTest extends TestCase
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

    public function test_receiving_delivery_expense_and_salary_record_once_and_reconcile(): void
    {
        $this->receive();
        $this->receive('10', '200.00');
        $item = DB::table('material_items')->value('id');
        $delivery = $this->payload(['stock_key' => 'material:'.$item, 'quantity' => '15', 'destination' => 'Pakistan', 'sale_amount' => '500.00', 'paid' => true, 'funding_account_id' => $this->bank]);
        $this->postJson('/api/simple/deliveries', $delivery)->assertCreated();
        $this->postJson('/api/simple/deliveries', $delivery)->assertCreated();
        $this->getJson('/api/simple/stock')->assertOk()->assertJsonPath('data.0.available', '5.000')->assertJsonPath('data.0.delivered', '15.000')->assertJsonPath('data.0.value_aed', '100.00');
        $this->postJson('/api/simple/expenses', $this->payload(['category' => 'Electricity', 'description' => 'Power bill', 'amount' => '50.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $employee = $this->employee();
        $salary = $this->payload(['employee_id' => $employee, 'kind' => 'salary', 'salary_amount' => '100.00', 'paid_amount' => '60.00', 'funding_account_id' => $this->bank]);
        $this->postJson('/api/simple/salaries', $salary)->assertCreated();
        $this->postJson('/api/simple/salaries', $salary)->assertCreated();
        $this->getJson('/api/simple/summary')->assertOk()->assertJsonPath('finance.income', '500.00')->assertJsonPath('finance.stock_cost', '200.00')->assertJsonPath('finance.expenses', '150.00')->assertJsonPath('finance.profit', '150.00')->assertJsonPath('salary_due', '40.00');
        $this->postJson('/api/simple/salaries', $this->payload(['employee_id' => $employee, 'kind' => 'payment', 'salary_amount' => '0.00', 'paid_amount' => '40.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->getJson('/api/simple/salaries')->assertOk()->assertJsonPath('data.0.payable', '0.00');
        $this->assertDatabaseCount('work_entries', 1);
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
        $this->getJson('/api/simple/expenses')->assertOk();
        $this->getJson('/api/simple/deliveries')->assertOk()->assertJsonPath('data.0.amount_due', '0.00');
    }

    public function test_over_delivery_and_excess_customer_payment_roll_back_without_stock_or_profit_duplicates(): void
    {
        $this->receive();
        $key = 'material:'.DB::table('material_items')->value('id');
        $this->postJson('/api/simple/deliveries', $this->payload(['stock_key' => $key, 'quantity' => '11', 'destination' => 'Buyer', 'sale_amount' => '100.00', 'paid' => false]))->assertUnprocessable();
        $this->getJson('/api/simple/stock')->assertJsonPath('data.0.available', '10.000');
        $this->assertDatabaseCount('simple_deliveries', 0);
        $id = $this->postJson('/api/simple/deliveries', $this->payload(['stock_key' => $key, 'quantity' => '4', 'destination' => 'Buyer', 'sale_amount' => '80.00', 'paid' => false]))->assertCreated()->json('id');
        $this->postJson('/api/simple/deliveries/'.$id.'/payment', $this->payload(['amount' => '81.00', 'funding_account_id' => $this->bank]))->assertUnprocessable();
        $this->postJson('/api/simple/deliveries/'.$id.'/payment', $this->payload(['amount' => '80.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->getJson('/api/simple/summary')->assertJsonPath('finance.income', '80.00')->assertJsonPath('finance.profit', '40.00');
    }

    public function test_scoped_stock_cannot_be_delivered_by_another_warehouse_and_costs_remain_private(): void
    {
        $this->receive();
        $other = DB::table('warehouses')->insertGetId(['company_id' => $this->owner->company_id, 'name' => 'B', 'address' => 'B', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $operator = User::create(['name' => 'Operator', 'email' => 'simple-operator@example.test', 'password' => 'OperatorPassword123', 'company_id' => $this->owner->company_id, 'role_id' => DB::table('roles')->where('name', 'Warehouse Operator')->value('id')]);
        DB::table('user_warehouses')->insert(['user_id' => $operator->id, 'warehouse_id' => $other]);
        $this->actingAs($operator)->getJson('/api/simple/stock')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/simple/stock?warehouse_id='.$this->warehouse)->assertForbidden();
        $this->getJson('/api/simple/expenses')->assertForbidden();
        $this->postJson('/api/simple/deliveries', $this->payload(['stock_key' => 'material:'.DB::table('material_items')->value('id'), 'quantity' => '1', 'destination' => 'Buyer', 'sale_amount' => '0.00', 'paid' => false]))->assertForbidden();
        DB::table('user_warehouses')->where('user_id', $operator->id)->update(['warehouse_id' => $this->warehouse]);
        $this->getJson('/api/simple/stock')->assertOk()->assertJsonMissingPath('data.0.value_aed');
        $this->getJson('/api/simple/summary')->assertJsonPath('finance', null);
    }

    public function test_locked_period_prevents_zero_cost_stock(): void
    {
        DB::table('financial_periods')->insert(['company_id' => $this->owner->company_id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'locked' => true, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/api/simple/stock', $this->payload(['name' => 'Free skins', 'unit' => 'piece', 'quantity' => '5', 'total_cost' => '0.00']))->assertUnprocessable();
        $this->assertDatabaseCount('material_lots', 0);
    }

    public function test_old_paid_expenses_still_appear_with_their_posting_dates(): void
    {
        $this->postJson('/api/expenses', $this->payload(['expense_account_id' => DB::table('accounts')->where('company_id', $this->owner->company_id)->where('system_key', 'operating_expense')->value('id'), 'description' => 'Earlier rent', 'amount' => '25.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->getJson('/api/simple/expenses')->assertOk()->assertJsonPath('data.0.description', 'Earlier rent')->assertJsonPath('data.0.date', '2026-12-08');
    }

    public function test_fractional_kg_deliveries_keep_the_final_cent_and_stock_balance(): void
    {
        $this->postJson('/api/simple/stock', $this->payload(['name' => 'Skins by weight', 'unit' => 'kg', 'quantity' => '1.500', 'total_cost' => '0.05', 'funding_account_id' => $this->bank]))->assertCreated();
        $key = 'material:'.DB::table('material_items')->value('id');
        foreach (['0.500', '1.000'] as $quantity) {
            $this->postJson('/api/simple/deliveries', $this->payload(['stock_key' => $key, 'quantity' => $quantity, 'destination' => 'Pakistan', 'sale_amount' => '0.00', 'paid' => false]))->assertCreated();
        }
        $this->getJson('/api/simple/stock')->assertOk()->assertJsonPath('data.0.available', '0.000')->assertJsonPath('data.0.delivered', '1.500')->assertJsonPath('data.0.value_aed', '0.00');
        $this->getJson('/api/simple/summary')->assertOk()->assertJsonPath('finance.stock_cost', '0.05');
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_stock_cost_requires_finance_post_even_when_funded_by_payable(): void
    {
        $operator = User::create(['name' => 'Cost Operator', 'email' => 'cost-operator@example.test', 'password' => 'OperatorPassword123', 'company_id' => $this->owner->company_id, 'role_id' => DB::table('roles')->where('name', 'Warehouse Operator')->value('id')]);
        DB::table('user_warehouses')->insert(['user_id' => $operator->id, 'warehouse_id' => $this->warehouse]);
        $this->actingAs($operator)->postJson('/api/simple/stock', $this->payload(['name' => 'Free skins', 'unit' => 'piece', 'quantity' => '2', 'total_cost' => '0.00']))->assertCreated();
        $this->actingAs($operator)->postJson('/api/simple/stock', $this->payload(['name' => 'Priced skins', 'unit' => 'piece', 'quantity' => '2', 'total_cost' => '50.00']))->assertForbidden();
    }
}
