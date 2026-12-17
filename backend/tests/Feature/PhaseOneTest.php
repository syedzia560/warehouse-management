<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Numbering;
use App\Services\Totp;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->owner = User::create(['name' => 'Test Owner', 'email' => 'owner@example.test', 'password' => 'TestPassword123!', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
        $this->actingAs($this->owner)->postJson('/api/onboarding', ['name' => 'Test company', 'address' => 'Test address', 'warehouse_name' => 'Test warehouse', 'warehouse_address' => 'Test warehouse address', 'financial_year_month' => 1, 'vat_registered' => false])->assertCreated();
        $this->owner->refresh();
    }

    private function newUser(string $role = 'Accountant'): User
    {
        return User::create(['name' => 'Test employee', 'email' => 'employee@example.test', 'password' => 'EmployeePassword123', 'role_id' => DB::table('roles')->where('name', $role)->value('id'), 'company_id' => $this->owner->company_id]);
    }

    private function enableMfa(User $user): string
    {
        $secret = Totp::secret();
        $user->mfa_secret = $secret;
        $user->mfa_confirmed_at = now();
        $user->save();

        return $secret;
    }

    private function login(User $user, string $password = 'EmployeePassword123')
    {
        return $this->postJson('/api/login', ['email' => $user->email, 'password' => $password]);
    }

    public function test_totp_matches_rfc6238_sha1_reference_vectors(): void
    {
        $secret = Totp::encode('12345678901234567890');
        foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'] as $time => $expected) {
            $this->assertSame($expected, Totp::code($secret, intdiv($time, 30), 8));
        }
    }

    public function test_privileged_mfa_enrollment_blocks_business_until_confirmed_and_encrypts_secret(): void
    {
        config(['security.mfa_enabled' => true, 'security.require_privileged_mfa' => true]);
        $this->getJson('/api/bootstrap')->assertOk()->assertJsonPath('mfa_setup_required', true)->assertJsonPath('company', null)->assertJsonPath('accounts', []);
        $this->getJson('/api/dashboard')->assertStatus(423);
        $this->getJson('/api/security/mfa')->assertOk()->assertJsonPath('required', true);
        $this->postJson('/api/security/mfa/enroll', ['password' => 'Wrong'])->assertUnprocessable();
        $secret = $this->postJson('/api/security/mfa/enroll', ['password' => 'TestPassword123!'])->assertOk()->json('secret');
        $code = Totp::code($secret, intdiv(now()->timestamp, 30));
        $codes = $this->postJson('/api/security/mfa/confirm', ['code' => $code])->assertOk()->json('recovery_codes');
        $this->assertCount(10, $codes);
        $this->assertNotSame($secret, DB::table('users')->where('id', $this->owner->id)->value('mfa_secret'));
        $this->assertSame($secret, $this->owner->fresh()->mfa_secret);
        $this->getJson('/api/dashboard')->assertOk();
        $this->getJson('/api/session')->assertDontSee($secret)->assertDontSee($codes[0])->assertDontSee('mfa_recovery_hashes');
    }

    public function test_mfa_login_does_not_authenticate_until_challenge_and_rejects_replayed_code(): void
    {
        config(['security.mfa_enabled' => true]);
        $u = $this->newUser();
        $secret = $this->enableMfa($u);
        $code = Totp::code($secret, intdiv(now()->timestamp, 30));
        $this->postJson('/api/logout')->assertOk();
        $this->login($u)->assertOk()->assertJsonPath('requires_mfa', true)->assertJsonPath('user', null);
        $this->getJson('/api/bootstrap')->assertUnauthorized();
        $this->postJson('/api/login/mfa', ['code' => 'invalid'])->assertUnprocessable();
        $this->postJson('/api/login/mfa', ['code' => $code])->assertOk()->assertJsonPath('user.email', $u->email);
        $this->postJson('/api/logout')->assertOk();
        $this->login($u)->assertOk();
        $this->postJson('/api/login/mfa', ['code' => $code])->assertUnprocessable();
        $this->travel(31)->seconds();
        $this->postJson('/api/login/mfa', ['code' => Totp::code($secret, intdiv(now()->timestamp, 30))])->assertOk();
    }

    public function test_recovery_code_is_single_use_and_pending_challenge_expires(): void
    {
        config(['security.mfa_enabled' => true]);
        $u = $this->newUser();
        $this->enableMfa($u);
        $u->mfa_recovery_hashes = [hash('sha256', 'single-use-recovery')];
        $u->save();
        $this->postJson('/api/logout');
        $this->login($u);
        $this->postJson('/api/login/mfa', ['code' => 'single-use-recovery'])->assertOk();
        $this->assertSame([], $u->fresh()->mfa_recovery_hashes);
        $this->postJson('/api/logout');
        $this->login($u);
        $this->postJson('/api/login/mfa', ['code' => 'single-use-recovery'])->assertUnprocessable();
        $this->travel(6)->minutes();
        $this->postJson('/api/login/mfa', ['code' => '123456'])->assertUnauthorized();
    }

    public function test_user_deactivation_and_role_changes_revoke_stale_sessions(): void
    {
        $u = $this->newUser();
        $this->actingAs($u)->withSession(['auth_version' => 1])->getJson('/api/dashboard')->assertOk();
        $this->actingAs($this->owner)->patchJson('/api/users/'.$u->id, ['name' => $u->name, 'email' => $u->email, 'role_id' => $u->role_id, 'active' => false])->assertOk();
        $this->actingAs($u)->withSession(['auth_version' => 1])->getJson('/api/dashboard')->assertUnauthorized();
        $this->login($u)->assertUnprocessable();
        $this->actingAs($this->owner)->withSession(['auth_version' => 1])->patchJson('/api/users/'.$u->id, ['name' => $u->name, 'email' => $u->email, 'role_id' => DB::table('roles')->where('name', 'Driver')->value('id'), 'active' => true])->assertOk();
        $this->actingAs($u->fresh())->withSession(['auth_version' => 1])->getJson('/api/dashboard')->assertUnauthorized();
    }

    public function test_admin_can_optionally_reset_user_password_without_blanking_it_when_omitted(): void
    {
        $u = $this->newUser();
        $this->actingAs($this->owner)->patchJson('/api/users/'.$u->id, [
            'name' => $u->name,
            'email' => $u->email,
            'role_id' => $u->role_id,
            'active' => true,
            'password' => '',
        ])->assertOk();
        $this->postJson('/api/logout')->assertOk();
        $this->login($u, 'EmployeePassword123')->assertOk();

        $this->postJson('/api/logout')->assertOk();
        $this->actingAs($this->owner)->patchJson('/api/users/'.$u->id, [
            'name' => $u->name,
            'email' => $u->email,
            'role_id' => $u->role_id,
            'active' => true,
            'password' => 'NewSecret123',
        ])->assertOk();
        $this->postJson('/api/logout')->assertOk();
        $this->login($u, 'EmployeePassword123')->assertUnprocessable();
        $this->login($u, 'NewSecret123')->assertOk();
    }

    public function test_self_deactivation_and_last_owner_removal_are_prevented(): void
    {
        $this->patchJson('/api/users/'.$this->owner->id, ['name' => $this->owner->name, 'email' => $this->owner->email, 'role_id' => $this->owner->role_id, 'active' => false])->assertStatus(409);
        $u = $this->newUser();
        $role = $this->postJson('/api/roles', ['name' => 'User manager', 'permissions' => ['dashboard.view', 'users.manage']])->assertCreated()->json('id');
        $u->role_id = $role;
        $u->save();
        $this->actingAs($u)->patchJson('/api/users/'.$this->owner->id, ['name' => $this->owner->name, 'email' => $this->owner->email, 'role_id' => $this->owner->role_id, 'active' => false])->assertStatus(409);
    }

    public function test_custom_roles_are_enforced_and_default_roles_are_protected(): void
    {
        $role = $this->postJson('/api/roles', ['name' => 'Read-only partners', 'permissions' => ['dashboard.view', 'masters.view']])->assertCreated()->json('id');
        $u = $this->newUser();
        $u->role_id = $role;
        $u->save();
        $this->actingAs($u)->getJson('/api/records/suppliers')->assertOk();
        $this->postJson('/api/records/suppliers', ['name' => 'Denied'])->assertForbidden();
        $this->getJson('/api/roles')->assertForbidden();
        $this->actingAs($this->owner)->withSession(['auth_version' => 1])->patchJson('/api/roles/'.$role, ['name' => 'Only dashboard', 'permissions' => ['dashboard.view']])->assertOk();
        $this->actingAs($u)->withSession(['auth_version' => 1])->getJson('/api/records/suppliers')->assertUnauthorized();
        $this->actingAs($this->owner)->withSession(['auth_version' => 1])->patchJson('/api/roles/'.$this->owner->role_id, ['name' => 'Change owner', 'permissions' => ['dashboard.view']])->assertNotFound();
        $this->postJson('/api/roles', ['name' => 'Unknown permissions', 'permissions' => ['dashboard.view', 'unknown.manage']])->assertUnprocessable();
    }

    public function test_password_reset_uses_single_use_broker_tokens_and_revokes_sessions(): void
    {
        Notification::fake();
        $u = $this->newUser();
        $secret = $this->enableMfa($u);
        $this->postJson('/api/forgot-password', ['email' => $u->email])->assertOk();
        Notification::assertSentTo($u, ResetPassword::class);
        $token = Password::createToken($u);
        $payload = ['email' => $u->email, 'token' => $token, 'password' => 'ReplacementPassword123!', 'password_confirmation' => 'ReplacementPassword123!'];
        $this->postJson('/api/reset-password', $payload)->assertOk();
        $this->assertTrue(Hash::check($payload['password'], $u->fresh()->password));
        $this->assertSame(2, $u->fresh()->auth_version);
        $this->assertSame($secret, $u->fresh()->mfa_secret);
        $this->travel(61)->seconds();
        $this->postJson('/api/reset-password', $payload)->assertUnprocessable();
        $this->actingAs($u->fresh())->withSession(['auth_version' => 1])->getJson('/api/dashboard')->assertUnauthorized();
    }

    public function test_password_recovery_is_generic_for_unknown_email(): void
    {
        Notification::fake();
        $known = $this->postJson('/api/forgot-password', ['email' => $this->owner->email])->assertOk()->json('message');
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'unknown@example.test'])->assertOk()->json('message');
        $this->assertSame($known, $unknown);
    }

    public function test_settings_validation_and_numbering_preserve_existing_counters(): void
    {
        $d = ['name' => 'Updated company', 'address' => 'Updated address', 'financial_year_month' => 4, 'vat_registered' => false];
        $this->patchJson('/api/settings', $d)->assertOk();
        $this->getJson('/api/settings')->assertJsonPath('company.name', 'Updated company');
        $this->patchJson('/api/settings', [...$d, 'vat_registered' => true, 'trn' => 'invalid'])->assertUnprocessable();
        $this->assertSame('JV-000001', DB::transaction(fn () => Numbering::next($this->owner->company_id, 'JV')));
        $this->putJson('/api/settings/numbering/JV', ['prefix' => 'JOURNAL', 'padding' => 4])->assertOk();
        $this->assertSame('JOURNAL-0002', DB::transaction(fn () => Numbering::next($this->owner->company_id, 'JV')));
        $this->putJson('/api/settings/numbering/INV', ['prefix' => 'JOURNAL', 'padding' => 4])->assertUnprocessable();
    }

    public function test_currency_rates_are_historical_and_cannot_be_overwritten(): void
    {
        $id = $this->postJson('/api/settings/currencies', ['code' => 'USD', 'name' => 'US Dollar'])->assertCreated()->json('id');
        $d = ['currency_id' => $id, 'date' => '2026-12-07', 'aed_per_unit' => '3.67250000'];
        $this->postJson('/api/settings/exchange-rates', $d)->assertCreated();
        $this->postJson('/api/settings/exchange-rates', [...$d, 'aed_per_unit' => '4'])->assertStatus(409);
        $this->postJson('/api/settings/exchange-rates', [...$d, 'date' => '2026-12-08', 'aed_per_unit' => '-1'])->assertUnprocessable();
        $this->assertDatabaseCount('exchange_rates', 1);
    }

    public function test_logo_is_private_reencoded_and_rejects_svg(): void
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->image('logo.png', 64, 64);
        $this->post('/api/settings/logo', ['logo' => $file], ['Accept' => 'application/json'])->assertOk();
        $path = DB::table('companies')->where('id', $this->owner->company_id)->value('logo_path');
        Storage::disk('local')->assertExists($path);
        $this->get('/api/company/logo')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->post('/api/settings/logo', ['logo' => UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_master_data_is_configurable_and_restricted_by_permissions(): void
    {
        $id = $this->postJson('/api/master-data/grade', ['code' => 'A', 'name' => 'Grade A', 'active' => true])->assertCreated()->json('id');
        $this->patchJson('/api/master-data/grade/'.$id, ['code' => 'A', 'name' => 'Premium', 'active' => false])->assertOk();
        $this->getJson('/api/master-data/grade?q=Premium')->assertJsonPath('total', 1);
        $this->getJson('/api/master-data/arbitrary')->assertNotFound();
        $u = $this->newUser('Driver');
        $this->actingAs($u)->postJson('/api/master-data/grade', ['code' => 'B', 'name' => 'Grade B', 'active' => true])->assertForbidden();
    }

    public function test_search_never_exposes_financial_records_to_warehouse_role(): void
    {
        $this->postJson('/api/records/suppliers', ['name' => 'UniquePartner'])->assertCreated();
        $u = $this->newUser('Warehouse Supervisor');
        $this->actingAs($u)->getJson('/api/search?q=UniquePartner')->assertOk()->assertJsonPath('data.0.page', 'suppliers');
        $this->getJson('/api/search?q=Bank')->assertOk()->assertJsonPath('data', []);
    }

    public function test_notifications_are_personal_and_mark_read_is_idempotent(): void
    {
        $n = $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unread', 1)->json('items.data.0.id');
        $this->postJson('/api/notifications/'.$n.'/read')->assertOk();
        $this->postJson('/api/notifications/'.$n.'/read')->assertOk();
        $this->getJson('/api/notifications')->assertJsonPath('unread', 0);
        $u = $this->newUser();
        $this->actingAs($u)->postJson('/api/notifications/'.$n.'/read')->assertNotFound();
        $this->getJson('/api/notifications')->assertJsonPath('items.data', []);
    }

    public function test_revoke_other_sessions_preserves_current_version(): void
    {
        $u = $this->newUser();
        $this->actingAs($u)->postJson('/api/security/sessions/revoke', ['password' => 'EmployeePassword123'])->assertOk();
        $this->assertSame(2, $u->fresh()->auth_version);
        $this->getJson('/api/dashboard')->assertOk();
    }

    public function test_granular_create_edit_and_export_permissions_are_enforced(): void
    {
        $role = $this->postJson('/api/roles', ['name' => 'Creator only', 'permissions' => ['dashboard.view', 'masters.view', 'masters.create', 'finance.view']])->assertCreated()->json('id');
        $u = $this->newUser();
        $u->role_id = $role;
        $u->save();
        $this->actingAs($u)->getJson('/api/bootstrap')->assertJsonFragment(['masters.create']);
        $id = $this->postJson('/api/records/suppliers', ['name' => 'Allowed creation'])->assertCreated()->json('id');
        $this->patchJson('/api/records/suppliers/'.$id, ['name' => 'Denied edit'])->assertForbidden();
        $this->getJson('/api/reports/trial-balance')->assertOk();
        $this->getJson('/api/reports/trial-balance.csv')->assertForbidden();
    }

    public function test_pending_mfa_login_is_invalid_after_account_revocation(): void
    {
        config(['security.mfa_enabled' => true]);
        $u = $this->newUser();
        $secret = $this->enableMfa($u);
        $this->postJson('/api/logout');
        $this->login($u)->assertOk();
        $u->auth_version++;
        $u->save();
        $this->postJson('/api/login/mfa', ['code' => Totp::code($secret, intdiv(now()->timestamp, 30))])->assertUnauthorized();
    }

    public function test_password_byte_limit_rejects_excessive_unicode_before_hashing(): void
    {
        $password = 'ABC123'.str_repeat('界', 23);
        $this->postJson('/api/users', ['name' => 'Unicode password test', 'email' => 'unicode@example.test', 'role_id' => $this->owner->role_id, 'password' => $password])->assertUnprocessable();
    }

    public function test_regenerating_recovery_codes_requires_password_and_second_factor(): void
    {
        $secret = $this->enableMfa($this->owner);
        $old = 'previous-recovery';
        $this->owner->mfa_recovery_hashes = [hash('sha256', $old)];
        $this->owner->save();
        $this->postJson('/api/security/mfa/recovery', ['password' => 'wrong', 'code' => $old])->assertUnprocessable();
        $codes = $this->postJson('/api/security/mfa/recovery', ['password' => 'TestPassword123!', 'code' => Totp::code($secret, intdiv(now()->timestamp, 30))])->assertOk()->json('recovery_codes');
        $this->assertCount(10, $codes);
        $this->assertNotContains(hash('sha256', $old), $this->owner->fresh()->mfa_recovery_hashes);
        $this->assertNotContains($codes[0], $this->owner->fresh()->mfa_recovery_hashes);
    }

    public function test_global_search_is_case_insensitive(): void
    {
        $this->postJson('/api/records/suppliers', ['name' => 'MixedCase Partner'])->assertCreated();
        $this->getJson('/api/search?q=mixedcase')->assertOk()->assertJsonPath('data.0.title', 'MixedCase Partner');
    }

    public function test_optional_mfa_does_not_interrupt_local_workspace_access(): void
    {
        config(['security.require_privileged_mfa' => false]);
        $this->getJson('/api/bootstrap')->assertOk()->assertJsonPath('mfa_setup_required', false)->assertJsonPath('company.name', 'Test company');
        $this->getJson('/api/dashboard')->assertOk();
        $this->getJson('/api/security/mfa')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('required', false);
    }

    public function test_mfa_is_disabled_by_default_even_if_user_has_existing_mfa(): void
    {
        config(['security.require_privileged_mfa' => true]);
        $u = $this->newUser();
        $this->enableMfa($u);
        $this->postJson('/api/logout')->assertOk();
        $this->login($u)->assertOk()->assertJsonPath('requires_mfa', false)->assertJsonPath('user.email', $u->email);
        $this->getJson('/api/bootstrap')->assertOk()->assertJsonPath('mfa_setup_required', false);
    }

    public function test_simple_six_character_password_is_accepted_when_creating_user(): void
    {
        $this->postJson('/api/users', [
            'name' => 'Simple user',
            'email' => 'simpleuser@example.test',
            'role_id' => $this->owner->role_id,
            'password' => 'simple',
        ])->assertCreated();

        $this->postJson('/api/users', [
            'name' => 'Too short user',
            'email' => 'shortuser@example.test',
            'role_id' => $this->owner->role_id,
            'password' => 'short',
        ])->assertUnprocessable();
    }
}
