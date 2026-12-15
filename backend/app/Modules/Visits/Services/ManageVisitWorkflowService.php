<?php

namespace App\Modules\Visits\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use App\Modules\Visits\Enums\VisitStatus;
use App\Modules\Visits\Exceptions\IdempotencyKeyConflictException;
use App\Modules\Visits\Models\Visit;
use App\Modules\Visits\Models\VisitStatusHistory;
use App\Modules\Visits\Policies\VisitPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Visit check-in and workflow transitions (B2-T2, A1-D03; C1-T2).
 *
 * Check-in (C1-T2, A1-D02): creates the visit transactionally with an
 * atomically allocated YYYYMMDD-#### visit number, the initial
 * checked_in status-history row, and the visit.checked_in audit event
 * in one transaction. The client-supplied idempotency key makes
 * retries safe: a replay with the same key, patient, and actor
 * returns the original visit instead of creating a duplicate;
 * reusing the key for a different patient or actor is a 409 conflict.
 *
 * Transitions (B2-T2): enforces the VisitStatus machine
 * transactionally — completion requires every order to be terminal,
 * cancellation requires a reason and cancels still-active orders in
 * the same transaction. Invalid transitions throw
 * InvalidWorkflowTransitionException (HTTP 409), never a silent
 * overwrite. Every committed transition also appends a
 * visit_status_histories row (C1-T2).
 *
 * Audit (B3-T1): each committed change emits an append-only audit
 * event inside the same transaction, including one event per order
 * cancelled by the visit-cancellation cascade. Payloads carry
 * operational identifiers only — never patient demographics.
 */
class ManageVisitWorkflowService
{
    public function __construct(
        protected RecordAuditEventService $auditRecorder,
        protected VisitPolicy $policy,
    ) {}

