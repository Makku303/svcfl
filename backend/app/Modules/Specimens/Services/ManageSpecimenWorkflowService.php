<?php

namespace App\Modules\Specimens\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Services\ManageOrderWorkflowService;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use App\Modules\Specimens\Enums\SpecimenRejectionReason;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Models\SpecimenEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Specimen lifecycle transitions (B2-T2, A1-D03/A1-D05).
 *
 * Collection and receipt are separate attributable events: each
 * transition updates the specimen, appends a SpecimenEvent, and (on
 * collection) advances the parent work item, all in one transaction.
 * Rejection and recollection reasons use the approved coded list
 * (A1-D05). Recollection creates a new
 * specimen linked via replaces_specimen_id (A1-D05); label printing
 * and worklist UX are D1-D3.
 *
 * Audit (B3-T1): each committed transition emits an append-only audit
 * event inside the same transaction, alongside the specimen_events
 * history. Accession/barcode identifiers are operational identifiers
 * (the barcode encodes no demographics, A1-D05), so they are recorded;
 * no patient data is.
 */
class ManageSpecimenWorkflowService
{
    public function __construct(
        protected ManageOrderWorkflowService $orderWorkflow,
        protected RecordAuditEventService $auditRecorder,
        protected SpecimenLabelService $labelService,
    ) {}

    public function createSpecimen(
        User $actor,
        OrderedExamination $workItem,
        array $attributes,
    ): Specimen {
        $this->authorize($actor, PermissionName::CollectSpecimens);

        $accessionNumber = trim((string) ($attributes['accession_number'] ?? ''));
        $barcodeIdentifier = trim((string) ($attributes['barcode_identifier'] ?? ''));
        $specimenType = trim((string) ($attributes['specimen_type'] ?? ''));

        if ($specimenType === '') {
            throw ValidationException::withMessages([
                'specimen_type' => ['Specimen type is required.'],
            ]);
        }

        if ($accessionNumber === '' || $barcodeIdentifier === '') {
            [$accessionNumber, $barcodeIdentifier] = $this->labelService->generateUniqueIdentifiers();
        }

        try {
            return DB::transaction(function () use ($actor, $workItem, $accessionNumber, $barcodeIdentifier, $specimenType) {
                $lockedWorkItem = OrderedExamination::query()
                    ->whereKey($workItem->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $specimen = Specimen::query()->create([
                    'ordered_examination_id' => $lockedWorkItem->id,
                    'accession_number' => $accessionNumber,
                    'barcode_identifier' => $barcodeIdentifier,
                    'specimen_type' => $specimenType,
                    'status' => SpecimenStatus::AwaitingCollection,
                ]);

                $this->recordEvent($actor, $specimen, 'created');
                $this->auditRecorder->record($actor, AuditAction::SpecimenCreated, $specimen, [
                    'accession_number' => $specimen->accession_number,
                    'barcode_identifier' => $specimen->barcode_identifier,
                    'specimen_type' => $specimen->specimen_type,
                ]);

                return $specimen;
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'specimen' => ['The generated accession/barcode identifier collided and was not created.'],
                ]);
            }
            throw $exception;
        }
    }

