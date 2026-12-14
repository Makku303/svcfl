<?php

namespace App\Modules\IdentityAccess\Enums;

/**
 * Staff account lifecycle states (B1-T1).
 *
 * - pending_activation: account created but not yet activated; cannot sign in.
 * - active: may authenticate and act within role permissions.
 * - suspended: temporarily blocked (e.g. investigation, leave); record and
 *   history preserved; can be reactivated.
 * - deactivated: administratively disabled; record preserved for history;
 *   can be reactivated by an administrator.
 *
 * There is deliberately no "deleted" state: deactivation never deletes the
 * record (A1-D01/A1-D10 history preservation).
 */
enum AccountStatus: string
{
    case PendingActivation = 'pending_activation';
    case Active = 'active';
    case Suspended = 'suspended';
    case Deactivated = 'deactivated';

    public function label(): string
    {
        return match ($this) {
            self::PendingActivation => 'Pending activation',
            self::Active => 'Active',
            self::Suspended => 'Suspended',
            self::Deactivated => 'Deactivated',
        };
    }

    /**
     * Only active accounts may authenticate or hold permissions in force.
     */
    public function isActive(): bool
    {
        return $this === self::Active;
    }

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
