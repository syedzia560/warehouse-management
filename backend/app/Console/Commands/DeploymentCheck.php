<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;

class DeploymentCheck extends Command
{
    protected $signature = 'hides:deployment-check {--production : Include production launch policy checks}';

    protected $description = 'Check database/schema and launch configuration without exposing credentials or sending email';

    public function handle(): int
    {
        $checks = [];
        $add = function ($name, $ok, $detail) use (&$checks) {
            $checks[] = [$name, $ok ? 'PASS' : 'FAIL', $detail];
        };
        try {
            DB::connection()->getPdo();
            $add('Database', true, 'Connected');
            $add('Migrations', Schema::hasTable('data_imports') && Schema::hasTable('simple_deliveries') && Schema::hasTable('simple_events'), 'Import and simple delivery schema required');
        } catch (\Throwable) {
            $add('Database', false, 'Connection unavailable; verify deployment secrets and network.');
        }
        $add('Application key', is_string(config('app.key')) && str_starts_with(config('app.key'), 'base64:') && strlen((string) base64_decode(substr(config('app.key'), 7), true)) === 32, '32-byte encryption key; preserve it separately from backups.');
        if ($this->option('production')) {
            $add('Environment', app()->environment('production') && ! config('app.debug'), 'Production mode, debug disabled.');
            $add('HTTPS', str_starts_with((string) config('app.url'), 'https://') && config('session.secure'), 'HTTPS APP_URL and secure cookies required.');
            $add('MFA', config('security.mfa_enabled') ? (bool) config('security.require_privileged_mfa') : true, config('security.mfa_enabled') ? 'Privileged MFA enabled.' : 'Two-factor authentication disabled by configuration.');
            $add('Sessions', config('session.driver') === 'database' && config('session.encrypt'), 'Database sessions encrypted.');
            $add('SMTP', config('mail.default') === 'smtp' && (bool) config('mail.mailers.smtp.host') && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL), 'Configuration only; verify actual reset delivery separately.');
            $add('Backup client', (bool) (new ExecutableFinder)->find('pg_dump'), 'pg_dump available on PATH.');
            $add('Scheduled backups', (bool) config('operations.backup_enabled'), 'Also provision scheduler, encrypted offsite retention and a verified restore drill.');
        }
        $this->table(['Check', 'Status', 'Requirement'], $checks);
        $this->line('This check sends no messages and does not certify external services, payroll law, hardware or authority integrations.');

        return collect($checks)->contains(fn ($check) => $check[1] === 'FAIL') ? 1 : 0;
    }
}
