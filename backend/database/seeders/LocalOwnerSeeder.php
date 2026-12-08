<?php

namespace Database\Seeders;

use App\Models\User;
use App\Rules\PasswordBytes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

class LocalOwnerSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('LocalOwnerSeeder can only run in the local environment.');
        }

        $this->call(DatabaseSeeder::class);

        if (User::exists()) {
            $this->command?->info('Initial user already exists; skipping LocalOwnerSeeder.');

            return;
        }

        $data = [
            'email' => (string) env('DEV_OWNER_EMAIL', 'owner@warehouse-management.test'),
            'name' => (string) env('DEV_OWNER_NAME', 'Business Owner'),
            'password' => (string) env('DEV_OWNER_PASSWORD', 'OwnerPass1234!'),
        ];

        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', new PasswordBytes, Password::min(12)->mixedCase()->numbers()],
        ]);

        if ($validator->fails()) {
            throw new RuntimeException($validator->errors()->first());
        }

        DB::transaction(function () use ($data): void {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE users IN EXCLUSIVE MODE');
            }

            if (User::exists()) {
                return;
            }

            $roleId = DB::table('roles')->where('name', 'Owner')->value('id');
            if (! $roleId) {
                throw new RuntimeException('Owner role not found. Ensure DatabaseSeeder ran.');
            }

            User::create([
                ...$data,
                'role_id' => $roleId,
                'active' => true,
            ]);
        });

        $this->command?->info("Local owner seeded: {$data['email']} / {$data['password']}");
    }
}
