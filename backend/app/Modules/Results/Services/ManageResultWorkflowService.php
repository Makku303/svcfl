<?php

namespace App\Modules\Results\Services;

use App\Modules\Catalog\Models\Examination;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Services\ManageOrderWorkflowService;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultRelease;
use App\Modules\Results\Models\ResultReview;
use App\Modules\Results\Models\ResultRevision;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Result lifecycle transitions (B2-T2, A1-D03/A1-D06).
 *
 * Enforces the ResultStatus machine transactionally: entry submission,
 * review decisions, authorization (never by the entrant — A1-D06),
 * release, and amendment. Each release stores an immutable report base
 * and attributable release event; corrections create a ResultRevision
 * and require re-authorization before a new release (E4).
 *
 * Audit (B3-T1): each committed transition emits an append-only audit
 * event inside the same transaction. Clinical result values are never
 * written to the audit log — the amendment event records only that a
 * revision was created (its identifier), the reason, and the status
 * change; prior/replacement values stay in result_revisions.
 */
class ManageResultWorkflowService
{
    public function __construct(
        protected ManageOrderWorkflowService $orderWorkflow,
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * Persist a new structured result for one ordered examination.
     * Caller-supplied provenance is ignored: the authenticated actor,
     * server time and manual entry source are authoritative.
     */
    public function enter(
        User $actor,
        OrderedExamination $workItem,
        array $attributes,
    ): Result {
        $this->authorizeActor($actor, PermissionName::EnterResults);

        $value = array_key_exists('value', $attributes) ? $attributes['value'] : null;
        $unit = array_key_exists('unit', $attributes) ? $attributes['unit'] : null;
        $flag = array_key_exists('flag', $attributes) ? $attributes['flag'] : null;
        $value = $value === null ? null : (string) $value;
        $unit = $unit === null ? null : trim((string) $unit);
        $flag = $flag === null ? null : trim((string) $flag);

        return DB::transaction(function () use ($actor, $workItem, $value, $unit, $flag) {
            $lockedWorkItem = OrderedExamination::query()
                ->with('examination')
                ->whereKey($workItem->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedWorkItem->result()->exists()) {
                throw ValidationException::withMessages([
                    'ordered_examination_id' => ['A result already exists for this ordered examination.'],
                ]);
            }

            $enteredAt = now();
            $result = new Result;
            $examination = $lockedWorkItem->examination;
            if ($examination !== null) {
                $result->snapshotApprovedClinicalMetadata($examination, $enteredAt);
            } else {
                $result->forceFill([
                    'clinical_metadata_snapshot' => [],
                    'metadata_snapshot_at' => $enteredAt,
                    'metadata_missing' => true,
                ]);
            }

            [$validationStatus, $validationFlags] = $this->validateStructuredValue(
                $value,
                $unit,
                $result->metadata_missing,
                $examination,
            );

            $result->forceFill([
                'ordered_examination_id' => $lockedWorkItem->id,
                'value' => $value,
                'unit' => $unit === '' ? null : $unit,
                'flag' => $flag === '' ? null : $flag,
                'validation_status' => $validationStatus,
                'validation_flags' => $validationFlags,
                'status' => ResultStatus::Draft,
                'entry_source' => 'manual',
                'entered_by' => $actor->id,
                'entered_at' => $enteredAt,
                'authorized_by' => null,
                'authorized_at' => null,
                'reviewed_at' => null,
                'released_at' => null,
                'amended_at' => null,
            ]);

            try {
                $result->save();
            } catch (QueryException $exception) {
                if ($this->isUniqueViolation($exception)) {
                    throw ValidationException::withMessages([
                        'ordered_examination_id' => ['A result already exists for this ordered examination.'],
                    ]);
                }
                throw $exception;
            }

            $this->auditRecorder->record($actor, AuditAction::ResultEntered, $result, [
                'ordered_examination_id' => $lockedWorkItem->id,
                'entry_source' => 'manual',
                'validation_status' => $validationStatus,
                'metadata_missing' => $result->metadata_missing,
            ]);

            return $result->fresh();
        });
    }

    public function enterResult(User $actor, OrderedExamination $workItem, array $attributes): Result
    {
        return $this->enter($actor, $workItem, $attributes);
    }

    public function submitForReview(User $actor, Result $result): Result
    {
        $this->authorizeActor($actor, PermissionName::EnterResults);

        return DB::transaction(function () use ($actor, $result) {
            $locked = Result::query()->whereKey($result->id)->lockForUpdate()->firstOrFail();
            $this->guardTransition($locked, ResultStatus::Entered);
            $previousStatus = $locked->status;

            $locked->forceFill([
                'status' => ResultStatus::Entered,
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::ResultSubmittedForReview, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::Entered->value,
            ]);

            return $locked->fresh();
        });
    }

    public function requestChanges(User $actor, Result $result, string $reason): Result
    {
        $this->guardReasonProvided($reason, 'reason');
        $this->authorizeActor($actor, PermissionName::ReviewResults);

        return DB::transaction(function () use ($actor, $result, $reason) {
            $locked = Result::query()->whereKey($result->id)->lockForUpdate()->firstOrFail();
            $this->guardTransition($locked, ResultStatus::NeedsReview);
            $previousStatus = $locked->status;

            $locked->forceFill([
                'status' => ResultStatus::NeedsReview,
                'reviewed_at' => now(),
            ])->save();

            $this->recordReview($actor, $locked, 'changes_requested', trim($reason));

            $this->auditRecorder->record($actor, AuditAction::ResultChangesRequested, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::NeedsReview->value,
                'reason' => trim($reason),
            ]);

            return $locked->fresh();
        });
    }

