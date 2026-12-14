<?php

namespace App\Modules\Orders\Services;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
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
 */
class ManageOrderWorkflowService
{
    public function startProgress(User $actor, Order $order): Order
    {
        $this->authorize($actor, PermissionName::PlaceOrders);
        $this->guardTransition($order, OrderStatus::InProgress);

        DB::transaction(function () use ($order) {
            $order->forceFill(['status' => OrderStatus::InProgress])->save();
        });

        return $order;
    }

    public function complete(User $actor, Order $order): Order
    {
        $this->authorize($actor, PermissionName::PlaceOrders);
        $this->guardTransition($order, OrderStatus::Completed);
        $this->guardAllWorkItemsTerminal($order);

        DB::transaction(function () use ($order) {
            $order->forceFill(['status' => OrderStatus::Completed])->save();
        });

        return $order;
    }

    public function cancel(User $actor, Order $order, string $reason): Order
    {
        $this->guardReasonProvided($reason, 'cancellation_reason');
        $this->authorize($actor, PermissionName::CancelOrders);
        $this->guardTransition($order, OrderStatus::Cancelled);

        DB::transaction(function () use ($order, $reason) {
            $order->forceFill([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason),
            ])->save();

            $order->orderedExaminations()
                ->where('status', OrderedExaminationStatus::Pending->value)
                ->update([
                    'status' => OrderedExaminationStatus::Cancelled->value,
                    'cancelled_at' => now(),
                    'cancellation_reason' => trim($reason),
                    'updated_at' => now(),
                ]);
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

        DB::transaction(function () use ($workItem, $reason) {
            $workItem->forceFill([
                'status' => OrderedExaminationStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason),
            ])->save();
        });

        return $workItem;
    }

    /**
     * Mark a work item in progress (called when its specimen is collected).
     * No-op when the work item is already in progress or terminal.
     */
    public function markWorkItemInProgress(OrderedExamination $workItem): OrderedExamination
    {
        if ($workItem->status !== OrderedExaminationStatus::Pending) {
            return $workItem;
        }

        DB::transaction(function () use ($workItem) {
            $workItem->forceFill(['status' => OrderedExaminationStatus::InProgress])->save();
        });

        return $workItem;
    }

    /**
     * Mark a work item completed (called when its result is authorized).
     * No-op when the work item is already terminal.
     */
    public function markWorkItemCompleted(OrderedExamination $workItem): OrderedExamination
    {
        if ($workItem->status->isTerminal()) {
            return $workItem;
        }

        DB::transaction(function () use ($workItem) {
            $workItem->forceFill(['status' => OrderedExaminationStatus::Completed])->save();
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
