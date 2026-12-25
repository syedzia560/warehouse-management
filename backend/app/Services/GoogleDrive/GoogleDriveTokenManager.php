<?php

namespace App\Services\GoogleDrive;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleDriveTokenManager
{
    private const CACHE_KEY = 'google_drive.oauth_access_token';

    public function accessToken(): string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $clientId = trim((string) config('google_drive.client_id'));
        $clientSecret = trim((string) config('google_drive.client_secret'));
        $refreshToken = trim((string) config('google_drive.refresh_token'));

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            throw new RuntimeException('Google Drive OAuth credentials are not configured.');
        }

        $response = Http::asForm()
            ->timeout(20)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Failed to refresh Google Drive access token (HTTP '.$response->status().').');
        }

        $token = (string) $response->json('access_token', '');
        if ($token === '') {
            throw new RuntimeException('Google Drive token response did not contain an access token.');
        }

        $expiresIn = (int) $response->json('expires_in', 3600);
        Cache::put(self::CACHE_KEY, $token, max(60, $expiresIn - 120));

        return $token;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
