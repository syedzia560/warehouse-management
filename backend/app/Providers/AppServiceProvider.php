<?php

namespace App\Providers;

use App\Contracts\FileStorageGateway;
use App\Services\GoogleDrive\GoogleDriveGateway;
use App\Services\Storage\LocalFileStorageGateway;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FileStorageGateway::class, function ($app) {
            return config('google_drive.driver') === 'google_drive'
                ? $app->make(GoogleDriveGateway::class)
                : $app->make(LocalFileStorageGateway::class);
        });
    }

    public function boot(): void
    {
        ResetPassword::createUrlUsing(fn ($user, $token) => rtrim(config('security.frontend_url'), '/').'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]));
        RateLimiter::for('mfa', fn (Request $r) => Limit::perMinute(5)->by($r->ip().'|'.$r->session()->getId()));
        RateLimiter::for('recovery', fn (Request $r) => [Limit::perMinute(5)->by($r->ip()), Limit::perMinute(2)->by(strtolower((string) $r->input('email')))]);
        RateLimiter::for('login', fn (Request $r) => [Limit::perMinute(5)->by(strtolower((string) $r->input('email')).'|'.$r->ip()), Limit::perMinute(20)->by($r->ip())]);
    }
}
