<?php

use App\Models\User;
use App\Rules\PasswordBytes;
use App\Services\OperationalAlerts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Artisan::command('hides:owner {email} {--name=Owner}', function () {
    if (User::exists()) {
        $this->error('Initial owner already exists. Use authorized user management.');

        return 1;
    }
    $data = ['email' => $this->argument('email'), 'name' => $this->option('name'), 'password' => $this->secret('Choose an owner password (12+ characters, mixed case and numbers)')];
    $v = Validator::make($data, ['email' => 'required|email|max:255', 'name' => 'required|string|max:255', 'password' => ['required', new PasswordBytes, Password::min(12)->mixedCase()->numbers()]]);
    if ($v->fails()) {
        $this->error($v->errors()->first());

        return 1;
    }
    DB::transaction(function () use ($data) {
        // PostgreSQL table lock prevents two parallel bootstrap commands creating owners.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE users IN EXCLUSIVE MODE');
        }
        if (User::exists()) {
            throw new RuntimeException('Initial owner already exists.');
        }
        $role = DB::table('roles')->where('name', 'Owner')->value('id');
        if (! $role) {
            throw new RuntimeException('Run migrations and the master-data seeder first.');
        }
        User::create([...$data, 'role_id' => $role, 'active' => true]);
    });
    $this->info('Owner created. Sign in to complete company onboarding.');

    return 0;
})->purpose('Secure one-time owner setup; no public registration or default password');

Artisan::command('hides:alerts', function () {
    $this->info(OperationalAlerts::generate().' operational notifications created.');
})->purpose('Generate warehouse-scoped stock, document expiry and overdue invoice alerts');

Schedule::command('hides:alerts')->dailyAt('08:00')->timezone('Asia/Dubai')->withoutOverlapping();

Schedule::command('hides:backup')->dailyAt('02:00')->timezone('Asia/Dubai')->withoutOverlapping()->when(fn () => config('operations.backup_enabled'));
