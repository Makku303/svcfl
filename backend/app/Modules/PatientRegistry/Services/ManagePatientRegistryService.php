<?php

namespace App\Modules\PatientRegistry\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\PatientRegistry\Models\PatientMerge;
use App\Modules\PatientRegistry\Policies\PatientPolicy;
use App\Modules\Visits\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Patient search, registration, and duplicate merge (C1-T1, A1-D01).
 *
 * Search uses only the clinic-approved identifiers recorded in
 * A1-D01: system patient ID, visit number, and exact name + date of
 * birth as a candidate check. No other field (phone, email, address,
 * partial name) is searchable. Candidates are returned for staff
 * review and are never silently merged; registration always creates
 * a new record and leaves any candidates untouched. Merge is the
 * only resolution path: registration_lead only (PatientPolicy),
 * transactional, auditable, and history-preserving — the source
 * record is kept and pointed at the surviving target, never deleted.
 *
 * Audit (B3-T1 pattern): registration and merge emit append-only
 * audit events inside the same transaction, carrying patient ids
 * and the staff-supplied reason only — never demographics.
 */
class ManagePatientRegistryService
{
    public function __construct(
        protected PatientPolicy $policy,
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * Search active patients by an approved identifier (A1-D01).
     *
     * Exactly one identifier mode applies per call:
     * - patient_id: exact system ID lookup (0 or 1 result).
     * - visit_number: the patient checked in under that visit.
     * - name + date_of_birth: exact candidate check (both required).
     *
     * Merged duplicates are excluded: they are history, resolved
     * through their surviving record.
     *
     * @param  array{patient_id?: int|string|null, visit_number?: string|null, first_name?: string|null, last_name?: string|null, date_of_birth?: string|null}  $criteria
     * @return Collection<int, Patient>
     */
    public function search(User $actor, array $criteria): Collection
    {
        $this->authorizeSearch($actor);

        $patientId = $criteria['patient_id'] ?? null;
        $visitNumber = $criteria['visit_number'] ?? null;
        $firstName = $criteria['first_name'] ?? null;
        $lastName = $criteria['last_name'] ?? null;
        $dateOfBirth = $criteria['date_of_birth'] ?? null;

        if ($patientId !== null && $patientId !== '') {
            return Patient::query()
                ->whereKey($patientId)
                ->whereNull('merged_into_patient_id')
                ->get();
        }

        if ($visitNumber !== null && trim((string) $visitNumber) !== '') {
            $patientIds = Visit::query()
                ->where('visit_number', trim((string) $visitNumber))
                ->pluck('patient_id');

            return Patient::query()
                ->whereIn('id', $patientIds)
                ->whereNull('merged_into_patient_id')
                ->get();
        }

        if ($firstName !== null && trim((string) $firstName) !== ''
            && $lastName !== null && trim((string) $lastName) !== ''
            && $dateOfBirth !== null && trim((string) $dateOfBirth) !== '') {
            return Patient::query()
                ->where('first_name', trim((string) $firstName))
                ->where('last_name', trim((string) $lastName))
                ->whereDate('date_of_birth', trim((string) $dateOfBirth))
                ->whereNull('merged_into_patient_id')
                ->get();
        }

        throw ValidationException::withMessages([
            'search' => ['Search requires a patient ID, a visit number, or exact first name, last name, and date of birth.'],
        ]);
    }

    /**
     * Exact name + DOB candidates for a registration in progress.
     *
     * Used to surface possible duplicates before a new record is
     * created. Candidates are review information only — this method
     * never merges, links, or alters them.
     *
     * @return Collection<int, Patient>
     */
    public function findCandidates(User $actor, string $firstName, string $lastName, string $dateOfBirth): Collection
    {
        $this->authorizeSearch($actor);

        return Patient::query()
            ->where('first_name', trim($firstName))
            ->where('last_name', trim($lastName))
            ->whereDate('date_of_birth', trim($dateOfBirth))
            ->whereNull('merged_into_patient_id')
            ->get();
    }

    /**
     * Register a new patient (C1-T1).
     *
     * Always creates a new record. If exact name + DOB candidates
     * already exist they are returned alongside for staff review;
     * they are never auto-merged into the new record (A1-D01).
     *
     * @param  array<string, mixed>  $attributes
     * @return array{patient: Patient, candidates: Collection<int, Patient>}
     */
    public function register(User $actor, array $attributes): array
    {
        if (! $this->policy->create($actor)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $firstName = trim((string) ($attributes['first_name'] ?? ''));
        $lastName = trim((string) ($attributes['last_name'] ?? ''));
        $dateOfBirth = $attributes['date_of_birth'] ?? null;

        $candidates = ($firstName !== '' && $lastName !== '' && $dateOfBirth !== null && $dateOfBirth !== '')
            ? $this->findCandidates($actor, $firstName, $lastName, (string) $dateOfBirth)
            : new Collection;

        $patient = DB::transaction(function () use ($actor, $attributes) {
            $created = Patient::query()->create([
                'first_name' => isset($attributes['first_name']) ? trim((string) $attributes['first_name']) : null,
                'last_name' => isset($attributes['last_name']) ? trim((string) $attributes['last_name']) : null,
                'date_of_birth' => $attributes['date_of_birth'] ?? null,
                'sex' => $attributes['sex'] ?? null,
                'contact_phone' => $attributes['contact_phone'] ?? null,
                'email' => $attributes['email'] ?? null,
                'address' => $attributes['address'] ?? null,
            ]);

            $this->auditRecorder->record($actor, AuditAction::PatientRegistered, $created, [
                'patient_id' => $created->id,
            ]);

            return $created;
        });

        return ['patient' => $patient, 'candidates' => $candidates];
    }

    /**
     * Merge a duplicate patient into the surviving record (C1-T1).
     *
     * Permission-checked through PatientPolicy::merge (registration
     * lead only). Transactional and auditable: writes the
     * patient_merges history row, points the source at the target,
     * and emits the audit event in one transaction. Neither record
     * is deleted and no visit is rewritten — history is preserved.
     */
    public function merge(User $actor, Patient $source, Patient $target, string $reason): PatientMerge
    {
        $this->guardReasonProvided($reason);

        if (! $this->policy->merge($actor, $source, $target)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return DB::transaction(function () use ($actor, $source, $target, $reason) {
            $merge = PatientMerge::query()->create([
                'source_patient_id' => $source->id,
                'target_patient_id' => $target->id,
                'merged_by' => $actor->id,
                'reason' => trim($reason),
            ]);

            $source->forceFill([
                'merged_into_patient_id' => $target->id,
                'merged_at' => now(),
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::PatientMerged, $source, [
                'source_patient_id' => $source->id,
                'target_patient_id' => $target->id,
                'merge_id' => $merge->id,
                'reason' => trim($reason),
            ]);

            return $merge;
        });
    }

    protected function authorizeSearch(User $actor): void
    {
        if (! $this->policy->viewAny($actor)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    protected function guardReasonProvided(string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reason is required to merge patient records.'],
            ]);
        }
    }
}
