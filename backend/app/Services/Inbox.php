<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class Inbox
{
    public static function send(int $user, int $company, string $title, string $body, ?string $key = null): void
    {
        DB::table('workspace_notifications')->insertOrIgnore(['company_id' => $company, 'user_id' => $user, 'title' => $title, 'body' => $body, 'event_key' => $key, 'kind' => 'info', 'created_at' => now(), 'updated_at' => now()]);
    }
}
