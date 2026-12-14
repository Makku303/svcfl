<?php

namespace App\Modules\PatientRegistry\Policies;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;

/**
 * Server-side authorization for patient records (B1-T2).
 *
 * Rules implement the B1-T1 §2 sensitive-action mapping (A1-D01):
 * search/view requires search_patients, create requires
 * register_patients, update requires update_patient_demographics.
 * Deletion is never permitted: no delete permission exists in the
 * matrix and patient history must be preserved. Patient CRUD endpoints
 * themselves are C1 scope; these rules make the policy testable now.
 * hasPermissionTo() fails closed for inactive/role-less accounts.
 */
class PatientPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo(PermissionName::SearchPatients);
    }

    public function view(User $user, Patient $patient): bool
    {
        return $user->hasPermissionTo(PermissionName::SearchPatients);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo(PermissionName::RegisterPatients);
    }

    public function update(User $user, Patient $patient): bool
    {
        return $user->hasPermissionTo(PermissionName::UpdatePatientDemographics);
    }

    public function delete(User $user, Patient $patient): bool
    {
        return false;
    }

    public function restore(User $user, Patient $patient): bool
    {
        return false;
    }

    public function forceDelete(User $user, Patient $patient): bool
    {
        return false;
    }
}
