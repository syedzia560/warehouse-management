<?php

namespace Database\Seeders;

use App\Models\User;
use App\Rules\PasswordBytes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class OwnerSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DatabaseSeeder::class);

        if (User::exists()) {
            $this->command?->info('Initial user already exists; skipping OwnerSeeder.');

            return;
        }

        $email = config('security.owner_email');
        $name = config('security.owner_name');
        $password = config('security.owner_password');

        if (! app()->configurationIsCached()) {
            $email ??= env('OWNER_EMAIL');
            $name ??= env('OWNER_NAME', 'Super Admin');
            $password ??= env('OWNER_PASSWORD');
        }

        $email = trim((string) ($email ?? ''));
        $name = trim((string) ($name ?: 'Super Admin'));
        $password = (string) ($password ?? '');

        if ($email === '' || $password === '') {
            throw new RuntimeException('Set OWNER_EMAIL and OWNER_PASSWORD in backend/.env before running OwnerSeeder.');
        }

        $data = [
            'email' => $email,
            'name' => $name,
            'password' => $password,
        ];

        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', new PasswordBytes, Password::min(12)->mixedCase()->numbers()],
        ]);

        if ($validator->fails()) {
            throw new RuntimeException($validator->errors()->first());
        }

        $created = false;
        DB::transaction(function () use ($data, &$created): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE users IN EXCLUSIVE MODE');
            }

            if (User::exists()) {
                return;
            }

            $roleId = DB::table('roles')
                ->where('name', 'Owner')
                ->whereNull('company_id')
                ->value('id');

            if (! $roleId) {
                throw new RuntimeException('Owner role not found. Ensure DatabaseSeeder ran.');
            }

            User::create([
                ...$data,
                'role_id' => $roleId,
                'active' => true,
            ]);
            $created = true;
        });

        if (! $created) {
            $this->command?->info('Initial user already exists; skipping OwnerSeeder.');

            return;
        }

        $this->command?->info("Owner seeded: {$data['email']}");
    }
}
