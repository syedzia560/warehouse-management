<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Accounting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FoundationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::create(['name' => 'Test owner', 'email' => 'owner@example.test', 'password' => 'TestPassword123!', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
    }

    private function setupCompany(): void
    {
        $this->actingAs($this->owner)->postJson('/api/onboarding', ['name' => 'Isolated test company', 'address' => 'Test address', 'warehouse_name' => 'Test warehouse', 'warehouse_address' => 'Test warehouse address', 'financial_year_month' => 1, 'vat_registered' => false])->assertCreated();
        $this->owner->refresh();
    }

    private function account(string $key): int
    {
        return DB::table('accounts')->where('company_id', $this->owner->company_id)->where('system_key', $key)->value('id');
    }

    private function capital(array $override = []): array
    {
        return [...['date' => '2026-12-07', 'description' => 'Test initial capital', 'kind' => 'contribution', 'amount' => '10000.10', 'funding_account_id' => $this->account('bank'), 'idempotency_key' => (string) Str::uuid()], ...$override];
    }

    public function test_onboarding_starts_with_zero_transactions_and_cannot_be_repeated(): void
    {
        $this->setupCompany();
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('suppliers', 0);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('finance.capital', '0.00')->assertJsonPath('finance.revenue', '0.00');
        $this->postJson('/api/onboarding', ['name' => 'Duplicate', 'address' => 'x', 'warehouse_name' => 'x', 'warehouse_address' => 'x', 'financial_year_month' => 1, 'vat_registered' => false])->assertStatus(409);
    }

    public function test_capital_is_balanced_and_never_revenue_and_is_idempotent(): void
    {
        $this->setupCompany();
        $data = $this->capital();
        $id = $this->postJson('/api/capital', $data)->assertCreated()->json('id');
        $this->postJson('/api/capital', $data)->assertCreated()->assertJsonPath('id', $id);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('owner_capital_transactions', 1);
        $this->getJson('/api/dashboard')->assertJsonPath('finance.capital', '10000.10')->assertJsonPath('finance.revenue', '0.00');
        $lines = DB::table('journal_entry_lines')->get();
        $this->assertEquals('10000.1', $lines->sum('debit'));
        $this->assertEquals($lines->sum('debit'), $lines->sum('credit'));
        $this->postJson('/api/capital', [...$data, 'amount' => '999.99'])->assertUnprocessable();
    }

    public function test_unbalanced_journal_is_rejected_without_partial_writes(): void
    {
        $this->setupCompany();
        $this->postJson('/api/journals', ['date' => '2026-12-07', 'description' => 'Invalid test journal', 'idempotency_key' => (string) Str::uuid(), 'lines' => [['account_id' => $this->account('bank'), 'debit' => '100', 'credit' => '0'], ['account_id' => $this->account('owner_capital'), 'debit' => '0', 'credit' => '99.99']]])->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_entry_lines', 0);
    }

    public function test_invalid_money_and_double_sided_lines_are_rejected(): void
    {
        $this->setupCompany();
        $this->postJson('/api/capital', $this->capital(['amount' => '0.001']))->assertUnprocessable();
        $this->postJson('/api/capital', $this->capital(['amount' => '-1']))->assertUnprocessable();
        $this->postJson('/api/journals', ['date' => '2026-12-07', 'description' => 'Invalid', 'idempotency_key' => (string) Str::uuid(), 'lines' => [['account_id' => $this->account('bank'), 'debit' => '100', 'credit' => '100'], ['account_id' => $this->account('owner_capital'), 'debit' => '0', 'credit' => '1']]])->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_locked_period_prevents_posting(): void
    {
        $this->setupCompany();
        $this->postJson('/api/periods', ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-31'])->assertCreated();
        $this->postJson('/api/capital', $this->capital())->assertUnprocessable();
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_reversal_preserves_original_and_offsets_balances(): void
    {
        $this->setupCompany();
        $id = $this->postJson('/api/capital', $this->capital())->json('id');
        $data = ['date' => '2026-12-08', 'description' => 'Correction', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/api/journals/'.$id.'/reverse', $data)->assertCreated();
        $this->postJson('/api/journals/'.$id.'/reverse', $data)->assertCreated();
        $this->assertDatabaseCount('journal_entries', 2);
        $this->getJson('/api/dashboard')->assertJsonPath('finance.capital', '0.00');
        $this->postJson('/api/journals/'.$id.'/reverse', [...$data, 'idempotency_key' => (string) Str::uuid()])->assertStatus(409);
        $this->deleteJson('/api/records/journal_entries/'.$id)->assertStatus(405);
    }

    public function test_expense_reduces_cash_and_profit_exactly_once(): void
    {
        $this->setupCompany();
        $this->postJson('/api/capital', $this->capital())->assertCreated();
        $data = ['date' => '2026-12-07', 'description' => 'Test operating cost', 'amount' => '120.35', 'funding_account_id' => $this->account('bank'), 'expense_account_id' => $this->account('operating_expense'), 'idempotency_key' => (string) Str::uuid()];
        $this->postJson('/api/expenses', $data)->assertCreated();
        $this->postJson('/api/expenses', $data)->assertCreated();
        $this->getJson('/api/dashboard')->assertJsonPath('finance.expenses', '120.35')->assertJsonPath('finance.profit', '-120.35');
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('journal_entries', 2);
    }

    public function test_warehouse_role_cannot_access_finance_or_capital(): void
    {
        $this->setupCompany();
        $user = User::create(['name' => 'Warehouse user', 'email' => 'warehouse@example.test', 'password' => 'TestPassword123!', 'company_id' => $this->owner->company_id, 'role_id' => DB::table('roles')->where('name', 'Warehouse Supervisor')->value('id')]);
        $this->actingAs($user)->getJson('/api/records/accounts')->assertForbidden();
        $this->getJson('/api/reports/trial-balance')->assertForbidden();
        $this->getJson('/api/records/journal_entries')->assertForbidden();
        $this->postJson('/api/capital', $this->capital())->assertForbidden();
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('finance', null)->assertJsonPath('recent', []);
        $this->getJson('/api/bootstrap')->assertJsonPath('accounts', []);
    }

    public function test_master_records_are_validated_searched_and_isolated(): void
    {
        $this->setupCompany();
        $id = $this->postJson('/api/records/suppliers', ['name' => 'Real entered supplier', 'email' => 'contact@example.test'])->assertCreated()->json('id');
        $this->getJson('/api/records/suppliers?q=entered')->assertJsonPath('total', 1);
        $this->patchJson('/api/records/suppliers/'.$id, ['name' => 'Renamed supplier', 'active' => false])->assertOk();
        $this->getJson('/api/records/suppliers?active=1')->assertJsonPath('total', 0);
        $this->postJson('/api/records/vehicles', ['name' => 'Truck', 'plate_number' => 'TEST', 'capacity_kg' => '2000'])->assertCreated();
        $this->postJson('/api/records/vehicles', ['name' => 'Truck', 'plate_number' => 'TEST', 'capacity_kg' => '2000'])->assertUnprocessable();
        $this->postJson('/api/records/suppliers', ['name' => 'Invalid', 'email' => 'not-email'])->assertUnprocessable();
    }

    public function test_authentication_and_role_protected_user_creation(): void
    {
        $this->getJson('/api/bootstrap')->assertUnauthorized();
        $this->postJson('/api/login', ['email' => 'owner@example.test', 'password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/login', ['email' => 'owner@example.test', 'password' => 'TestPassword123!'])->assertOk()->assertJsonStructure(['csrf_token', 'user']);
        $this->postJson('/api/logout')->assertOk();
        $this->getJson('/api/bootstrap')->assertUnauthorized();
        $this->setupCompany();
        $this->postJson('/api/users', ['name' => 'Accountant', 'email' => 'accountant@example.test', 'password' => 'AccountantPassword123', 'role_id' => DB::table('roles')->where('name', 'Accountant')->value('id')])->assertCreated();
        $this->getJson('/api/records/users')->assertDontSee('AccountantPassword123')->assertDontSee('password');
    }

    public function test_used_and_system_accounts_cannot_be_reclassified(): void
    {
        $this->setupCompany();
        $id = $this->account('bank');
        $this->patchJson('/api/records/accounts/'.$id, ['code' => '1010', 'name' => 'Bank', 'type' => 'revenue'])->assertUnprocessable();
        $this->assertDatabaseHas('accounts', ['id' => $id, 'type' => 'asset']);
    }

    public function test_report_filter_and_csv_export(): void
    {
        $this->setupCompany();
        $this->postJson('/api/capital', $this->capital())->assertCreated();
        $this->getJson('/api/reports/trial-balance?from=2027-01-01&to=2027-01-31')->assertOk();
        $rows = Accounting::trialBalance($this->owner->company_id, '2027-01-01', '2027-01-31');
        foreach ($rows as $a) {
            $this->assertEquals(0, $a->balance);
        }
        $this->get('/api/reports/trial-balance.csv')->assertOk()->assertDownload('trial-balance.csv');
    }

    public function test_company_scoping_rejects_foreign_accounts_and_records(): void
    {
        $this->setupCompany();
        $other = DB::table('companies')->insertGetId(['name' => 'Other test company', 'created_at' => now(), 'updated_at' => now()]);
        $account = DB::table('accounts')->insertGetId(['company_id' => $other, 'code' => '1000', 'name' => 'Other cash', 'type' => 'asset', 'system_key' => 'cash', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $supplier = DB::table('suppliers')->insertGetId(['company_id' => $other, 'reference' => 'SUP-OTHER', 'name' => 'Other supplier', 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/api/records/suppliers')->assertJsonPath('total', 0);
        $this->patchJson('/api/records/suppliers/'.$supplier, ['name' => 'Unauthorized change'])->assertNotFound();
        $this->postJson('/api/capital', $this->capital(['funding_account_id' => $account]))->assertUnprocessable();
        $this->postJson('/api/records/species', ['name' => 'Entered species', 'company_id' => $other])->assertCreated();
        $this->assertDatabaseHas('species', ['name' => 'Entered species', 'company_id' => $this->owner->company_id]);
    }

    public function test_login_is_rate_limited_and_inactive_users_cannot_authenticate(): void
    {
        $this->owner->update(['active' => false]);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'owner@example.test', 'password' => 'TestPassword123!'])->assertUnprocessable();
        }
        $this->postJson('/api/login', ['email' => 'owner@example.test', 'password' => 'TestPassword123!'])->assertStatus(429);
    }

    public function test_post_requests_require_csrf_outside_test_bypass(): void
    {
        $this->app['env'] = 'local';
        $this->postJson('/api/login', ['email' => 'owner@example.test', 'password' => 'TestPassword123!'])->assertStatus(419);
    }
}