    /**
     * Check a patient in and open a visit (C1-T2, A1-D02).
     *
     * Authorization: check_in_visits via VisitPolicy. A merged
     * duplicate cannot be checked in — staff must use the surviving
     * record (422 on patient_id). The visit number is allocated
     * inside the transaction (see allocateVisitNumber) so concurrent
     * check-ins cannot receive the same number; the unique constraint
     * on visit_number is the backstop, and a collision retries with
     * a freshly computed number.
     *
     * Idempotency: if a visit already carries $idempotencyKey for
     * this patient and actor, it is returned unchanged (no new row,
     * history entry, or audit event). The same key under a different
     * patient or actor throws IdempotencyKeyConflictException (409).
     */
    public function checkIn(User $actor, Patient $patient, string $idempotencyKey): Visit
    {
        if (! $this->policy->create($actor)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if ($patient->isMerged()) {
            throw ValidationException::withMessages([
                'patient_id' => ['A merged patient record cannot be checked in. Use the surviving patient record.'],
            ]);
        }

        $existing = Visit::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            if ($existing->patient_id === $patient->id && $existing->registered_by === $actor->id) {
                return $existing;
            }

            throw new IdempotencyKeyConflictException;
        }

        $attempts = 0;

        while (true) {
            $attempts++;

            try {
                return DB::transaction(function () use ($actor, $patient, $idempotencyKey) {
                    // Re-check inside the transaction: a concurrent
                    // request may have committed this key meanwhile.
                    $raced = Visit::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($raced !== null) {
                        if ($raced->patient_id === $patient->id && $raced->registered_by === $actor->id) {
                            return $raced;
                        }

                        throw new IdempotencyKeyConflictException;
                    }

                    $checkedInAt = now();

                    $visit = Visit::query()->create([
                        'patient_id' => $patient->id,
                        'visit_number' => $this->allocateVisitNumber($checkedInAt),
                        'idempotency_key' => $idempotencyKey,
                        'checked_in_at' => $checkedInAt,
                        'registered_by' => $actor->id,
                        'status' => VisitStatus::CheckedIn,
                    ]);

                    VisitStatusHistory::query()->create([
                        'visit_id' => $visit->id,
                        'status' => VisitStatus::CheckedIn->value,
                        'actor_id' => $actor->id,
                        'occurred_at' => $checkedInAt,
                        'details' => [
                            'visit_number' => $visit->visit_number,
                            'patient_id' => $patient->id,
                        ],
                    ]);

                    $this->auditRecorder->record($actor, AuditAction::VisitCheckedIn, $visit, [
                        'visit_number' => $visit->visit_number,
                        'patient_id' => $patient->id,
                        'status' => VisitStatus::CheckedIn->value,
                    ]);

                    return $visit;
                });
            } catch (QueryException $exception) {
                // Unique-constraint race on visit_number (or the
                // idempotency key): retry with a fresh allocation,
                // bounded so a persistent failure surfaces instead
                // of looping forever.
                if ($attempts >= 5 || ! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Load a visit for an authorized viewer (C1-T2).
     *
     * Authorization: check_in_visits via VisitPolicy::view. Loads the
     * minimized patient summary, the registering staff member, and
     * the append-only status timeline for the visit-summary screen.
     */
    public function findForActor(User $actor, Visit $visit): Visit
    {
        if (! $this->policy->view($actor, $visit)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $visit->load(['patient', 'registeredBy', 'statusHistories']);
    }

    /**
     * Allocate the next visit number for a day (A1-D02: YYYYMMDD-####).
     *
     * Must be called inside the check-in transaction. Existing rows
     * for the day are locked (lockForUpdate) so concurrent
     * transactions serialize on the allocation; the unique constraint
     * on visit_number remains the backstop if a writer bypasses the
     * lock. The next sequence is one past the highest suffix already
     * used that day — never a row count — so a gap in the day's
     * sequence (e.g. a rolled-back or legacy-imported number) cannot
     * make allocation collide with an existing number on every retry.
     */
    protected function allocateVisitNumber(\DateTimeInterface $checkedInAt): string
    {
        $prefix = $checkedInAt->format('Ymd');

        $highest = Visit::query()
            ->where('visit_number', 'like', $prefix.'-%')
            ->lockForUpdate()
            ->pluck('visit_number')
            ->map(fn (string $number): int => (int) substr($number, strlen($prefix) + 1))
            ->max() ?? 0;

        return sprintf('%s-%04d', $prefix, $highest + 1);
    }

    protected function isUniqueViolation(QueryException $exception): bool
    {
        // MySQL: 1062 duplicate entry. SQLite: "UNIQUE constraint failed".
        return $exception->getCode() === '23000'
            || str_contains($exception->getMessage(), 'UNIQUE constraint failed')
            || str_contains($exception->getMessage(), 'Duplicate entry');
    }

    /**
     * Append one status-history row for a committed transition (C1-T2).
     *
     * @param  array<string, mixed>  $details
     */
    protected function recordStatusHistory(User $actor, Visit $visit, VisitStatus $status, array $details): void
    {
        VisitStatusHistory::query()->create([
            'visit_id' => $visit->id,
            'status' => $status->value,
            'actor_id' => $actor->id,
            'occurred_at' => now(),
            'details' => $details,
        ]);
    }

    public function startProgress(User $actor, Visit $visit): Visit
    {
        $this->authorize($actor, PermissionName::CheckInVisits);
        $this->guardTransition($visit, VisitStatus::InProgress);

        $previousStatus = $visit->status;

        DB::transaction(function () use ($actor, $visit, $previousStatus) {
            $visit->forceFill(['status' => VisitStatus::InProgress])->save();

            $this->recordStatusHistory($actor, $visit, VisitStatus::InProgress, [
                'previous_status' => $previousStatus->value,
                'new_status' => VisitStatus::InProgress->value,
                'visit_number' => $visit->visit_number,
            ]);

            $this->auditRecorder->record($actor, AuditAction::VisitStartedProgress, $visit, [
                'previous_status' => $previousStatus->value,
                'new_status' => VisitStatus::InProgress->value,
                'visit_number' => $visit->visit_number,
            ]);
        });

        return $visit;
    }

    public function complete(User $actor, Visit $visit): Visit
    {
        $this->authorize($actor, PermissionName::CheckInVisits);
        $this->guardTransition($visit, VisitStatus::Completed);
        $this->guardAllOrdersTerminal($visit);

        $previousStatus = $visit->status;

        DB::transaction(function () use ($actor, $visit, $previousStatus) {
            $visit->forceFill([
                'status' => VisitStatus::Completed,
                'completed_at' => now(),
            ])->save();

            $this->recordStatusHistory($actor, $visit, VisitStatus::Completed, [
                'previous_status' => $previousStatus->value,
                'new_status' => VisitStatus::Completed->value,
                'visit_number' => $visit->visit_number,
            ]);

            $this->auditRecorder->record($actor, AuditAction::VisitCompleted, $visit, [
                'previous_status' => $previousStatus->value,
                'new_status' => VisitStatus::Completed->value,
                'visit_number' => $visit->visit_number,
            ]);
        });

        return $visit;
    }

    public function cancel(User $actor, Visit $visit, string $reason): Visit
    {
        $this->guardReasonProvided($reason, 'cancellation_reason');
        $this->authorize($actor, PermissionName::CheckInVisits);
        $this->guardTransition($visit, VisitStatus::Cancelled);

        $previousStatus = $visit->status;

        DB::transaction(function () use ($actor, $visit, $reason, $previousStatus) {
            $visit->forceFill([
                'status' => VisitStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason),
            ])->save();

            $this->recordStatusHistory($actor, $visit, VisitStatus::Cancelled, [
                'previous_status' => $previousStatus->value,
                'new_status' => VisitStatus::Cancelled->value,
                'visit_number' => $visit->visit_number,
                'reason' => trim($reason),
            ]);

            $this->auditRecorder->record($actor, AuditAction::VisitCancelled, $visit, [
                'previous_status' => $previousStatus->value,
                'new_status' => VisitStatus::Cancelled->value,
                'visit_number' => $visit->visit_number,
                'reason' => trim($reason),
            ]);

            $cancelledOrders = $visit->orders()
                ->whereNotIn('status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value])
                ->get();

            foreach ($cancelledOrders as $order) {
                $previousOrderStatus = $order->status;

                $order->forceFill([
                    'status' => OrderStatus::Cancelled,
                    'cancelled_at' => now(),
                    'cancellation_reason' => trim($reason),
                ])->save();

                $this->auditRecorder->record($actor, AuditAction::OrderCancelled, $order, [
                    'previous_status' => $previousOrderStatus->value,
                    'new_status' => OrderStatus::Cancelled->value,
                    'order_number' => $order->order_number,
                    'reason' => trim($reason),
                    'caused_by_visit_cancellation' => true,
                    'visit_id' => $visit->id,
                ]);
            }
        });

        return $visit;
    }

    protected function guardTransition(Visit $visit, VisitStatus $target): void
    {
        if (! $visit->status->canTransitionTo($target)) {
            throw new InvalidWorkflowTransitionException(
                'visit',
                $visit->status,
                $target,
                $visit->status->allowedTransitions(),
            );
        }
    }

    protected function guardAllOrdersTerminal(Visit $visit): void
    {
        $activeOrders = $visit->orders()
            ->whereNotIn('status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value])
            ->count();

        if ($activeOrders > 0) {
            throw ValidationException::withMessages([
                'visit' => ['A visit cannot be completed while it has active orders.'],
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

    protected function authorize(User $actor, PermissionName $permission): void
    {
        if (! $actor->hasPermissionTo($permission)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }
}
