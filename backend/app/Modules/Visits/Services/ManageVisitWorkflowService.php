<?php

namespace App\Modules\Visits\Services;

use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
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
 */
class ManageVisitWorkflowService
{
    public function startProgress(User $actor, Visit $visit): Visit
    {
        $this->authorize($actor, PermissionName::CheckInVisits);
        $this->guardTransition($visit, VisitStatus::InProgress);

        DB::transaction(function () use ($visit) {
            $visit->forceFill(['status' => VisitStatus::InProgress])->save();
        });

        return $visit;
    }

    public function complete(User $actor, Visit $visit): Visit
    {
        $this->authorize($actor, PermissionName::CheckInVisits);
        $this->guardTransition($visit, VisitStatus::Completed);
        $this->guardAllOrdersTerminal($visit);

        DB::transaction(function () use ($visit) {
            $visit->forceFill([
                'status' => VisitStatus::Completed,
                'completed_at' => now(),
            ])->save();
        });

        return $visit;
    }

    public function cancel(User $actor, Visit $visit, string $reason): Visit
    {
        $this->guardReasonProvided($reason, 'cancellation_reason');
        $this->authorize($actor, PermissionName::CheckInVisits);
        $this->guardTransition($visit, VisitStatus::Cancelled);

        DB::transaction(function () use ($visit, $reason) {
            $visit->forceFill([
                'status' => VisitStatus::Cancelled,
                'cancelled_at' => now(),
                'cancellation_reason' => trim($reason),
            ])->save();

            $visit->orders()
                ->whereNotIn('status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value])
                ->update([
                    'status' => OrderStatus::Cancelled->value,
                    'cancelled_at' => now(),
                    'cancellation_reason' => trim($reason),
                    'updated_at' => now(),
                ]);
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
