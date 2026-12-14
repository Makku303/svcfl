<?php

namespace App\Modules\IdentityAccess\Enums;

/**
 * Auditable identity/access actions (B1-T3).
 *
 * One case per domain event dispatched by ManageStaffAccountService,
 * plus the self-service password reset completed through the Laravel
 * password broker (Illuminate\Auth\Events\PasswordReset). Values are
 * persisted in audit_events.action and are the stable vocabulary the
 * auditor read endpoint filters on.
 */
enum AuditAction: string
{
    case StaffAccountCreated = 'staff_account.created';
    case StaffAccountActivated = 'staff_account.activated';
    case StaffAccountDeactivated = 'staff_account.deactivated';
    case StaffAccountSuspended = 'staff_account.suspended';
    case StaffAccountReactivated = 'staff_account.reactivated';
    case StaffRoleChanged = 'staff_account.role_changed';
    case PasswordRecoveryInitiated = 'password_recovery.initiated';
    case PasswordReset = 'password_reset.completed';

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