    public function authorize(User $actor, Result $result): Result
    {
        $this->authorizeActor($actor, PermissionName::AuthorizeResults);

        return DB::transaction(function () use ($actor, $result) {
            $locked = Result::query()
                ->with('orderedExamination')
                ->whereKey($result->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->guardNotEntrant($actor, $locked);

            // Replaying an authorization by the same actor is an explicit,
            // no-op retry: it does not add duplicate review/audit records.
            if ($locked->status === ResultStatus::Authorized
                && (int) $locked->authorized_by === (int) $actor->id) {
                return $locked->fresh();
            }

            $this->guardTransition($locked, ResultStatus::Authorized);
            $this->guardComplete($locked);

            $previousStatus = $locked->status;
            $locked->forceFill([
                'status' => ResultStatus::Authorized,
                'authorized_by' => $actor->id,
                'authorized_at' => now(),
                'reviewed_at' => now(),
            ])->save();

            $this->recordReview($actor, $locked, 'approved');

            $this->auditRecorder->record($actor, AuditAction::ResultAuthorized, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::Authorized->value,
            ]);

            $this->orderWorkflow->markWorkItemCompleted($locked->orderedExamination, $actor);

            $fresh = $locked->fresh();
            $result->forceFill([
                'status' => $fresh->status,
                'authorized_by' => $fresh->authorized_by,
                'authorized_at' => $fresh->authorized_at,
                'reviewed_at' => $fresh->reviewed_at,
            ]);

            return $fresh;
        });
    }

