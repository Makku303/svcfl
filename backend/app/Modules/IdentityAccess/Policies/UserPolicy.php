<?php

namespace App\Modules\IdentityAccess\Policies;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;

/**
 * Server-side authorization for staff-account administration (B1-T1).
 *
 * Only active accounts holding manage_staff_accounts may administer staff
 * accounts. The administrator role holds that permission; no other role
 * does, and administrators hold no clinical/cashier permissions.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function view(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function update(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function activate(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function deactivate(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function suspend(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function reactivate(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function changeRole(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function initiatePasswordRecovery(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::InitiatePasswordRecovery);
    }

    public function delete(User $actor, User $subject): bool
    {
        return false;
    }

    public function restore(User $actor, User $subject): bool
    {
        return $actor->hasPermissionTo(PermissionName::ManageStaffAccounts);
    }

    public function forceDelete(User $actor, User $subject): bool
    {
        return false;
    }
}
