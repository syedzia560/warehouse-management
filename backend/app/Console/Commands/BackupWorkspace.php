<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class BackupWorkspace extends Command
{
    protected $signature = 'hides:backup {--directory= : Destination directory; defaults to private storage backups}';

    protected $description = 'Create a PostgreSQL dump and private-document archive with SHA256 manifest';

    public function handle(): int
    {
        if (config('database.default') !== 'pgsql') {
            $this->error('This backup command requires PostgreSQL.');

            return 1;
        }
        $base = $this->option('directory') ?: storage_path('app/private/backups');
        $dir = rtrim($base, '/').'/'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3));
        if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
            $this->error('Cannot create backup directory.');

            return 1;
        }
        $db = config('database.connections.pgsql');
        $process = new Process(['pg_dump', '--format=custom', '--no-password', '--host='.$db['host'], '--port='.$db['port'], '--username='.$db['username'], '--file='.$dir.'/database.dump', $db['database']], null, ['PGPASSWORD' => $db['password']]);
        $process->setTimeout(600);
        try {
            $process->mustRun();
            chmod($dir.'/database.dump', 0600);
            $zip = new \ZipArchive;
            if ($zip->open($dir.'/private-documents.zip', \ZipArchive::CREATE) !== true) {
                throw new \RuntimeException('Archive creation failed.');
            }
            $root = storage_path('app/private');
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $relative = substr($file->getPathname(), strlen($root) + 1);
                if ($file->isFile() && ! $file->isLink() && ! str_starts_with($relative, 'backups/') && ! str_starts_with($file->getPathname(), $dir.'/')) {
                    $zip->addFile($file->getPathname(), $relative);
                }
            }
            $zip->close();
            chmod($dir.'/private-documents.zip', 0600);
            file_put_contents($dir.'/manifest.json', json_encode(['created_at' => now()->toIso8601String(), 'database_sha256' => hash_file('sha256', $dir.'/database.dump'), 'documents_sha256' => hash_file('sha256', $dir.'/private-documents.zip'), 'note' => 'Retain the application encryption key separately; it is required to restore encrypted records.'], JSON_PRETTY_PRINT));
            chmod($dir.'/manifest.json', 0600);
            $this->info('Backup created: '.$dir);

            return 0;
        } catch (\Throwable $e) {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }rmdir($dir);
            $this->error('Backup failed. Check PostgreSQL client availability and database connectivity. No complete backup was created.');

            return 1;
        }
    }
}
