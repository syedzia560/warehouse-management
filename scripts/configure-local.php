<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

// Run by setup-local.sh on the user's Mac; never a web endpoint.
$root = dirname(__DIR__);
require $root.'/backend/vendor/autoload.php';
if (($argv[1] ?? '') === '--has-owner') {
    $app = require $root.'/backend/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    exit(User::exists() ? 0 : 1);
}
$socket = $argv[1] ?? throw new RuntimeException('Missing project PostgreSQL socket.');
$port = 55432;
$path = $root.'/backend/.env';
$text = file_exists($path) ? file_get_contents($path) : file_get_contents($root.'/backend/.env.example');
$env = Dotenv\Dotenv::parse($text);
if (($env['APP_ENV'] ?? 'local') !== 'local') {
    throw new RuntimeException('Local setup refuses to modify a non-local environment.');
}
$password = (($env['DB_PORT'] ?? '') === (string) $port && ! empty($env['DB_PASSWORD']))
    ? $env['DB_PASSWORD'] : bin2hex(random_bytes(24));
$pdo = new PDO('pgsql:host='.$socket.';port='.$port.';dbname=postgres', 'hides_local_admin', null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$exists = $pdo->query("SELECT 1 FROM pg_roles WHERE rolname = 'hides'")->fetchColumn();
$pdo->exec(($exists ? 'ALTER' : 'CREATE').' ROLE hides LOGIN PASSWORD '.$pdo->quote($password));
if (! $pdo->query("SELECT 1 FROM pg_database WHERE datname = 'hides_erp'")->fetchColumn()) {
    $pdo->exec('CREATE DATABASE hides_erp OWNER hides ENCODING \'UTF8\'');
}
$values = [
    'APP_ENV' => 'local', 'APP_URL' => 'http://127.0.0.1:8000',
    'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $port,
    'DB_DATABASE' => 'hides_erp', 'DB_USERNAME' => 'hides', 'DB_PASSWORD' => $password,
    'SESSION_DRIVER' => 'database', 'SESSION_ENCRYPT' => 'true',
    'FRONTEND_URL' => 'http://127.0.0.1:5173', 'REQUIRE_PRIVILEGED_MFA' => 'false',
];
if (empty($env['APP_KEY'])) {
    $values['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
}
foreach ($values as $key => $value) {
    $line = $key.'="'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
    $text = preg_match($pattern, $text) ? preg_replace_callback($pattern, fn () => $line, $text) : rtrim($text)."\n".$line."\n";
}
$temp = tempnam(dirname($path), '.local-env-');
try {
    chmod($temp, 0600);
    if (file_put_contents($temp, $text) === false || ! rename($temp, $path)) {
        throw new RuntimeException('Could not save the local environment.');
    }
} finally {
    if (file_exists($temp)) {
        unlink($temp);
    }
}
echo "Configured the isolated project database on port 55432. Existing application key preserved.\n";
