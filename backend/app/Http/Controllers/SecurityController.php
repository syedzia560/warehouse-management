<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use App\Services\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SecurityController extends Controller
{
    public function show(Request $r)
    {
        return response()->json(['enabled' => (bool) $r->user()->mfa_confirmed_at, 'required' => $r->user()->requiresMfa(), 'recovery_codes_remaining' => count($r->user()->mfa_recovery_hashes ?? [])]);
    }

    public function enroll(Request $r)
    {
        $r->validate(['password' => 'required|current_password']);
        abort_if($r->user()->mfa_confirmed_at, 409, 'Two-factor authentication is already enabled.');
        $secret = Totp::secret();
        $r->session()->put('mfa_enrollment', ['secret' => $secret, 'expires' => now()->addMinutes(10)->timestamp]);

        return response()->json(['secret' => $secret, 'uri' => 'otpauth://totp/'.rawurlencode('Warehouse Management:'.$r->user()->email).'?secret='.$secret.'&issuer=Warehouse%20Management&algorithm=SHA1&digits=6&period=30']);
    }

    public function confirm(Request $r)
    {
        $r->validate(['code' => 'required|digits:6']);
        $enrollment = $r->session()->get('mfa_enrollment');
        abort_unless($enrollment && $enrollment['expires'] >= now()->timestamp, 409, 'Start two-factor setup again.');
        $counter = Totp::counter($enrollment['secret'], $r->input('code'));
        if ($counter === null) {
            throw ValidationException::withMessages(['code' => 'The authenticator code is invalid or expired.']);
        }
        $codes = Totp::recoveryCodes();
        DB::transaction(function () use ($r, $enrollment, $counter, $codes) {
            $u = User::whereKey($r->user()->id)->lockForUpdate()->first();
            abort_if($u->mfa_confirmed_at, 409, 'Two-factor authentication is already enabled.');
            $u->mfa_secret = $enrollment['secret'];
            $u->mfa_confirmed_at = now();
            $u->mfa_last_counter = $counter;
            $u->mfa_recovery_hashes = array_map(fn ($c) => hash('sha256', $c), $codes);
            $u->auth_version++;
            $u->save();
            $r->session()->put('auth_version', $u->auth_version);
            DB::table('sessions')->where('user_id', $u->id)->where('id', '!=', $r->session()->getId())->delete();
            Audit::record('mfa_enabled', 'users', $u->id);
        });
        $r->session()->forget('mfa_enrollment');

        return response()->json(['recovery_codes' => $codes]);
    }

    public function recovery(Request $r)
    {
        $r->validate(['password' => 'required|current_password', 'code' => 'required|string|max:64']);
        $codes = Totp::recoveryCodes();
        DB::transaction(function () use ($r, $codes) {
            $u = User::whereKey($r->user()->id)->lockForUpdate()->first();
            abort_unless($u->mfa_confirmed_at, 409, 'Enable two-factor authentication first.');
            Totp::consume($u, $r->input('code'));
            $u->mfa_recovery_hashes = array_map(fn ($c) => hash('sha256', $c), $codes);
            $u->save();
            Audit::record('recovery_codes_regenerated', 'users', $u->id);
        });

        return response()->json(['recovery_codes' => $codes]);
    }

    public function revoke(Request $r)
    {
        $r->validate(['password' => 'required|current_password']);
        DB::transaction(function () use ($r) {
            $u = User::whereKey($r->user()->id)->lockForUpdate()->first();
            $u->auth_version++;
            $u->save();
            $r->session()->put('auth_version', $u->auth_version);
            DB::table('sessions')->where('user_id', $u->id)->where('id', '!=', $r->session()->getId())->delete();
            Audit::record('other_sessions_revoked', 'users', $u->id);
        });

        return response()->json(['message' => 'Other sessions revoked.']);
    }
}
