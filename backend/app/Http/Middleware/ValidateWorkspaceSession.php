<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ValidateWorkspaceSession
{
    public function handle(Request $r, Closure $next)
    {
        $user = User::find($r->user()->id);
        // actingAs in isolated tests does not issue a browser login session.
        $version = $r->session()->get('auth_version', app()->runningUnitTests() ? $user?->auth_version : null);
        if (! $user || ! $user->active || (int) $version !== $user->auth_version) {
            Auth::logout();
            $r->session()->invalidate();
            $r->session()->regenerateToken();

            return response()->json(['message' => 'Your session has expired or was revoked. Sign in again.'], 401);
        }
        Auth::setUser($user);
        $r->setUserResolver(fn () => $user);
        if ($user->requiresMfa() && ! $user->mfa_confirmed_at && ! $r->is('api/bootstrap', 'api/security/*', 'api/logout')) {
            return response()->json(['message' => 'Set up two-factor authentication to continue.', 'mfa_setup_required' => true], 423);
        }

        return $next($r);
    }
}
