<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PostgresConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL and process concurrency.');
        }
        if (! str_ends_with(config('database.connections.pgsql.database'), '_test')) {
            $this->fail('Concurrency tests require a disposable _test database.');
        }
        $this->seed();
        $this->owner = User::create(['name' => 'Concurrent test owner', 'email' => 'concurrency@example.test', 'password' => 'ConcurrentPassword123', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
        $this->actingAs($this->owner)->postJson('/api/onboarding', ['name' => 'Concurrent test', 'address' => 'Test', 'warehouse_name' => 'Test', 'warehouse_address' => 'Test', 'financial_year_month' => 1, 'vat_registered' => false])->assertCreated();
        $this->owner->refresh();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        RefreshDatabaseState::$migrated = false;
    }

    private function payload(string $key): array
    {
        return ['date' => '2026-12-07', 'description' => 'Concurrent test posting', 'idempotency_key' => $key, 'lines' => [['account_id' => DB::table('accounts')->where('system_key', 'bank')->value('id'), 'debit' => '10.00', 'credit' => '0'], ['account_id' => DB::table('accounts')->where('system_key', 'owner_capital')->value('id'), 'debit' => '0', 'credit' => '10.00']]];
    }

    private function worker(array $data): Process
    {
        $c = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => $c['host'], 'DB_PORT' => (string) $c['port'], 'DB_DATABASE' => $c['database'], 'DB_USERNAME' => $c['username'], 'DB_PASSWORD' => $c['password'], 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'REQUIRE_PRIVILEGED_MFA' => 'false'];

        return new Process([PHP_BINARY, base_path('tests/Support/posting-worker.php'), (string) $this->owner->id, base64_encode(json_encode($data))], base_path(), $env, timeout: 30);
    }

    public function test_concurrent_duplicate_submissions_produce_one_journal(): void
    {
        $data = $this->payload((string) Str::uuid());
        $a = $this->worker($data);
        $b = $this->worker($data);
        $a->start();
        $b->start();
        $a->wait();
        $b->wait();
        $this->assertTrue($a->isSuccessful(), $a->getErrorOutput());
        $this->assertTrue($b->isSuccessful(), $b->getErrorOutput());
        $this->assertSame(trim($a->getOutput()), trim($b->getOutput()));
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_entry_lines', 2);
    }

    public function test_concurrent_postings_have_unique_sequential_references(): void
    {
        $workers = [];
        for ($i = 0; $i < 6; $i++) {
            $p = $this->worker($this->payload((string) Str::uuid()));
            $p->start();
            $workers[] = $p;
        }
        foreach ($workers as $p) {
            $p->wait();
            $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());
        }
        $this->assertSame(['JV-000001', 'JV-000002', 'JV-000003', 'JV-000004', 'JV-000005', 'JV-000006'], DB::table('journal_entries')->orderBy('reference')->pluck('reference')->all());
    }
}
