<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PostgresIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL triggers.');
        }
    }

    private function entry(): int
    {
        $this->seed();
        $u = User::create(['name' => 'Test owner', 'email' => 'postgres@example.test', 'password' => 'TestPassword123!', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
        $this->actingAs($u)->postJson('/api/onboarding', ['name' => 'Postgres test', 'address' => 'Test', 'warehouse_name' => 'Test', 'warehouse_address' => 'Test', 'financial_year_month' => 1, 'vat_registered' => false])->assertCreated();

        return $this->postJson('/api/capital', ['date' => '2026-12-07', 'description' => 'Test', 'kind' => 'contribution', 'amount' => '100.00', 'funding_account_id' => DB::table('accounts')->where('system_key', 'bank')->value('id'), 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('id');
    }

    public function test_posted_journals_cannot_be_changed_by_direct_sql(): void
    {
        $id = $this->entry();
        $this->expectException(QueryException::class);
        DB::table('journal_entries')->where('id', $id)->update(['description' => 'Tampered']);
    }

    public function test_unbalanced_journals_are_rejected_by_deferred_constraint(): void
    {
        $id = $this->entry();
        $this->expectException(QueryException::class);
        DB::table('journal_entry_lines')->insert(['journal_entry_id' => $id, 'account_id' => DB::table('accounts')->where('system_key', 'bank')->value('id'), 'debit' => '1', 'credit' => '0']);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }
}