    public function collect(User $actor, Specimen $specimen, ?string $expectedStatus = null, ?string $expectedUpdatedAt = null): Specimen
    {
        $this->authorize($actor, PermissionName::CollectSpecimens);

        return DB::transaction(function () use ($actor, $specimen, $expectedStatus, $expectedUpdatedAt) {
            $locked = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
            $this->guardStaleUpdate($locked, $specimen, $expectedStatus, $expectedUpdatedAt);
            $this->guardTransition($locked, SpecimenStatus::Collected);
            $previousStatus = $locked->status;

            $locked->forceFill([
                'status' => SpecimenStatus::Collected,
                'collected_by' => $actor->id,
                'collected_at' => now(),
            ])->save();

            $this->recordEvent($actor, $locked, 'collected');

            $this->auditRecorder->record($actor, AuditAction::SpecimenCollected, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => SpecimenStatus::Collected->value,
                'accession_number' => $locked->accession_number,
                'barcode_identifier' => $locked->barcode_identifier,
            ]);

            $this->orderWorkflow->markWorkItemInProgress($locked->orderedExamination, $actor);

            return $locked->fresh();
        });
    }

    public function receive(User $actor, Specimen $specimen, ?string $expectedStatus = null, ?string $expectedUpdatedAt = null): Specimen
    {
        $this->authorize($actor, PermissionName::ReceiveSpecimens);

        return DB::transaction(function () use ($actor, $specimen, $expectedStatus, $expectedUpdatedAt) {
            $locked = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
            $this->guardStaleUpdate($locked, $specimen, $expectedStatus, $expectedUpdatedAt);
            $this->guardTransition($locked, SpecimenStatus::Received);
            $previousStatus = $locked->status;

            $locked->forceFill([
                'status' => SpecimenStatus::Received,
                'received_by' => $actor->id,
                'received_at' => now(),
            ])->save();

            $this->recordEvent($actor, $locked, 'received');

            $this->auditRecorder->record($actor, AuditAction::SpecimenReceived, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => SpecimenStatus::Received->value,
                'accession_number' => $locked->accession_number,
                'barcode_identifier' => $locked->barcode_identifier,
            ]);

            return $locked->fresh();
        });
    }

    public function route(
        User $actor,
        Specimen $specimen,
        string $destination,
        ?string $expectedStatus = null,
        ?string $expectedUpdatedAt = null,
    ): Specimen {
        $this->authorize($actor, PermissionName::ReceiveSpecimens);
        $destination = trim($destination);

        if ($destination === '') {
            throw ValidationException::withMessages([
                'destination' => ['A routing destination is required.'],
            ]);
        }

        if (! in_array($specimen->status, [SpecimenStatus::Received, SpecimenStatus::InProcess], true)) {
            throw new InvalidWorkflowTransitionException(
                'specimen',
                $specimen->status,
                SpecimenStatus::InProcess,
                [SpecimenStatus::Received, SpecimenStatus::InProcess],
            );
        }

        return DB::transaction(function () use ($actor, $specimen, $destination, $expectedStatus, $expectedUpdatedAt) {
            $locked = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
            $this->guardStaleUpdate($locked, $specimen, $expectedStatus, $expectedUpdatedAt);

            if (! in_array($locked->status, [SpecimenStatus::Received, SpecimenStatus::InProcess], true)) {
                throw new InvalidWorkflowTransitionException(
                    'specimen',
                    $locked->status,
                    SpecimenStatus::InProcess,
                    [SpecimenStatus::Received, SpecimenStatus::InProcess],
                );
            }

            $this->recordEvent($actor, $locked, 'routed', ['destination' => $destination]);
            $this->auditRecorder->record($actor, AuditAction::SpecimenRouted, $locked, [
                'accession_number' => $locked->accession_number,
                'destination' => $destination,
            ]);

            return $locked->fresh();
        });
    }

    public function routeTo(
        User $actor,
        Specimen $specimen,
        string $destination,
        ?string $expectedStatus = null,
        ?string $expectedUpdatedAt = null,
    ): Specimen {
        return $this->route(
            $actor,
            $specimen,
            $destination,
            $expectedStatus,
            $expectedUpdatedAt,
        );
    }

    public function startProcessing(User $actor, Specimen $specimen, ?string $expectedStatus = null, ?string $expectedUpdatedAt = null): Specimen
    {
        $this->authorize($actor, PermissionName::ReceiveSpecimens);

        return DB::transaction(function () use ($actor, $specimen, $expectedStatus, $expectedUpdatedAt) {
            $locked = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
            $this->guardStaleUpdate($locked, $specimen, $expectedStatus, $expectedUpdatedAt);
            $this->guardTransition($locked, SpecimenStatus::InProcess);
            $previousStatus = $locked->status;

            $locked->forceFill(['status' => SpecimenStatus::InProcess])->save();
            $this->recordEvent($actor, $locked, 'in_process');
            $this->auditRecorder->record($actor, AuditAction::SpecimenStartedProcessing, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => SpecimenStatus::InProcess->value,
                'accession_number' => $locked->accession_number,
            ]);

            return $locked->fresh();
        });
    }

    public function complete(User $actor, Specimen $specimen, ?string $expectedStatus = null, ?string $expectedUpdatedAt = null): Specimen
    {
        $this->authorize($actor, PermissionName::ReceiveSpecimens);

        return DB::transaction(function () use ($actor, $specimen, $expectedStatus, $expectedUpdatedAt) {
            $locked = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
            $this->guardStaleUpdate($locked, $specimen, $expectedStatus, $expectedUpdatedAt);
            $this->guardTransition($locked, SpecimenStatus::Completed);
            $previousStatus = $locked->status;

            $locked->forceFill(['status' => SpecimenStatus::Completed])->save();
            $this->recordEvent($actor, $locked, 'completed');
            $this->auditRecorder->record($actor, AuditAction::SpecimenCompleted, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => SpecimenStatus::Completed->value,
                'accession_number' => $locked->accession_number,
            ]);

            return $locked->fresh();
        });
    }

    public function reject(
        User $actor,
        Specimen $specimen,
        SpecimenRejectionReason $reasonCode,
        ?string $reasonDetail = null,
        ?string $expectedStatus = null,
        ?string $expectedUpdatedAt = null,
    ): Specimen {
        $this->authorize($actor, PermissionName::RejectSpecimens);
        $reasonDetail = $this->validatedReasonDetail($reasonCode, $reasonDetail);

        return DB::transaction(function () use ($actor, $specimen, $reasonCode, $reasonDetail, $expectedStatus, $expectedUpdatedAt) {
            $locked = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
            $this->guardStaleUpdate($locked, $specimen, $expectedStatus, $expectedUpdatedAt);
            $this->guardTransition($locked, SpecimenStatus::Rejected);
            $previousStatus = $locked->status;

            $locked->forceFill([
                'status' => SpecimenStatus::Rejected,
                'rejection_reason_code' => $reasonCode,
                'rejection_reason_detail' => $reasonDetail,
                'rejected_at' => now(),
            ])->save();
            $this->recordEvent($actor, $locked, 'rejected', [
                'reason_code' => $reasonCode->value,
                'reason_detail' => $reasonDetail,
            ]);
            $this->auditRecorder->record($actor, AuditAction::SpecimenRejected, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => SpecimenStatus::Rejected->value,
                'accession_number' => $locked->accession_number,
                'reason_code' => $reasonCode->value,
            ]);

            return $locked->fresh();
        });
    }

    public function requireRecollection(
        User $actor,
        Specimen $specimen,
        SpecimenRejectionReason $reasonCode,
        ?string $reasonDetail = null,
        ?string $expectedStatus = null,
        ?string $expectedUpdatedAt = null,
    ): Specimen {
        $this->authorize($actor, PermissionName::RejectSpecimens);
        $reasonDetail = $this->validatedReasonDetail($reasonCode, $reasonDetail);

        return DB::transaction(function () use ($actor, $specimen, $reasonCode, $reasonDetail, $expectedStatus, $expectedUpdatedAt) {
            $locked = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
            $this->guardStaleUpdate($locked, $specimen, $expectedStatus, $expectedUpdatedAt);
            $this->guardTransition($locked, SpecimenStatus::RecollectionRequired);
            $previousStatus = $locked->status;

            $locked->forceFill([
                'status' => SpecimenStatus::RecollectionRequired,
                'rejection_reason_code' => $reasonCode,
                'rejection_reason_detail' => $reasonDetail,
                'recollection_required_at' => now(),
            ])->save();
            $this->recordEvent($actor, $locked, 'recollection_required', [
                'reason_code' => $reasonCode->value,
                'reason_detail' => $reasonDetail,
            ]);
            $this->auditRecorder->record($actor, AuditAction::SpecimenRecollectionRequired, $locked, [
                'previous_status' => $previousStatus->value,
                'new_status' => SpecimenStatus::RecollectionRequired->value,
                'accession_number' => $locked->accession_number,
                'reason_code' => $reasonCode->value,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Create the replacement specimen for a rejected or
     * recollection-required specimen, linked via replaces_specimen_id.
     * Accession/barcode generation is D1-T2; supplied identifiers remain
     * supported for label generation compatibility.
     *
     * @param  array{accession_number?: string, barcode_identifier?: string, specimen_type?: string}  $attributes
     */
    public function recollect(User $actor, Specimen $specimen, array $attributes, ?string $expectedStatus = null, ?string $expectedUpdatedAt = null): Specimen
    {
        $this->authorize($actor, PermissionName::RecollectSpecimens);
        $accessionNumber = trim((string) ($attributes['accession_number'] ?? ''));
        $barcodeIdentifier = trim((string) ($attributes['barcode_identifier'] ?? ''));

        if ($accessionNumber === '' || $barcodeIdentifier === '') {
            [$generatedAccession, $generatedBarcode] = $this->labelService->generateUniqueIdentifiers();
            $accessionNumber = $accessionNumber !== '' ? $accessionNumber : $generatedAccession;
            $barcodeIdentifier = $barcodeIdentifier !== '' ? $barcodeIdentifier : $generatedBarcode;
        }

        try {
            return DB::transaction(function () use ($actor, $specimen, $attributes, $accessionNumber, $barcodeIdentifier, $expectedStatus, $expectedUpdatedAt) {
                $lockedOriginal = Specimen::query()->whereKey($specimen->id)->lockForUpdate()->firstOrFail();
                $this->guardStaleUpdate($lockedOriginal, $specimen, $expectedStatus, $expectedUpdatedAt);

                if ($lockedOriginal->replacements()->exists()) {
                    throw new ConflictHttpException('A replacement specimen already exists for this specimen.');
                }

                if (! in_array($lockedOriginal->status, [SpecimenStatus::Rejected, SpecimenStatus::RecollectionRequired], true)) {
                    throw new InvalidWorkflowTransitionException(
                        'specimen',
                        $lockedOriginal->status,
                        SpecimenStatus::AwaitingCollection,
                        $lockedOriginal->status->allowedTransitions(),
                    );
                }

                $recollection = Specimen::query()->create([
                    'ordered_examination_id' => $lockedOriginal->ordered_examination_id,
                    'accession_number' => $accessionNumber,
                    'barcode_identifier' => $barcodeIdentifier,
                    'specimen_type' => $attributes['specimen_type'] ?? $lockedOriginal->specimen_type,
                    'status' => SpecimenStatus::AwaitingCollection,
                    'replaces_specimen_id' => $lockedOriginal->id,
                ]);

                $this->recordEvent($actor, $recollection, 'recollection_created', [
                    'replaces_specimen_id' => $lockedOriginal->id,
                ]);

                $this->auditRecorder->record($actor, AuditAction::SpecimenRecollected, $recollection, [
                    'previous_status' => $lockedOriginal->status->value,
                    'new_status' => SpecimenStatus::AwaitingCollection->value,
                    'accession_number' => $recollection->accession_number,
                    'replaces_specimen_id' => $lockedOriginal->id,
                ]);

                return $recollection;
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                if (Specimen::query()->where('replaces_specimen_id', $specimen->id)->exists()) {
                    throw new ConflictHttpException('A replacement specimen already exists for this specimen.');
                }

                throw ValidationException::withMessages([
                    'specimen' => ['The accession/barcode identifier is already in use.'],
                ]);
            }
            throw $exception;
        }
    }

    protected function recordEvent(User $actor, Specimen $specimen, string $eventType, ?array $details = null): void
    {
        SpecimenEvent::query()->create([
            'specimen_id' => $specimen->id,
            'event_type' => $eventType,
            'actor_id' => $actor->id,
            'occurred_at' => now(),
            'details' => $details,
        ]);
    }

    protected function guardTransition(Specimen $specimen, SpecimenStatus $target): void
    {
        if (! $specimen->status->canTransitionTo($target)) {
            throw new InvalidWorkflowTransitionException(
                'specimen',
                $specimen->status,
                $target,
                $specimen->status->allowedTransitions(),
            );
        }
    }

    protected function guardStaleUpdate(
        Specimen $locked,
        Specimen $submitted,
        ?string $expectedStatus,
        ?string $expectedUpdatedAt,
    ): void {
        if ($expectedStatus !== null
            && $locked->status->value !== trim($expectedStatus)) {
            throw new ConflictHttpException(
                sprintf(
                    'The specimen changed concurrently. Refresh it; current status is "%s".',
                    $locked->status->value,
                ),
            );
        }

        if ($expectedUpdatedAt !== null && $locked->updated_at !== null) {
            try {
                $submittedAt = Carbon::parse(trim($expectedUpdatedAt));
                if (! $locked->updated_at->equalTo($submittedAt)) {
                    throw new ConflictHttpException(
                        sprintf(
                            'The specimen changed concurrently. Refresh it; current status is "%s".',
                            $locked->status->value,
                        ),
                    );
                }
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'expected_updated_at' => ['The expected update timestamp is invalid.'],
                ]);
            }
        }

        if ($expectedStatus === null
            && $expectedUpdatedAt === null
            && $submitted->updated_at !== null
            && $locked->updated_at !== null
            && $locked->updated_at->getTimestamp() !== $submitted->updated_at->getTimestamp()) {
            throw new ConflictHttpException(
                sprintf(
                    'The specimen changed concurrently. Refresh it; current status is "%s".',
                    $locked->status->value,
                ),
            );
        }
    }

    protected function validatedReasonDetail(
        SpecimenRejectionReason $reasonCode,
        ?string $reasonDetail,
    ): ?string {
        $reasonDetail = $reasonDetail === null ? null : trim($reasonDetail);

        if ($reasonCode->requiresDetail() && ($reasonDetail === null || $reasonDetail === '')) {
            throw ValidationException::withMessages([
                'reason_detail' => ['A detail is required when the reason is other.'],
            ]);
        }

        if ($reasonDetail !== null && mb_strlen($reasonDetail) > 255) {
            throw ValidationException::withMessages([
                'reason_detail' => ['The reason detail may not exceed 255 characters.'],
            ]);
        }

        return $reasonDetail === '' ? null : $reasonDetail;
    }

    protected function authorize(User $actor, PermissionName $permission): void
    {
        if (! $actor->hasPermissionTo($permission)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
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
}
