<?php

namespace App\Modules\Orders\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Order and work-item workflow transitions (B2-T2, A1-D03).
 *
 * Enforces the OrderStatus and OrderedExaminationStatus machines
 * transactionally: cancellation requires a reason and cascades to
 * still-pending work items in the same transaction; completion requires
 * every work item to be terminal. Order placement, package resolution,
 * and idempotency are C3; this service owns only state transitions.
 *
 * Audit (B3-T1): each committed transition emits an append-only audit
 * event inside the same transaction, including one event per work item
 * cancelled by the order-cancellation cascade. The progress helpers
 * attribute their events to the specimen collector / result authorizer
 * whose action caused them (passed by the calling service).
 */
class ManageOrderWorkflowService
{
    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    public function startProgress(User $actor, Order $order): Order
    {
        $this->authorize($actor, PermissionName::PlaceOrders);
        $this->guardTransition($order, OrderStatus::InProgress);

        $previousStatus = $order->status;

        DB::transaction(function () use ($actor, $order, $previousStatus) {
            $order->forceFill(['status' => OrderStatus::InProgress])->save();

            $this->auditRecorder->record($actor, AuditAction::OrderStartedProgress, $order, [
                'previous_status' => $previousStatus->value,
                'new_status' => OrderStatus::InProgress->value,
                'order_number' => $order->order_number,
            ]);
        });

        return $order;
    }

    public function complete(User $actor, Order $order): Order
    {
        $this->authorize($actor, PermissionName::PlaceOrders);
        $this->guardTransition($order, OrderStatus::Completed);
        $this->guardAllWorkItemsTerminal($order);

        $previousStatus = $order->status;

        DB::transaction(function () use ($actor, $order, $previousStatus) {
            $order->forceFill(['status' => OrderStatus::Completed])->save();

            $this->auditRecorder->record($actor, AuditAction::OrderCompleted, $order, [
                'previous_status' => $previousStatus->value,
                'new_status' => OrderStatus::Completed->value,
                'order_number' => $order->order_number,
            ]);
        });

        return $order;
    }

    public function cancel(User $actor, Order $order, string $reason): Order
    {
        $this->guardReasonProvided($reason, 'cancellation_reason');
        $this->authorize($actor, PermissionName::CancelOrders);
        $this->guardTransition($order, OrderStatus::Cancelled);

        $previousStatus = $order->status;

        DB::transaction(function () use ($actor, $order, $reason, $previousStatus) {
            $order->forceFill([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason),
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::OrderCancelled, $order, [
                'previous_status' => $previousStatus->value,
                'new_status' => OrderStatus::Cancelled->value,
                'order_number' => $order->order_number,
                'reason' => trim($reason),
            ]);

            $cancelledWorkItems = $order->orderedExaminations()
                ->where('status', OrderedExaminationStatus::Pending->value)
                ->get();

            foreach ($cancelledWorkItems as $workItem) {
                $workItem->forceFill([
                    'status' => OrderedExaminationStatus::Cancelled,
                    'cancelled_at' => now(),
                    'cancellation_reason' => trim($reason),
                ])->save();

                $this->auditRecorder->record($actor, AuditAction::OrderedExaminationCancelled, $workItem, [
                    'previous_status' => OrderedExaminationStatus::Pending->value,
                    'new_status' => OrderedExaminationStatus::Cancelled->value,
                    'reason' => trim($reason),
                    'caused_by_order_cancellation' => true,
                    'order_id' => $order->id,
                ]);
            }
        });

        return $order;
    }

    public function cancelWorkItem(User $actor, OrderedExamination $workItem, string $reason): OrderedExamination
    {
        $this->guardReasonProvided($reason, 'cancellation_reason');
        $this->authorize($actor, PermissionName::CancelOrders);

        if (! $workItem->status->canTransitionTo(OrderedExaminationStatus::Cancelled)) {
            throw new InvalidWorkflowTransitionException(
                'ordered examination',
                $workItem->status,
                OrderedExaminationStatus::Cancelled,
                $workItem->status->allowedTransitions(),
            );
        }

        $previousStatus = $workItem->status;

        DB::transaction(function () use ($actor, $workItem, $reason, $previousStatus) {
            $workItem->forceFill([
                'status' => OrderedExaminationStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason),
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::OrderedExaminationCancelled, $workItem, [
                'previous_status' => $previousStatus->value,
                'new_status' => OrderedExaminationStatus::Cancelled->value,
                'reason' => trim($reason),
                'order_id' => $workItem->order_id,
            ]);
        });

        return $workItem;
    }

    /**
     * Mark a work item in progress (called when its specimen is collected).
     * No-op when the work item is already in progress or terminal.
     * The audit event is attributed to the causing actor (the collector).
     */
    public function markWorkItemInProgress(OrderedExamination $workItem, ?User $actor = null): OrderedExamination
    {
        if ($workItem->status !== OrderedExaminationStatus::Pending) {
            return $workItem;
        }

        DB::transaction(function () use ($workItem, $actor) {
            $workItem->forceFill(['status' => OrderedExaminationStatus::InProgress])->save();

            $this->auditRecorder->record($actor, AuditAction::OrderedExaminationStartedProgress, $workItem, [
                'previous_status' => OrderedExaminationStatus::Pending->value,
                'new_status' => OrderedExaminationStatus::InProgress->value,
                'order_id' => $workItem->order_id,
            ]);
        });

        return $workItem;
    }

    /**
     * Mark a work item completed (called when its result is authorized).
     * No-op when the work item is already terminal.
     * The audit event is attributed to the causing actor (the authorizer).
     */
    public function markWorkItemCompleted(OrderedExamination $workItem, ?User $actor = null): OrderedExamination
    {
        if ($workItem->status->isTerminal()) {
            return $workItem;
        }

        $previousStatus = $workItem->status;

        DB::transaction(function () use ($workItem, $actor, $previousStatus) {
            $workItem->forceFill(['status' => OrderedExaminationStatus::Completed])->save();

            $this->auditRecorder->record($actor, AuditAction::OrderedExaminationCompleted, $workItem, [
                'previous_status' => $previousStatus->value,
                'new_status' => OrderedExaminationStatus::Completed->value,
                'order_id' => $workItem->order_id,
            ]);
        });

        return $workItem;
    }

    protected function guardTransition(Order $order, OrderStatus $target): void
    {
        if (! $order->status->canTransitionTo($target)) {
            throw new InvalidWorkflowTransitionException(
                'order',
                $order->status,
                $target,
                $order->status->allowedTransitions(),
            );
        }
    }

    protected function guardAllWorkItemsTerminal(Order $order): void
    {
        $activeWorkItems = $order->orderedExaminations()
            ->whereNotIn('status', [
                OrderedExaminationStatus::Completed->value,
                OrderedExaminationStatus::Cancelled->value,
            ])
            ->count();

        if ($activeWorkItems > 0) {
            throw ValidationException::withMessages([
                'order' => ['An order cannot be completed while it has active work items.'],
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
