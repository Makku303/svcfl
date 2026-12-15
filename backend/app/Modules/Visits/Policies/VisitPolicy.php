<?php

namespace App\Modules\Visits\Policies;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Visits\Models\Visit;

/**
 * Server-side authorization for visits (C1-T2).
 *
 * Check-in (create) and visit view both require the check_in_visits
 * permission (registration_lead and registration_staff, A1-D02).
 * Direct update/delete is never permitted: status changes go
 * through ManageVisitWorkflowService, which enforces the VisitStatus
 * machine transactionally, and encounter history must be preserved.
 * hasPermissionTo() fails closed for inactive/role-less accounts.
 */
class VisitPolicy
{
    public function create(User $user): bool
    {
        return $user->hasPermissionTo(PermissionName::CheckInVisits);
    }

    public function view(User $user, Visit $visit): bool
    {
        return $user->hasPermissionTo(PermissionName::CheckInVisits);
    }

    public function update(User $user, Visit $visit): bool
    {
        return false;
    }

    public function delete(User $user, Visit $visit): bool
    {
        return false;
    }

    public function restore(User $user, Visit $visit): bool
    {
        return false;
    }

    public function forceDelete(User $user, Visit $visit): bool
    {
        return false;
    }
}
