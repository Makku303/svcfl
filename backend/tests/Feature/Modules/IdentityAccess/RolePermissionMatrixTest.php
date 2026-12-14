<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Permission;
use App\Modules\IdentityAccess\Models\Role;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolePermissionMatrixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_seeded_matrix_contains_every_defined_role_and_permission(): void
    {
        $this->assertSame(
            count(RoleName::cases()),
            Role::query()->count(),
        );

        $this->assertSame(
            count(PermissionName::cases()),
            Permission::query()->count(),
        );

        foreach (RoleName::cases() as $role) {
            $this->assertDatabaseHas('roles', ['name' => $role->value]);
        }

        foreach (PermissionName::cases() as $permission) {
            $this->assertDatabaseHas('permissions', ['name' => $permission->value]);
        }
    }

    public function test_every_role_has_its_documented_permissions(): void
    {
        foreach (RoleName::cases() as $roleName) {
            $role = Role::query()->where('name', $roleName->value)->firstOrFail();
            $role->load('permissions');

            $expected = collect($roleName->permissions())
                ->map(fn (PermissionName $permission) => $permission->value)
                ->sort()
                ->values()
                ->all();

            $actual = $role->permissions
                ->map(fn (Permission $permission) => $permission->name->value)
                ->sort()
                ->values()
                ->all();

            $this->assertSame($expected, $actual, "Role [{$roleName->value}] permissions do not match the documented matrix.");
        }
    }

    public function test_every_permission_is_assigned_to_at_least_one_role_or_documented_as_reserved(): void
    {
        $reserved = collect(PermissionName::reserved())
            ->map(fn (PermissionName $permission) => $permission->value)
            ->all();

        foreach (PermissionName::cases() as $permission) {
            $assigned = Permission::query()
                ->where('name', $permission->value)
                ->whereHas('roles')
                ->exists();

            if (in_array($permission->value, $reserved, true)) {
                $this->assertFalse($assigned, "Reserved permission [{$permission->value}] must not be assigned to any role yet.");
            } else {
                $this->assertTrue($assigned, "Permission [{$permission->value}] is assigned to no role and is not documented as reserved.");
            }
        }
    }

    public function test_administrator_has_no_clinical_cashier_or_catalog_permissions(): void
    {
        $administrator = Role::query()
            ->where('name', RoleName::Administrator->value)
            ->with('permissions')
            ->firstOrFail();

        $forbidden = [
            PermissionName::SearchPatients,
            PermissionName::RegisterPatients,
            PermissionName::MergePatients,
            PermissionName::PlaceOrders,
            PermissionName::PostPayments,
            PermissionName::ReversePayments,
            PermissionName::CollectSpecimens,
            PermissionName::EnterResults,
            PermissionName::ReviewResults,
            PermissionName::AuthorizeResults,
            PermissionName::ReleaseResults,
            PermissionName::DeliverResults,
            PermissionName::ManageCatalog,
            PermissionName::EnableClinicalMetadata,
        ];

        foreach ($forbidden as $permission) {
            $this->assertFalse(
                $administrator->hasPermissionTo($permission),
                "Administrator must not hold [{$permission->value}].",
            );
        }

        $this->assertTrue($administrator->hasPermissionTo(PermissionName::ManageStaffAccounts));
        $this->assertTrue($administrator->hasPermissionTo(PermissionName::ManageRolesAndPermissions));
        $this->assertTrue($administrator->hasPermissionTo(PermissionName::InitiatePasswordRecovery));
    }

    public function test_entry_and_authorization_permissions_are_distinct(): void
    {
        $bench = Role::query()->where('name', RoleName::BenchStaff->value)->firstOrFail();
        $authorizer = Role::query()->where('name', RoleName::ResultAuthorizer->value)->firstOrFail();

        $this->assertTrue($bench->hasPermissionTo(PermissionName::EnterResults));
        $this->assertFalse($bench->hasPermissionTo(PermissionName::AuthorizeResults));

        $this->assertTrue($authorizer->hasPermissionTo(PermissionName::AuthorizeResults));
        $this->assertFalse($authorizer->hasPermissionTo(PermissionName::EnterResults));
    }

    public function test_seeder_is_idempotent(): void
    {
        $roleCount = Role::query()->count();
        $permissionCount = Permission::query()->count();

        $this->seed(RolePermissionSeeder::class);

        $this->assertSame($roleCount, Role::query()->count());
        $this->assertSame($permissionCount, Permission::query()->count());
    }
}
