<?php

namespace App\Modules\Results\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Services\ManageOrderWorkflowService;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultReview;
use App\Modules\Results\Models\ResultRevision;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Result lifecycle transitions (B2-T2, A1-D03/A1-D06).
 *
 * Enforces the ResultStatus machine transactionally: entry submission,
 * review decisions, authorization (never by the entrant — A1-D06),
 * release, and amendment. Released values are immutable; corrections
 * create a ResultRevision and move the result to amended, requiring
 * re-authorization before a new release (E4). Review criteria are
 * gated (A1-D06 checklist, E2); report snapshots and delivery are E3.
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

    public function submitForReview(User $actor, Result $result): Result
    {
        $this->authorizeActor($actor, PermissionName::EnterResults);
        $this->guardTransition($result, ResultStatus::Entered);

        $previousStatus = $result->status;

        DB::transaction(function () use ($actor, $result, $previousStatus) {
            $result->forceFill(['status' => ResultStatus::Entered])->save();

            $this->auditRecorder->record($actor, AuditAction::ResultSubmittedForReview, $result, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::Entered->value,
            ]);
        });

        return $result;
    }

    public function requestChanges(User $actor, Result $result, string $reason): Result
    {
        $this->guardReasonProvided($reason, 'reason');
        $this->authorizeActor($actor, PermissionName::ReviewResults);
        $this->guardTransition($result, ResultStatus::NeedsReview);

        $previousStatus = $result->status;

        DB::transaction(function () use ($actor, $result, $reason, $previousStatus) {
            $result->forceFill([
                'status' => ResultStatus::NeedsReview,
                'reviewed_at' => now(),
            ])->save();

            $this->recordReview($actor, $result, 'changes_requested', trim($reason));

            $this->auditRecorder->record($actor, AuditAction::ResultChangesRequested, $result, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::NeedsReview->value,
                'reason' => trim($reason),
            ]);
        });

        return $result;
    }

    public function authorize(User $actor, Result $result): Result
    {
        $this->authorizeActor($actor, PermissionName::AuthorizeResults);
        $this->guardNotEntrant($actor, $result);
        $this->guardTransition($result, ResultStatus::Authorized);
        $this->guardComplete($result);

        $previousStatus = $result->status;

        DB::transaction(function () use ($actor, $result, $previousStatus) {
            $result->forceFill([
                'status' => ResultStatus::Authorized,
                'authorized_by' => $actor->id,
                'authorized_at' => now(),
                'reviewed_at' => now(),
            ])->save();

            $this->recordReview($actor, $result, 'approved');

            $this->auditRecorder->record($actor, AuditAction::ResultAuthorized, $result, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::Authorized->value,
            ]);

            $this->orderWorkflow->markWorkItemCompleted($result->orderedExamination, $actor);
        });

        return $result;
    }

    public function release(User $actor, Result $result): Result
    {
        $this->authorizeActor($actor, PermissionName::ReleaseResults);
        $this->guardTransition($result, ResultStatus::Released);

        $previousStatus = $result->status;

        DB::transaction(function () use ($actor, $result, $previousStatus) {
            $result->forceFill([
                'status' => ResultStatus::Released,
                'released_at' => now(),
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::ResultReleased, $result, [
                'previous_status' => $previousStatus->value,
                'new_status' => ResultStatus::Released->value,
            ]);
        });

        return $result;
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
