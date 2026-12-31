<?php

namespace App\Modules\Orders\Policies;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Payment;

/**
 * Server-side authorization for payment actions under A1-D04/C4-T3.
 *
 * Payment actions require their explicit permission; there is no
 * administrator bypass. hasPermissionTo() fails closed for inactive and
 * role-less accounts.
 */
class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo(PermissionName::PostPayments);
    }

    public function view(User $user, Payment $payment): bool
    {
        return $user->hasPermissionTo(PermissionName::PostPayments);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo(PermissionName::PostPayments);
    }

    public function reverse(User $user, Payment $payment): bool
    {
        return $user->hasPermissionTo(PermissionName::ReversePayments);
    }

    public function refund(User $user, Payment $payment): bool
    {
        return $user->hasPermissionTo(PermissionName::ReversePayments);
    }

    public function adjust(User $user, Payment $payment): bool
    {
        return $user->hasPermissionTo(PermissionName::ReversePayments);
    }
}
