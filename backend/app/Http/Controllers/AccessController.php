<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\PasswordBytes;
use App\Services\Audit;
use App\Services\Inbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccessController extends Controller
{
    private function company(Request $r, string $permission = 'users.manage'): int
    {
        abort_unless($r->user()->canDo($permission), 403);
        abort_unless($r->user()->company_id, 409, 'Complete onboarding first.');

        return $r->user()->company_id;
    }

    private function roleRule(int $company)
    {
        return Rule::exists('roles', 'id')->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $company));
    }

    private function warehouseRules(int $company): array
    {
        return ['all_warehouses' => 'sometimes|boolean', 'warehouse_ids' => 'sometimes|array', 'warehouse_ids.*' => ['integer', 'distinct', Rule::exists('warehouses', 'id')->where('company_id', $company)]];
    }

    private function roleIsSuperAdmin(int $roleId): bool
    {
        return DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $roleId)
            ->where('permissions.name', 'company.manage')
            ->exists();
    }

    private function enforceStrictWarehouseScope(array &$d): void
    {
        if ($this->roleIsSuperAdmin((int) $d['role_id'])) {
            $d['all_warehouses'] = true;

            return;
        }
        if (! empty($d['all_warehouses'])) {
            throw ValidationException::withMessages(['all_warehouses' => 'Only Super Admin (Owner) accounts can access all warehouses.']);
        }
        if (count($d['warehouse_ids'] ?? []) > 1) {
            throw ValidationException::withMessages(['warehouse_ids' => 'Non-Super Admin users must be assigned to a single warehouse.']);
        }
        $d['all_warehouses'] = false;
    }

    private function assignWarehouses(User $user, array $d): void
    {
        if (array_key_exists('all_warehouses', $d)) {
            $user->all_warehouses = $d['all_warehouses'];
        }
        $user->save();
        if (array_key_exists('warehouse_ids', $d)) {
            DB::table('user_warehouses')->where('user_id', $user->id)->delete();
            foreach ($d['warehouse_ids'] as $id) {
                DB::table('user_warehouses')->insert(['user_id' => $user->id, 'warehouse_id' => $id]);
            }
        }
    }

    public function storeUser(Request $r)
    {
        $company = $this->company($r);
        $d = $r->validate(['name' => 'required|string|max:255', 'email' => 'required|email|max:255|unique:users', 'password' => ['required', 'string', 'min:6', 'max:72', new PasswordBytes], 'role_id' => ['required', 'integer', $this->roleRule($company)], ...$this->warehouseRules($company)]);
        $this->enforceStrictWarehouseScope($d);
        $id = DB::transaction(function () use ($company, $d) {
            $u = User::create([...collect($d)->except(['all_warehouses', 'warehouse_ids'])->all(), 'company_id' => $company, 'active' => true]);
            $this->assignWarehouses($u, $d);
            Audit::record('created', 'users', $u->id);
            Inbox::send($u->id, $company, 'Welcome to your workspace', 'Your administrator created this account.', 'account-created');

            return $u->id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function updateUser(Request $r, int $id)
    {
        $company = $this->company($r);
        $d = $r->validate(['name' => 'required|string|max:255', 'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($id)], 'password' => ['nullable', 'string', 'min:6', 'max:72', new PasswordBytes], 'role_id' => ['required', 'integer', $this->roleRule($company)], 'active' => 'required|boolean', ...$this->warehouseRules($company)]);
        $this->enforceStrictWarehouseScope($d);
        DB::transaction(function () use ($r, $company, $id, $d) {
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            $u = User::where('company_id', $company)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($u->id === $r->user()->id && (! $d['active'] || (int) $d['role_id'] !== $u->role_id), 409, 'You cannot deactivate yourself or change your own role.');
            $owner = DB::table('roles')->where('name', 'Owner')->whereNull('company_id')->value('id');
            if ($u->active && $u->role_id === $owner && (! $d['active'] || (int) $d['role_id'] !== $owner)) {
                abort_if(User::where('company_id', $company)->where('role_id', $owner)->where('active', true)->count() <= 1, 409, 'At least one active Owner must remain.');
            }
            $passwordReset = isset($d['password']) && $d['password'] !== '';
            $accessChanged = (array_key_exists('all_warehouses', $d) && $u->all_warehouses !== $d['all_warehouses']) || (array_key_exists('warehouse_ids', $d) && collect($d['warehouse_ids'])->map(fn ($i) => (int) $i)->sort()->values()->all() !== DB::table('user_warehouses')->where('user_id', $u->id)->orderBy('warehouse_id')->pluck('warehouse_id')->all());
            $changed = $accessChanged || $passwordReset || $u->email !== $d['email'] || $u->role_id !== (int) $d['role_id'] || $u->active !== $d['active'];
            if ($changed) {
                $u->auth_version++;
                DB::table('sessions')->where('user_id', $u->id)->delete();
            }
            $fillData = collect($d)->except(['all_warehouses', 'warehouse_ids', 'password'])->all();
            if ($passwordReset) {
                $fillData['password'] = $d['password'];
            }
            $u->fill($fillData);
            $this->assignWarehouses($u, $d);
            if ($changed && $u->id === $r->user()->id) {
                $r->session()->put('auth_version', $u->auth_version);
            }
            $auditFields = array_values(array_diff(array_keys($d), ['password']));
            if ($passwordReset) {
                $auditFields[] = 'password_reset';
            }
            Audit::record('access_updated', 'users', $id, ['fields' => $auditFields]);
            Inbox::send($id, $company, 'Account access updated', 'Your administrator updated your account details or access. Sign in again if requested.');
        });

        return response()->json(['id' => $id]);
    }

    public function revokeUser(Request $r, int $id)
    {
        $company = $this->company($r);
        abort_if($id === $r->user()->id, 409, 'Use Security to revoke your other sessions.');
        DB::transaction(function () use ($company, $id) {
            $u = User::where('company_id', $company)->whereKey($id)->lockForUpdate()->firstOrFail();
            $u->auth_version++;
            $u->save();
            DB::table('sessions')->where('user_id', $id)->delete();
            Audit::record('sessions_revoked', 'users', $id);
        });

        return response()->json(['message' => 'All sessions for this user were revoked.']);
    }

    public function roles(Request $r)
    {
        $company = $this->company($r, 'roles.manage');
        $roles = DB::table('roles')->whereNull('company_id')->orWhere('company_id', $company)->orderBy('name')->get();
        foreach ($roles as $role) {
            $role->permissions = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->where('role_id', $role->id)->pluck('permissions.name');
        }

        return response()->json(['roles' => $roles, 'permissions' => DB::table('permissions')->orderBy('name')->pluck('name')]);
    }

    public function saveRole(Request $r, ?int $id = null)
    {
        $company = $this->company($r, 'roles.manage');
        $d = $r->validate(['name' => ['required', 'string', 'max:100', Rule::unique('roles')->ignore($id)], 'permissions' => 'required|array|min:1', 'permissions.*' => 'required|string|distinct|exists:permissions,name']);
        abort_unless(in_array('dashboard.view', $d['permissions']), 422, 'Every workspace role must retain dashboard access.');
        $role = DB::transaction(function () use ($company, $id, $d) {
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            if ($id) {
                $role = DB::table('roles')->where('company_id', $company)->where('id', $id)->lockForUpdate()->first();
                abort_unless($role, 404);
                abort_if($role->is_system, 403, 'Default roles are protected. Create a custom role instead.');
                DB::table('roles')->where('id', $id)->update(['name' => $d['name']]);
            } else {
                $id = DB::table('roles')->insertGetId(['name' => $d['name'], 'company_id' => $company, 'is_system' => false]);
            }
            DB::table('role_permissions')->where('role_id', $id)->delete();
            foreach ($d['permissions'] as $p) {
                DB::table('role_permissions')->insert(['role_id' => $id, 'permission_id' => DB::table('permissions')->where('name', $p)->value('id')]);
            }
            $users = User::where('company_id', $company)->where('role_id', $id)->pluck('id');
            User::whereIn('id', $users)->increment('auth_version');
            DB::table('sessions')->whereIn('user_id', $users)->delete();
            Audit::record('permissions_updated', 'roles', $id, ['permissions' => $d['permissions']]);

            return $id;
        });

        return response()->json(['id' => $role], $id ? 200 : 201);
    }
}
