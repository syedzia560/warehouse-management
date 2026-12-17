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

    public function test_multi_category_facility_pickup_separate_pricing_and_period_summary_reports(): void
    {
        $facA = $this->postJson('/api/records/suppliers', ['name' => 'Slaughterhouse North', 'active' => true])->assertCreated()->json('id');
        $facB = $this->postJson('/api/records/suppliers', ['name' => 'Slaughterhouse South', 'active' => true])->assertCreated()->json('id');
        $cust = $this->postJson('/api/records/customers', ['name' => 'Export Buyer', 'country' => 'Pakistan', 'active' => true])->assertCreated()->json('id');

        $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-11-15',
            'supplier_id' => $facA,
            'funding_account_id' => $this->bank,
            'items' => [
                ['name' => 'Goat', 'unit' => 'piece', 'quantity' => '10', 'total_cost' => '150.00'],
                ['name' => 'Cow', 'unit' => 'piece', 'quantity' => '4', 'total_cost' => '400.00'],
                ['name' => 'Sheep', 'unit' => 'piece', 'quantity' => '5', 'total_cost' => '100.00'],
                ['name' => 'Camel', 'unit' => 'piece', 'quantity' => '2', 'total_cost' => '300.00'],
            ],
        ]))->assertCreated()->assertJsonPath('count', 4)->assertJsonPath('total_cost', '950.00');

        $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-12-05',
            'supplier_id' => $facB,
            'invoice_reference' => 'FAC-B-001',
            'due_on' => '2026-12-20',
            'items' => [
                ['name' => 'Goat', 'unit' => 'piece', 'quantity' => '10', 'total_cost' => '250.00'],
            ],
        ]))->assertCreated()->assertJsonPath('count', 1)->assertJsonPath('total_cost', '250.00');

        $goatId = DB::table('material_items')->where('name', 'Goat')->value('id');
        $this->postJson('/api/simple/deliveries', $this->payload([
            'date' => '2026-12-07',
            'customer_id' => $cust,
            'stock_key' => 'material:'.$goatId,
            'quantity' => '6',
            'destination' => 'Pakistan / Karachi',
            'sale_amount' => '180.00',
            'paid' => true,
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        $employee = $this->employee();
        $this->postJson('/api/simple/salaries', $this->payload(['date' => '2026-12-06', 'employee_id' => $employee, 'kind' => 'salary', 'salary_amount' => '100.00', 'paid_amount' => '100.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->postJson('/api/simple/expenses', $this->payload(['date' => '2026-12-06', 'category' => 'Fuel / Petrol', 'description' => 'Diesel for truck', 'amount' => '40.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->postJson('/api/simple/expenses', $this->payload(['date' => '2026-12-07', 'category' => 'Salt', 'description' => 'Curing salt', 'amount' => '25.00', 'funding_account_id' => $this->bank]))->assertCreated();
        $this->postJson('/api/simple/expenses', $this->payload(['date' => '2026-12-08', 'category' => 'Maintenance', 'description' => 'Chiller service', 'amount' => '35.00', 'funding_account_id' => $this->bank]))->assertCreated();

        $summary = $this->getJson('/api/simple/summary')->assertOk()->json();
        $goat = collect($summary['category_breakdown'])->firstWhere('name', 'Goat');
        $this->assertSame('20.000', $goat['pieces_in']);
        $this->assertSame('400.00', $goat['purchase_total']);
        $this->assertSame('20.00', $goat['avg_purchase_price']);
        $this->assertSame('6.000', $goat['pieces_out']);
        $this->assertSame('180.00', $goat['sales_total']);
        $this->assertSame('30.00', $goat['avg_sale_price']);
        $this->assertSame('90.00', $goat['cogs']);
        $this->assertSame('90.00', $goat['gross_profit']);
        $this->assertSame('14.000', $goat['on_hand']);

        $this->assertCount(2, $summary['facility_breakdown']);
        $north = collect($summary['facility_breakdown'])->firstWhere('facility', 'Slaughterhouse North');
        $this->assertSame(1, $north['pickups_count']);
        $this->assertSame('21.000', $north['pieces_in']);
        $this->assertSame('950.00', $north['purchase_total']);

        $this->assertSame('200.00', $summary['expense_total']);
        $this->assertSame('200.00', $summary['finance']['expenses']);
        $expensesByCat = collect($summary['expense_breakdown'])->keyBy('category');
        $this->assertSame('40.00', $expensesByCat['Fuel / Petrol']['amount']);
        $this->assertSame('25.00', $expensesByCat['Salt']['amount']);
        $this->assertSame('35.00', $expensesByCat['Maintenance']['amount']);
        $this->assertSame('100.00', $expensesByCat['Salaries']['amount']);

        $decSummary = $this->getJson('/api/simple/summary?from=2026-12-01&to=2026-12-31')->assertOk()->json();
        $decGoat = collect($decSummary['category_breakdown'])->firstWhere('name', 'Goat');
        $this->assertSame('10.000', $decGoat['pieces_in']);
        $this->assertSame('14.000', $decGoat['on_hand']);
        $this->assertCount(1, $decSummary['facility_breakdown']);
        $this->assertSame('Slaughterhouse South', $decSummary['facility_breakdown'][0]['facility']);

        $this->getJson('/api/simple/purchases')->assertOk()->assertJsonPath('data.0.unit_price', '25.00');
        $this->getJson('/api/simple/deliveries')->assertOk()->assertJsonPath('data.0.unit_sale_price', '30.00')->assertJsonPath('data.0.gross_profit', '90.00');
        $this->get('/api/simple/export/period-summary/pdf?from=2026-12-01&to=2026-12-31')->assertOk();
        $this->get('/api/simple/export/period-summary/xlsx?from=2026-12-01&to=2026-12-31')->assertOk();
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_unified_pickup_split_pricing_payments_and_credit_balance(): void
    {
        $fac = $this->postJson('/api/records/suppliers', ['name' => 'Al Quasais Facility', 'active' => true])->assertCreated()->json('id');

        // Paid multi-category pickup with split Cow pricing + lowercase "goat" normalization
        $paidPickup = $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-12-05',
            'supplier_id' => $fac,
            'funding_account_id' => $this->bank,
            'items' => [
                ['name' => 'goat', 'unit' => 'piece', 'quantity' => '10', 'unit_price' => '10.00', 'total_cost' => '100.00'],
                ['name' => 'Cow', 'unit' => 'piece', 'quantity' => '3', 'unit_price' => '10.00', 'total_cost' => '30.00', 'note' => 'Large'],
                ['name' => 'Cow', 'unit' => 'piece', 'quantity' => '4', 'unit_price' => '7.00', 'total_cost' => '28.00', 'note' => 'Small'],
            ],
        ]))->assertCreated()->json();

        $this->assertStringStartsWith('PKP-', $paidPickup['reference']);
        $this->assertSame(3, $paidPickup['count']);
        $this->assertSame('158.00', $paidPickup['total_cost']);
        $this->assertSame('158.00', $paidPickup['paid_amount']);
        $this->assertSame('0.00', $paidPickup['amount_due']);

        // Case-insensitive "goat" normalized to single "Goat" item
        $this->assertSame(1, DB::table('material_items')->whereRaw('LOWER(name) = ?', ['goat'])->count());
        $this->assertSame('Goat', DB::table('material_items')->whereRaw('LOWER(name) = ?', ['goat'])->value('name'));

        // Grouped under 1 PKP row in /simple/purchases and non-empty payment history
        $purchases = $this->getJson('/api/simple/purchases')->assertOk()->json('data');
        $this->assertCount(1, $purchases);
        $this->assertSame($paidPickup['reference'], $purchases[0]['reference']);
        $this->assertSame('158.00', $purchases[0]['amount']);
        $this->assertSame('158.00', $purchases[0]['paid_amount']);
        $this->assertSame('0.00', $purchases[0]['amount_due']);
        $this->assertCount(3, $purchases[0]['items']);

        $payHist = $this->getJson('/api/simple/payments/purchase/'.$purchases[0]['id'])->assertOk()->json('data');
        $this->assertCount(1, $payHist);
        $this->assertSame('158.00', $payHist[0]['amount']);
        $this->assertSame('Paid at pickup / receipt', $payHist[0]['description']);
        $this->assertNotEmpty($payHist[0]['account']);

        // Partial credit multi-category pickup (no 3x overstatement, 1 supplier invoice)
        $creditPickup = $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-12-06',
            'supplier_id' => $fac,
            'funding_account_id' => $this->bank,
            'paid_amount' => '40.00',
            'due_on' => '2026-12-20',
            'items' => [
                ['name' => 'Goat', 'unit' => 'piece', 'quantity' => '5', 'unit_price' => '12.00', 'total_cost' => '60.00'],
                ['name' => 'Sheep', 'unit' => 'piece', 'quantity' => '5', 'unit_price' => '8.00', 'total_cost' => '40.00'],
            ],
        ]))->assertCreated()->json();

        $this->assertSame('100.00', $creditPickup['total_cost']);
        $this->assertSame('40.00', $creditPickup['paid_amount']);
        $this->assertSame('60.00', $creditPickup['amount_due']);

        $purchases2 = $this->getJson('/api/simple/purchases')->assertOk()->json('data');
        $this->assertCount(2, $purchases2);
        $this->assertSame('100.00', $purchases2[0]['amount']);
        $this->assertSame('40.00', $purchases2[0]['paid_amount']);
        $this->assertSame('60.00', $purchases2[0]['amount_due']);

        // Facility supplier balance aggregates cleanly
        $supBalances = $this->getJson('/api/simple/supplier-balances')->assertOk()->json('data');
        $this->assertCount(1, $supBalances);
        $this->assertSame(2, $supBalances[0]['pickups_count']);
        $this->assertSame('258.00', $supBalances[0]['total_purchased']);
        $this->assertSame('198.00', $supBalances[0]['total_paid']);
        $this->assertSame('60.00', $supBalances[0]['amount_due']);

        // Unpaid pickup can be cancelled atomically across all sibling lines
        $unpaid = $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-12-07',
            'supplier_id' => $fac,
            'paid_amount' => '0.00',
            'items' => [
                ['name' => 'Camel', 'unit' => 'piece', 'quantity' => '2', 'unit_price' => '50.00', 'total_cost' => '100.00'],
                ['name' => 'Sheep', 'unit' => 'piece', 'quantity' => '2', 'unit_price' => '10.00', 'total_cost' => '20.00'],
            ],
        ]))->assertCreated()->json();

        $this->postJson('/api/simple/corrections/purchase/'.$unpaid['ids'][0], $this->payload([
            'date' => '2026-12-07',
            'reason' => 'Cancel duplicate unpaid pickup',
        ]))->assertCreated();

        $purchases3 = $this->getJson('/api/simple/purchases')->assertOk()->json('data');
        $cancelledRow = collect($purchases3)->firstWhere('reference', $unpaid['reference']);
        $this->assertTrue($cancelledRow['cancelled']);
        $this->assertSame('0.00', $cancelledRow['amount_due']);

        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_multi_category_delivery_with_partial_payment_and_accurate_category_profit(): void
    {
        $fac = $this->postJson('/api/records/suppliers', ['name' => 'Facility North', 'active' => true])->assertCreated()->json('id');
        $cust = $this->postJson('/api/records/customers', ['name' => 'Multi Buyer', 'country' => 'Pakistan', 'active' => true])->assertCreated()->json('id');

        $this->postJson('/api/simple/pickups', $this->payload([
            'date' => '2026-12-05',
            'supplier_id' => $fac,
            'funding_account_id' => $this->bank,
            'items' => [
                ['name' => 'Goat', 'unit' => 'piece', 'quantity' => '10', 'unit_price' => '10.00', 'total_cost' => '100.00'],
                ['name' => 'Cow', 'unit' => 'piece', 'quantity' => '5', 'unit_price' => '50.00', 'total_cost' => '250.00'],
            ],
        ]))->assertCreated();

        $goatId = DB::table('material_items')->where('name', 'Goat')->value('id');
        $cowId = DB::table('material_items')->where('name', 'Cow')->value('id');

        // Multi-category delivery: 5 Goat @ 20 (100) + 2 Cow @ 90 (180) = 280 sale, 100 paid now
        $delId = $this->postJson('/api/simple/deliveries', $this->payload([
            'date' => '2026-12-06',
            'customer_id' => $cust,
            'destination' => 'Lahore',
            'paid_amount' => '100.00',
            'funding_account_id' => $this->bank,
            'items' => [
                ['stock_key' => 'material:'.$goatId, 'quantity' => '5', 'unit_sale_price' => '20.00', 'sale_amount' => '100.00'],
                ['stock_key' => 'material:'.$cowId, 'quantity' => '2', 'unit_sale_price' => '90.00', 'sale_amount' => '180.00'],
            ],
        ]))->assertCreated()->json('id');

        $deliveries = $this->getJson('/api/simple/deliveries')->assertOk()->json('data');
        $this->assertSame('280.00', $deliveries[0]['sale_amount']);
        $this->assertSame('100.00', $deliveries[0]['paid_amount']);
        $this->assertSame('180.00', $deliveries[0]['amount_due']);
        $this->assertSame('150.00', $deliveries[0]['net_stock_cost']);
        $this->assertSame('130.00', $deliveries[0]['gross_profit']);

        // Exact per-category sales & profit in summary (not skewed by piece count)
        $summary = $this->getJson('/api/simple/summary')->assertOk()->json();
        $goat = collect($summary['category_breakdown'])->firstWhere('name', 'Goat');
        $cow = collect($summary['category_breakdown'])->firstWhere('name', 'Cow');
        $this->assertSame('100.00', $goat['sales_total']);
        $this->assertSame('50.00', $goat['cogs']);
        $this->assertSame('50.00', $goat['gross_profit']);
        $this->assertSame('180.00', $cow['sales_total']);
        $this->assertSame('100.00', $cow['cogs']);
        $this->assertSame('80.00', $cow['gross_profit']);

        $this->postJson('/api/simple/deliveries/'.$delId.'/payment', $this->payload([
            'date' => '2026-12-07',
            'amount' => '180.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        $this->getJson('/api/simple/deliveries')->assertJsonPath('data.0.amount_due', '0.00');
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_phase_two_credit_expenses_vendor_and_salary_advance_recovery(): void
    {
        // Paid expense with vendor and receipt ref + unpaid credit expense
        $this->postJson('/api/simple/expenses', $this->payload([
            'date' => '2026-12-06',
            'category' => 'Fuel / Petrol',
            'description' => 'Diesel fill',
            'vendor' => 'ENOC Station',
            'receipt_reference' => 'RCPT-44',
            'amount' => '60.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        $this->postJson('/api/simple/expenses', $this->payload([
            'date' => '2026-12-07',
            'category' => 'Warehouse',
            'description' => 'Monthly rent',
            'vendor' => 'Al Quasais Landlord',
            'amount' => '500.00',
            'funding_account_id' => null,
        ]))->assertCreated();

        // Unpaid monthly salary accrual, advance, then advance recovery
        $employee = $this->employee();
        $this->postJson('/api/simple/salaries', $this->payload([
            'date' => '2026-12-05',
            'employee_id' => $employee,
            'kind' => 'salary',
            'salary_amount' => '200.00',
            'paid_amount' => '0.00',
            'funding_account_id' => null,
        ]))->assertCreated();

        $this->postJson('/api/simple/salaries', $this->payload([
            'date' => '2026-12-06',
            'employee_id' => $employee,
            'kind' => 'advance',
            'salary_amount' => '0.00',
            'paid_amount' => '40.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated();

        $this->postJson('/api/simple/salaries', $this->payload([
            'date' => '2026-12-07',
            'employee_id' => $employee,
            'kind' => 'advance_recovery',
            'salary_amount' => '0.00',
            'paid_amount' => '40.00',
            'funding_account_id' => null,
        ]))->assertCreated();

        $expenses = $this->getJson('/api/simple/expenses')->assertOk()->json('data');
        $rent = collect($expenses)->firstWhere('category', 'Warehouse');
        $fuel = collect($expenses)->firstWhere('category', 'Fuel / Petrol');
        $labour = collect($expenses)->firstWhere('category', 'Salaries');
        $this->assertSame('Monthly rent · Al Quasais Landlord', $rent['description']);
        $this->assertSame('Accounts payable (Unpaid)', $rent['payment_account']);
        $this->assertSame('500.00', $rent['amount_due']);
        $this->assertSame('Diesel fill · ENOC Station · Ref RCPT-44', $fuel['description']);
        $this->assertSame('Bank', $fuel['payment_account']);
        $this->assertNotNull($labour);
        $this->assertSame('Salaries payable', $labour['payment_account']);

        $salaries = $this->getJson('/api/simple/salaries')->assertOk()->json('data');
        $empRow = collect($salaries)->firstWhere('id', $employee);
        $this->assertSame('Staff', $empRow['job_title']);
        $this->assertSame('200.00', $empRow['accrued']);
        $this->assertSame('160.00', $empRow['payable']);
        $this->assertSame('0.00', $empRow['advances']);

        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_credit_expense_can_be_settled_in_parts_and_blocks_cancellation_until_payments_reversed(): void
    {
        $expId = $this->postJson('/api/simple/expenses', $this->payload([
            'date' => '2026-12-07',
            'category' => 'Maintenance',
            'description' => 'Compressor repair',
            'vendor' => 'CoolTech',
            'amount' => '150.00',
            'funding_account_id' => null,
        ]))->assertCreated()->json('id');

        // Partial settlement
        $pay1 = $this->postJson('/api/simple/expenses/'.$expId.'/payment', $this->payload([
            'date' => '2026-12-08',
            'amount' => '50.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated()->json('id');

        $exp = collect($this->getJson('/api/simple/expenses')->assertOk()->json('data'))
            ->firstWhere('id', $expId);
        $this->assertSame('50.00', $exp['paid_amount']);
        $this->assertSame('100.00', $exp['amount_due']);
        $this->assertSame('Bank', $exp['payment_account']);

        // Overpayment rejected
        $this->postJson('/api/simple/expenses/'.$expId.'/payment', $this->payload([
            'date' => '2026-12-08',
            'amount' => '120.00',
            'funding_account_id' => $this->bank,
        ]))->assertUnprocessable();

        // Remaining balance settled
        $cash = DB::table('accounts')->where('system_key', 'cash')->value('id');
        $this->postJson('/api/simple/expenses/'.$expId.'/payment', $this->payload([
            'date' => '2026-12-09',
            'amount' => '100.00',
            'funding_account_id' => $cash,
        ]))->assertCreated();

        $expSettled = collect($this->getJson('/api/simple/expenses')->assertOk()->json('data'))
            ->firstWhere('id', $expId);
        $this->assertSame('150.00', $expSettled['paid_amount']);
        $this->assertSame('0.00', $expSettled['amount_due']);

        // Payment history shows both settlements
        $history = $this->getJson('/api/simple/payments/expense/'.$expId)->assertOk()->json('data');
        $this->assertCount(2, $history);

        // Cannot cancel expense while active payments exist
        $this->postJson('/api/simple/corrections/expense/'.$expId, $this->payload([
            'date' => '2026-12-09',
            'reason' => 'Cancel before reversing payment',
        ]))->assertUnprocessable();

        // Cancelling first payment restores due balance
        $this->postJson('/api/simple/corrections/expense-payment/'.$pay1, $this->payload([
            'date' => '2026-12-09',
            'reason' => 'Entered duplicate payment',
        ]))->assertCreated();

        $expAfterRev = collect($this->getJson('/api/simple/expenses')->assertOk()->json('data'))
            ->firstWhere('id', $expId);
        $this->assertSame('100.00', $expAfterRev['paid_amount']);
        $this->assertSame('50.00', $expAfterRev['amount_due']);

        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }

    public function test_supplies_are_separated_from_skin_stock_and_support_treatment_usage(): void
    {
        $supId = $this->postJson('/api/simple/supplies', $this->payload([
            'name' => 'Salt',
            'kind' => 'salt',
            'unit' => 'kg',
            'quantity' => '50.000',
            'unit_price' => '2.00',
            'total_cost' => '100.00',
            'funding_account_id' => $this->bank,
        ]))->assertCreated()->json('id');

        $this->getJson('/api/simple/supplies')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Salt')
            ->assertJsonPath('data.0.kind', 'salt')
            ->assertJsonPath('data.0.received', '50.000')
            ->assertJsonPath('data.0.used', '0.000')
            ->assertJsonPath('data.0.available', '50.000')
            ->assertJsonPath('data.0.value_aed', '100.00');

        // Excluded from skin stock & category profit breakdown
        $this->getJson('/api/simple/stock')->assertOk()->assertJsonCount(0, 'data');
        $summary = $this->getJson('/api/simple/summary')->assertOk()->json();
        $this->assertNull(collect($summary['category_breakdown'])->firstWhere('name', 'Salt'));

        // Cannot be sold/delivered via Deliveries
        $supplyKey = $this->getJson('/api/simple/supplies')->json('data.0.key');
        $this->postJson('/api/simple/deliveries', $this->payload([
            'stock_key' => $supplyKey,
            'quantity' => '5.000',
            'destination' => 'Buyer',
            'sale_amount' => '20.00',
            'paid' => false,
        ]))->assertUnprocessable();

        // Consumed in warehouse skin treatment
        $this->postJson('/api/simple/stock-actions', $this->payload([
            'stock_key' => $supplyKey,
            'kind' => 'usage',
            'quantity' => '10.000',
            'total_cost' => '0.00',
            'reason' => 'Treating incoming cow skins',
        ]))->assertCreated();

        $this->getJson('/api/simple/supplies')
            ->assertOk()
            ->assertJsonPath('data.0.used', '10.000')
            ->assertJsonPath('data.0.available', '40.000')
            ->assertJsonPath('data.0.value_aed', '80.00');

        $this->get('/api/simple/export/supplies/pdf')->assertOk();
        $this->get('/api/simple/export/supplies/xlsx')->assertOk();
        $this->getJson('/api/ops/report')->assertOk()->assertJsonPath('totals.reconciliation_difference', '0.00');
    }
}
