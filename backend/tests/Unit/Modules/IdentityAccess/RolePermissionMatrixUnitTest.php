<?php

namespace Tests\Unit\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Enums\RoleName;
use PHPUnit\Framework\TestCase;

class RolePermissionMatrixUnitTest extends TestCase
{
    public function test_every_permission_is_assigned_or_reserved(): void
    {
        $assigned = [];

        foreach (RoleName::cases() as $role) {
            foreach ($role->permissions() as $permission) {
                $assigned[$permission->value] = true;
            }
        }

        $reserved = collect(PermissionName::reserved())
            ->map(fn (PermissionName $permission) => $permission->value)
            ->all();

        foreach (PermissionName::cases() as $permission) {
            $this->assertTrue(
                isset($assigned[$permission->value]) || in_array($permission->value, $reserved, true),
                "Permission [{$permission->value}] is neither assigned nor documented as reserved.",
            );
        }
    }

    public function test_administrator_permissions_are_account_administration_only(): void
    {
        $permissions = RoleName::Administrator->permissions();

        $this->assertContains(PermissionName::ManageStaffAccounts, $permissions);
        $this->assertContains(PermissionName::ManageRolesAndPermissions, $permissions);
        $this->assertContains(PermissionName::InitiatePasswordRecovery, $permissions);
        $this->assertNotContains(PermissionName::EnterResults, $permissions);
        $this->assertNotContains(PermissionName::AuthorizeResults, $permissions);
        $this->assertNotContains(PermissionName::PostPayments, $permissions);
        $this->assertNotContains(PermissionName::MergePatients, $permissions);
    }

    public function test_no_role_holds_both_entry_and_authorization(): void
    {
        foreach (RoleName::cases() as $role) {
            $permissions = $role->permissions();

            $hasEntry = in_array(PermissionName::EnterResults, $permissions, true);
            $hasAuthorization = in_array(PermissionName::AuthorizeResults, $permissions, true);

            $this->assertFalse(
                $hasEntry && $hasAuthorization,
                "Role [{$role->value}] must not hold both entry and authorization permissions.",
            );
        }
    }

    public function test_amend_results_is_reserved_and_unassigned(): void
    {
        $this->assertContains(PermissionName::AmendResults, PermissionName::reserved());

        foreach (RoleName::cases() as $role) {
            $this->assertNotContains(
                PermissionName::AmendResults,
                $role->permissions(),
                "Role [{$role->value}] must not hold the reserved amend permission yet.",
            );
        }
    }
}
