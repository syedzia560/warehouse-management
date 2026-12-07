<?php

use App\Models\User;
use App\Services\Accounting;
use Illuminate\Contracts\Console\Kernel;

// Disposable PostgreSQL test worker. Never a public endpoint.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(config('database.connections.pgsql.database'), '_test')) {
    throw new RuntimeException('Concurrency worker requires a disposable _test database.');
}
$user = User::findOrFail((int) $argv[1]);
auth()->setUser($user);
$payload = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
echo Accounting::post($user->company_id, $payload);
