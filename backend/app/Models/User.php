<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'company_id', 'role_id', 'active'];

    protected $attributes = ['active' => true, 'auth_version' => 1];

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'mfa_recovery_hashes', 'mfa_last_counter', 'auth_version'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'all_warehouses' => 'boolean', 'auth_version' => 'integer', 'mfa_secret' => 'encrypted', 'mfa_recovery_hashes' => 'encrypted:array', 'mfa_confirmed_at' => 'datetime', 'mfa_last_counter' => 'integer'];
    }

    public function isSuperAdmin(): bool
    {
        return $this->active && $this->canDo('company.manage');
    }

    public function requiresMfa(): bool
    {
        return config('security.mfa_enabled') && config('security.require_privileged_mfa') && ($this->canDo('finance.post') || $this->canDo('users.manage') || $this->canDo('company.manage') || $this->canDo('roles.manage'));
    }

    public function permissionNames(): array
    {
        $names = DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->where('role_id', $this->role_id)->pluck('permissions.name')->all();
        if (in_array('masters.manage', $names)) {
            $names = [...$names, 'masters.create', 'masters.edit'];
        }

        return array_values(array_unique($names));
    }

    public function warehouseIds(bool $includeInactive = false): array
    {
        if (! $this->company_id) {
            return [];
        }
        $q = DB::table('warehouses')->where('company_id', $this->company_id)->when(! $includeInactive, fn ($q) => $q->where('active', true));
        if (! $this->isSuperAdmin()) {
            $q->whereIn('id', DB::table('user_warehouses')->where('user_id', $this->id)->select('warehouse_id'));
        }

        return $q->pluck('id')->all();
    }

    public function canAccessWarehouse(int $id): bool
    {
        return in_array($id, $this->warehouseIds(), true);
    }

    public function canDo(string $permission): bool
    {
        return $this->active && DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->where('role_id', $this->role_id)->whereIn('permissions.name', in_array($permission, ['masters.create', 'masters.edit']) ? [$permission, 'masters.manage'] : [$permission])->exists();
    }
}