    public function release(User $actor, Result $result): Result
    {
        $this->authorizeActor($actor, PermissionName::ReleaseResults);

        return DB::transaction(function () use ($actor, $result) {
            $locked = Result::query()->whereKey($result->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === ResultStatus::Released) {
                if (! $locked->releases()->exists()) {
                    throw ValidationException::withMessages([
                        'result' => ['This released result has no immutable report snapshot and cannot be replayed.'],
                    ]);
                }

                return $locked->fresh();
            }

            $this->guardTransition($locked, ResultStatus::Released);
            $workItem = OrderedExamination::query()
                ->whereKey($locked->ordered_examination_id)
                ->lockForUpdate()
                ->firstOrFail();
            $locked->setRelation('orderedExamination', $workItem);
            $this->guardComplete($locked);
            $this->guardReleaseEligibility($locked);

            $releasedAt = now();
            $releaseNumber = (int) $locked->releases()->max('release_number') + 1;
            $release = ResultRelease::query()->create([
                'result_id' => $locked->id,
                'release_number' => $releaseNumber,
                'release_reference' => (string) Str::uuid(),
                'released_by' => $actor->id,
                'released_at' => $releasedAt,
                'report_snapshot' => $this->buildReportSnapshot($locked),
            ]);

            $locked->forceFill([
                'status' => ResultStatus::Released,
                'released_at' => $releasedAt,
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::ResultReleased, $locked, [
                'previous_status' => ResultStatus::Authorized->value,
                'new_status' => ResultStatus::Released->value,
                'release_id' => $release->id,
                'release_reference' => $release->release_reference,
                'release_number' => $releaseNumber,
            ]);

            $fresh = $locked->fresh();
            $result->forceFill([
                'status' => $fresh->status,
                'released_at' => $fresh->released_at,
            ]);

            return $fresh;
        });
    }

    protected function guardReleaseEligibility(Result $result): void
    {
        if (! $result->isCompleteAndValidForRelease()) {
            throw ValidationException::withMessages([
                'result' => ['Only a complete, valid, authorized result can be released.'],
            ]);
        }

        if ($result->authorized_by === null
            || $result->authorized_at === null
            || (int) $result->authorized_by === (int) $result->entered_by) {
            throw ValidationException::withMessages([
                'authorization' => ['A separately authorized result is required before release.'],
            ]);
        }

        if ($result->orderedExamination?->status !== OrderedExaminationStatus::Completed) {
            throw ValidationException::withMessages([
                'ordered_examination' => ['The ordered examination must be completed before release.'],
            ]);
        }
    }

    /**
     * This internal, immutable base is not a final report specification.
     * Report fields and download access remain gated by E3-T1 approvals.
     *
     * @return array<string, mixed>
     */
    protected function buildReportSnapshot(Result $result): array
    {
        return [
            'schema_version' => 1,
            'result' => [
                'id' => $result->id,
                'ordered_examination_id' => $result->ordered_examination_id,
                'description_snapshot' => $result->orderedExamination?->description_snapshot,
                'value' => $result->value,
                'unit' => $result->unit,
                'flag' => $result->flag,
                'clinical_metadata_snapshot' => $result->clinical_metadata_snapshot,
                'authorized_by' => $result->authorized_by,
                'authorized_at' => $result->authorized_at?->toISOString(),
            ],
        ];
    }

    public function amend(User $actor, Result $result, string $replacementValue, string $reason): Result
    {
        $this->guardReasonProvided($reason, 'reason');
        $this->authorizeActor($actor, PermissionName::AmendResults);
        $this->guardTransition($result, ResultStatus::Amended);

        $previousStatus = $result->status;

        DB::transaction(function () use ($actor, $result, $replacementValue, $reason, $previousStatus) {
            $revision = ResultRevision::query()->create([
                'result_id' => $result->id,
                'prior_value' => $result->value,
                'replacement_value' => $replacementValue,
                'reason' => trim($reason),
                'revised_by' => $actor->id,
                'revised_at' => now(),
            ]);

            $result->forceFill([
                'value' => $replacementValue,
                'status' => ResultStatus::Amended,
                'amended_at' => now(),
                'authorized_by' => null,
                'authorized_at' => null,
                'released_at' => null,
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::ResultAmended, $result, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::Amended->value,
                'revision_id' => $revision->id,
                'reason' => trim($reason),
            ]);
        });

        return $result;
    }

    protected function recordReview(User $actor, Result $result, string $decision, ?string $reason = null): void
    {
        ResultReview::query()->create([
            'result_id' => $result->id,
            'reviewer_id' => $actor->id,
            'decision' => $decision,
            'reason' => $reason,
            'reviewed_at' => now(),
        ]);
    }

    protected function guardTransition(Result $result, ResultStatus $target): void
    {
        if (! $result->status->canTransitionTo($target)) {
            throw new InvalidWorkflowTransitionException(
                'result',
                $result->status,
                $target,
                $result->status->allowedTransitions(),
            );
        }
    }

    protected function guardNotEntrant(User $actor, Result $result): void
    {
        if ($actor->is($result->enteredBy)) {
            throw ValidationException::withMessages([
                'result' => ['The staff member who entered a result cannot authorize it.'],
            ]);
        }
    }

    protected function guardComplete(Result $result): void
    {
        if (trim((string) $result->value) === '') {
            throw ValidationException::withMessages([
                'value' => ['A result without a value cannot be authorized.'],
            ]);
        }
        if ($result->metadata_missing) {
            throw ValidationException::withMessages([
                'clinical_metadata' => ['Approved clinical metadata is missing; this result cannot be authorized or released.'],
            ]);
        }
        if ($result->validation_status !== 'valid') {
            throw ValidationException::withMessages([
                'validation_status' => ['Only a valid result can be authorized or released.'],
            ]);
        }

        $workItem = $result->orderedExamination;
        if ($workItem === null
            || ! in_array($workItem->status, [
                OrderedExaminationStatus::InProgress,
                OrderedExaminationStatus::Completed,
            ], true)) {
            throw ValidationException::withMessages([
                'ordered_examination' => ['The specimen/work item is not in a valid state for authorization.'],
            ]);
        }
    }

    /**
     * Structural validation only. Reference ranges and thresholds are
     * free-text snapshot metadata and do not create invented analyte
     * or plausibility rules. Unit validation uses only an explicitly
     * configured examination unit.
     *
     * @return array{0:string,1:array<int,array<string,string>>}
     */
    protected function validateStructuredValue(
        ?string $value,
        ?string $unit,
        bool $metadataMissing,
        ?Examination $examination,
    ): array {
        $flags = [];

        if ($value === null || trim($value) === '') {
            $flags[] = [
                'code' => 'value_missing',
                'field' => 'value',
                'message' => 'A result value is required.',
            ];
        }

        $configuredUnit = $examination?->unit;
        $configuredUnit = $configuredUnit === null ? null : trim((string) $configuredUnit);

        if ($configuredUnit !== null && $configuredUnit !== '') {
            if ($unit === null || trim($unit) === '') {
                $flags[] = [
                    'code' => 'unit_missing',
                    'field' => 'unit',
                    'message' => 'A unit is required by the configured examination.',
                ];
            } elseif (strcasecmp(trim($unit), $configuredUnit) !== 0) {
                $flags[] = [
                    'code' => 'unit_mismatch',
                    'field' => 'unit',
                    'message' => 'The supplied unit does not match the configured examination unit.',
                ];
            }
        }

        if ($metadataMissing) {
            $flags[] = [
                'code' => 'metadata_missing',
                'field' => 'clinical_metadata',
                'message' => 'No currently approved clinical metadata was available when the result was entered.',
            ];
        }

        if (array_filter($flags, fn (array $flag) => $flag['code'] === 'value_missing') !== []) {
            $status = 'incomplete';
        } elseif (array_filter($flags, fn (array $flag) => in_array($flag['code'], ['unit_missing', 'unit_mismatch'], true)) !== []) {
            $status = 'invalid';
        } elseif ($metadataMissing) {
            $status = 'missing_metadata';
        } else {
            $status = 'valid';
        }

        return [$status, $flags];
    }

    protected function isUniqueViolation(QueryException $exception): bool
    {
        $code = (string) ($exception->errorInfo[1] ?? '');
        $message = strtolower($exception->getMessage());

        return $code === '1062'
            || str_contains($message, 'unique constraint')
            || str_contains($message, 'duplicate entry')
            || str_contains($message, 'is not unique');
    }

    protected function guardReasonProvided(string $reason, string $field): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                $field => ['A reason is required for this transition.'],
            ]);
        }
    }

    protected function authorizeActor(User $actor, PermissionName $permission): void
    {
        if (! $actor->hasPermissionTo($permission)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }
}
