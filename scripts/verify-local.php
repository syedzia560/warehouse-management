<?php

// This command never resets an existing application database.
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
require $root.'/backend/vendor/autoload.php';
$local = is_file($root.'/backend/.env') ? Dotenv\Dotenv::parse(file_get_contents($root.'/backend/.env')) : [];
$socket = $root.'/.runtime/postgres-socket';
$isolatedCluster = file_exists($socket.'/.s.PGSQL.55432');
$host = getenv('PGHOST') ?: ($isolatedCluster ? $socket : ($local['DB_HOST'] ?? '127.0.0.1'));
$port = getenv('PGPORT') ?: ($isolatedCluster ? '55432' : ($local['DB_PORT'] ?? '5432'));
$user = getenv('PGUSER') ?: ($isolatedCluster ? 'hides_local_admin' : ($local['DB_USERNAME'] ?? 'postgres'));
$password = getenv('PGPASSWORD') !== false ? getenv('PGPASSWORD') : ($isolatedCluster ? '' : ($local['DB_PASSWORD'] ?? ''));
try {
    $pdo = new PDO('pgsql:host='.$host.';port='.$port.';dbname=postgres', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fwrite(STDERR, "Cannot connect to the PostgreSQL admin database. Set PGHOST/PGPORT/PGUSER/PGPASSWORD for a role allowed to create disposable databases. No database was changed.\n");
    exit(1);
}
$prefix = 'hides_verify_'.bin2hex(random_bytes(6));
$databases = [];
$env = ['APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'DB_CONNECTION' => 'pgsql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $password, 'DB_URL' => '', 'SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'REQUIRE_PRIVILEGED_MFA' => 'false', 'PHP_BINARY' => PHP_BINARY, 'APP_CONFIG_CACHE' => sys_get_temp_dir().'/'.$prefix.'-config.php'];
$run = function (array $command, string $cwd, array $overrides = []) use ($env) {
    $process = new Process($command, $cwd, [...$env, ...$overrides]);
    $process->setTimeout(600);
    $process->mustRun(fn ($type, $output) => print ($output));
};
try {
    $test = $prefix.'_test';
    $pdo->exec('CREATE DATABASE "'.$test.'"');
    $databases[] = $test;
    $run([PHP_BINARY, 'vendor/bin/phpunit'], $root.'/backend', ['DB_DATABASE' => $test]);
    $run(['npm', 'run', 'build'], $root.'/frontend');
    if (in_array('--browser', $argv, true)) {
        $browser = $prefix.'_e2e';
        $pdo->exec('CREATE DATABASE "'.$browser.'"');
        $databases[] = $browser;
        $browserEnv = ['DB_DATABASE' => $browser, 'REQUIRE_PRIVILEGED_MFA' => 'true', 'E2E_WEB_PORT' => getenv('E2E_WEB_PORT') ?: '5188', 'E2E_API_PORT' => getenv('E2E_API_PORT') ?: '8188'];
        $run([PHP_BINARY, 'artisan', 'migrate', '--seed', '--force'], $root.'/backend', $browserEnv);
        $run([PHP_BINARY, 'tests/Support/browser-owner.php'], $root.'/backend', $browserEnv);
        $run(['npm', 'run', 'test:e2e'], $root.'/frontend', $browserEnv);
    }
    echo "Verification passed on disposable databases. Existing application data was untouched.\n";
} finally {
    foreach (array_reverse($databases) as $database) {
        $pdo->exec('DROP DATABASE "'.$database.'" WITH (FORCE)');
    }
}
