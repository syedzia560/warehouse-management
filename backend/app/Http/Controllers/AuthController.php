<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\PasswordBytes;
use App\Services\Audit;
use App\Services\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function session(Request $r)
    {
        $user = $r->user();
        if ($user && (! $user->active || (int) $r->session()->get('auth_version', app()->runningUnitTests() ? $user->auth_version : null) !== $user->auth_version)) {
            Auth::logout();
            $r->session()->invalidate();
            $r->session()->regenerateToken();
            $user = null;
        }

        return response()->json(['csrf_token' => csrf_token(), 'user' => $user, 'requires_mfa' => $r->session()->has('mfa_login')]);
    }

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:1024']);
        $user = User::where('email', $d['email'])->where('active', true)->first();
        // A fixed bcrypt hash makes unknown-user attempts perform a password check too.
        $valid = Hash::check($d['password'], $user?->password ?? '$2y$12$cT9VxCNP4WslqIIovhZkYuUEPzV7X5Agwd1nAdzF42VQ0BLPXN0uS');
        if (! $user || ! $valid) {
            throw ValidationException::withMessages(['email' => 'The email or password is incorrect.']);
        }
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();
        if ($user->mfa_confirmed_at) {
            $r->session()->put('mfa_login', ['id' => $user->id, 'version' => $user->auth_version, 'expires' => now()->addMinutes(5)->timestamp]);

            return $this->session($r);
        }
        $this->signIn($r, $user);

        return $this->session($r);
    }

    private function signIn(Request $r, User $user): void
    {
        Auth::login($user);
        $r->setUserResolver(fn () => $user);
        $r->session()->forget('mfa_login');
        $r->session()->regenerate();
        $r->session()->put('auth_version', $user->auth_version);
        Audit::record('login', 'users', $user->id);
    }

    public function challenge(Request $r)
    {
        $d = $r->validate(['code' => 'required|string|max:64']);
        $pending = $r->session()->get('mfa_login');
        abort_unless($pending && $pending['expires'] >= now()->timestamp, 401, 'Verification session expired. Sign in again.');
        $user = DB::transaction(function () use ($d, $pending) {
            $user = User::where('id', $pending['id'])->lockForUpdate()->first();
            abort_unless($user && $user->active && $user->auth_version === $pending['version'] && $user->mfa_confirmed_at, 401, 'Sign in again.');
            Totp::consume($user, $d['code']);

            return $user;
        });
        $this->signIn($r, $user);

        return $this->session($r);
    }

    public function forgot(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:255']);
        abort_if(! app()->runningUnitTests() && in_array(config('mail.default'), ['log', 'array', 'failover']), 503, 'Password recovery email has not been configured. Contact your administrator.');
        abort_if(! app()->runningUnitTests() && config('mail.default') === 'smtp' && ! config('mail.mailers.smtp.host'), 503, 'Password recovery email has not been configured. Contact your administrator.');
        Password::sendResetLink([...$d, 'active' => true]);

        return response()->json(['message' => 'If an active account exists, a password reset link has been requested.']);
    }

    public function reset(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:255', 'token' => 'required|string|max:255', 'password' => ['required', 'confirmed', 'max:72', new PasswordBytes, PasswordRule::min(12)->mixedCase()->numbers()]]);
        $status = DB::transaction(function () use ($d) {
            User::where('email', $d['email'])->where('active', true)->lockForUpdate()->first();

            return Password::reset([...$d, 'active' => true], function (User $user, string $password) {
                DB::transaction(function () use ($user, $password) {
                    $locked = User::whereKey($user->id)->lockForUpdate()->first();
                    $locked->password = $password;
                    $locked->auth_version++;
                    $locked->remember_token = Str::random(60);
                    $locked->save();
                    DB::table('sessions')->where('user_id', $locked->id)->delete();
                    Audit::record('password_reset', 'users', $locked->id, [], $locked->company_id);
                });
            });
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => 'This password reset link is invalid or expired. Request another link.']);
        }

        return response()->json(['message' => 'Password updated. Sign in with your new password and existing second factor.']);
    }

    public function logout(Request $r)
    {
        Audit::record('logout', 'users', $r->user()->id);
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['csrf_token' => csrf_token()]);
    }
}
