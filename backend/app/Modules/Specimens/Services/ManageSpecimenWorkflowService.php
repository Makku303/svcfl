<?php

namespace App\Modules\Specimens\Services;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Services\ManageOrderWorkflowService;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Models\SpecimenEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Specimen lifecycle transitions (B2-T2, A1-D03/A1-D05).
 *
 * Collection and receipt are separate attributable events: each
 * transition updates the specimen, appends a SpecimenEvent, and (on
 * collection) advances the parent work item, all in one transaction.
 * Rejection requires a reason; the approved reason list is gated
 * (A1-D05) and is not invented here. Recollection creates a new
 * specimen linked via replaces_specimen_id (A1-D05); label printing
 * and worklist UX are D1-D3.
 */
class ManageSpecimenWorkflowService
{
    public function __construct(
        protected ManageOrderWorkflowService $orderWorkflow,
    ) {}

    public function collect(User $actor, Specimen $specimen): Specimen
    {
        $this->authorize($actor, PermissionName::CollectSpecimens);
        $this->guardTransition($specimen, SpecimenStatus::Collected);

        DB::transaction(function () use ($actor, $specimen) {
            $specimen->forceFill([
                'status' => SpecimenStatus::Collected,
                'collected_by' => $actor->id,
                'collected_at' => now(),
            ])->save();

            $this->recordEvent($actor, $specimen, 'collected');

            $this->orderWorkflow->markWorkItemInProgress($specimen->orderedExamination);
        });

        return $specimen;
    }

    public function receive(User $actor, Specimen $specimen): Specimen
    {
        $this->authorize($actor, PermissionName::ReceiveSpecimens);
        $this->guardTransition($specimen, SpecimenStatus::Received);

        DB::transaction(function () use ($actor, $specimen) {
            $specimen->forceFill([
                'status' => SpecimenStatus::Received,
                'received_by' => $actor->id,
                'received_at' => now(),
            ])->save();

            $this->recordEvent($actor, $specimen, 'received');
        });

        return $specimen;
    }

    public function startProcessing(User $actor, Specimen $specimen): Specimen
    {
        $this->authorize($actor, PermissionName::ReceiveSpecimens);
        $this->guardTransition($specimen, SpecimenStatus::InProcess);

        DB::transaction(function () use ($actor, $specimen) {
            $specimen->forceFill(['status' => SpecimenStatus::InProcess])->save();

            $this->recordEvent($actor, $specimen, 'in_process');
        });

        return $specimen;
    }

    public function complete(User $actor, Specimen $specimen): Specimen
    {
        $this->authorize($actor, PermissionName::ReceiveSpecimens);
        $this->guardTransition($specimen, SpecimenStatus::Completed);

        DB::transaction(function () use ($actor, $specimen) {
            $specimen->forceFill(['status' => SpecimenStatus::Completed])->save();

            $this->recordEvent($actor, $specimen, 'completed');
        });

        return $specimen;
    }

    public function reject(User $actor, Specimen $specimen, string $reason): Specimen
    {
        $this->guardReasonProvided($reason, 'rejection_reason');
        $this->authorize($actor, PermissionName::RejectSpecimens);
        $this->guardTransition($specimen, SpecimenStatus::Rejected);

        DB::transaction(function () use ($actor, $specimen, $reason) {
            $specimen->forceFill([
                'status' => SpecimenStatus::Rejected,
                'rejection_reason' => trim($reason),
                'rejected_at' => now(),
            ])->save();

            $this->recordEvent($actor, $specimen, 'rejected', ['reason' => trim($reason)]);
        });

        return $specimen;
    }

    public function requireRecollection(User $actor, Specimen $specimen, string $reason): Specimen
    {
        $this->guardReasonProvided($reason, 'rejection_reason');
        $this->authorize($actor, PermissionName::RejectSpecimens);
        $this->guardTransition($specimen, SpecimenStatus::RecollectionRequired);

        DB::transaction(function () use ($actor, $specimen, $reason) {
            $specimen->forceFill([
                'status' => SpecimenStatus::RecollectionRequired,
                'rejection_reason' => trim($reason),
                'recollection_required_at' => now(),
            ])->save();

            $this->recordEvent($actor, $specimen, 'recollection_required', ['reason' => trim($reason)]);
        });

        return $specimen;
    }

    /**
     * Create the replacement specimen for a rejected or
     * recollection-required specimen, linked via replaces_specimen_id.
     * Accession/barcode generation is D1; identifiers are supplied here.
     *
     * @param  array{accession_number: string, barcode_identifier: string, specimen_type?: string}  $attributes
     */
    public function recollect(User $actor, Specimen $specimen, array $attributes): Specimen
    {
        $this->authorize($actor, PermissionName::RecollectSpecimens);

        if (! in_array($specimen->status, [SpecimenStatus::Rejected, SpecimenStatus::RecollectionRequired], true)) {
            throw new InvalidWorkflowTransitionException(
                'specimen',
                $specimen->status,
                SpecimenStatus::AwaitingCollection,
                $specimen->status->allowedTransitions(),
            );
        }

        return DB::transaction(function () use ($actor, $specimen, $attributes) {
            $recollection = Specimen::query()->create([
                'ordered_examination_id' => $specimen->ordered_examination_id,
                'accession_number' => $attributes['accession_number'],
                'barcode_identifier' => $attributes['barcode_identifier'],
                'specimen_type' => $attributes['specimen_type'] ?? $specimen->specimen_type,
                'status' => SpecimenStatus::AwaitingCollection,
                'replaces_specimen_id' => $specimen->id,
            ]);

            $this->recordEvent($actor, $recollection, 'recollection_created', [
                'replaces_specimen_id' => $specimen->id,
            ]);

            return $recollection;
        });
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

    protected function guardReasonProvided(string $reason, string $field): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                $field => ['A reason is required for this transition.'],
            ]);
        }
    }

    protected function authorize(User $actor, PermissionName $permission): void
    {
        if (! $actor->hasPermissionTo($permission)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }
}
