<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = ['dashboard.view', 'masters.view', 'masters.manage', 'finance.view', 'finance.post', 'finance.reverse', 'periods.manage', 'users.manage', 'audit.view', 'company.manage', 'roles.manage', 'masters.create', 'masters.edit', 'finance.export', 'warehouses.manage', 'operations.view', 'operations.manage', 'operations.approve', 'shipments.manage', 'shipments.dispatch', 'hr.view', 'hr.manage', 'hr.pay'];
        foreach ($permissions as $permission) {
            DB::table('permissions')->insertOrIgnore(['name' => $permission]);
        }
        $roles = [
            'Owner' => $permissions,
            'Accountant' => ['dashboard.view', 'masters.view', 'masters.manage', 'finance.view', 'finance.post', 'finance.export', 'operations.view', 'hr.view', 'hr.manage', 'hr.pay', 'shipments.manage'],
            'Warehouse Manager' => ['dashboard.view', 'masters.view', 'masters.create', 'masters.edit', 'operations.view', 'operations.manage', 'operations.approve', 'shipments.manage', 'shipments.dispatch', 'hr.view', 'hr.manage'],
            'Warehouse Supervisor' => ['dashboard.view', 'masters.view', 'masters.manage', 'operations.view', 'operations.manage', 'operations.approve', 'shipments.manage', 'shipments.dispatch'],
            'Warehouse Operator' => ['dashboard.view', 'masters.view', 'operations.view', 'operations.manage'],
            'Driver' => ['dashboard.view'],
        ];
        $hasSystem = Schema::hasColumn('roles', 'is_system');
        foreach ($roles as $name => $access) {
            DB::table('roles')->insertOrIgnore(['name' => $name]);
            $role = DB::table('roles')->where('name', $name)->whereNull('company_id')->value('id');
            if ($hasSystem && $role) {
                DB::table('roles')->where('id', $role)->update(['is_system' => true]);
            }
            foreach ($access as $permission) {
                DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => DB::table('permissions')->where('name', $permission)->value('id')]);
            }
        }

        if (! app()->runningUnitTests() && ! app()->environment('testing')) {
            $this->call(OwnerSeeder::class);
        }
    }
}
