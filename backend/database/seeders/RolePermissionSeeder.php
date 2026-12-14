<?php

namespace Database\Seeders;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Permission;
use App\Modules\IdentityAccess\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Persists the B1-T1 role/permission matrix defined in code
 * (RoleName / PermissionName enums). Idempotent: safe to re-run.
 */
class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [];

        foreach (PermissionName::all() as $permission) {
            $permissions[$permission->value] = Permission::query()->updateOrCreate(
                ['name' => $permission->value],
                ['label' => $permission->label()],
            );
        }

        foreach (RoleName::all() as $roleName) {
            $role = Role::query()->updateOrCreate(
                ['name' => $roleName->value],
                ['label' => $roleName->label()],
            );

            $permissionIds = array_map(
                fn (PermissionName $permission) => $permissions[$permission->value]->id,
                $roleName->permissions(),
            );

            $role->permissions()->sync($permissionIds);
        }
    }
}
