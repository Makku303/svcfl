<?php

namespace App\Modules\PatientRegistry\Policies;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;

/**
 * Server-side authorization for patient records (B1-T2; C1-T1 merge).
 *
 * Rules implement the B1-T1 §2 sensitive-action mapping (A1-D01):
 * search/view requires search_patients, create requires
 * register_patients, update requires update_patient_demographics,
 * and merge requires merge_patients (registration_lead only).
 * Deletion is never permitted: no delete permission exists in the
 * matrix and patient history must be preserved. A merged duplicate
 * is read-only history: it cannot be updated or merged again.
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
        if ($patient->isMerged()) {
            return false;
        }

        return $user->hasPermissionTo(PermissionName::UpdatePatientDemographics);
    }

    /**
     * Authorized duplicate merge (C1-T1, A1-D01): registration_lead
     * only, via the merge_patients permission. Neither record may
     * already be merged — a merged duplicate is terminal history and
     * the surviving record must stay active.
     */
    public function merge(User $user, Patient $source, Patient $target): bool
    {
        if ($source->is($target) || $source->isMerged() || $target->isMerged()) {
            return false;
        }

        return $user->hasPermissionTo(PermissionName::MergePatients);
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
