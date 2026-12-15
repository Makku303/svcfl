<?php

namespace App\Modules\Visits\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use App\Modules\Visits\Enums\VisitStatus;
use App\Modules\Visits\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Visit workflow transitions (B2-T2, A1-D03).
 *
 * Enforces the VisitStatus machine transactionally: completion requires
 * every order to be terminal, cancellation requires a reason and cancels
 * still-active orders in the same transaction. Invalid transitions throw
 * InvalidWorkflowTransitionException (HTTP 409), never a silent overwrite.
 * Check-in creation and visit-number generation are C1.
 *
 * Audit (B3-T1): each committed transition emits an append-only audit
 * event inside the same transaction, including one event per order
 * cancelled by the visit-cancellation cascade.
 */
class ManageVisitWorkflowService
{
    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    public function startProgress(User $actor, Visit $visit): Visit
    {
        $this->authorize($actor, PermissionName::CheckInVisits);
        $this->guardTransition($visit, VisitStatus::InProgress);

        $previousStatus = $visit->status;

        DB::transaction(function () use ($actor, $visit, $previousStatus) {
            $visit->forceFill(['status' => VisitStatus::InProgress])->save();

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
