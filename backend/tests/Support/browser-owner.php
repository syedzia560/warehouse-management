<?php

use App\Models\User;
use App\Services\Totp;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'pgsql' || ! str_ends_with(config('database.connections.pgsql.database'), '_e2e')) {
    throw new RuntimeException('Browser fixtures require an isolated PostgreSQL _e2e database.');
}
if (User::exists()) {
    throw new RuntimeException('Browser database must be empty.');
}
$u = User::create(['name' => 'Browser Test Owner', 'email' => 'owner@browser.test', 'password' => 'BrowserTest123456!', 'role_id' => DB::table('roles')->where('name', 'Owner')->value('id')]);
$u->mfa_secret = Totp::encode('12345678901234567890');
$u->mfa_confirmed_at = now();
$u->save();
