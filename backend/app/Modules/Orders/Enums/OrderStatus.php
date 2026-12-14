<?php

namespace App\Modules\Orders\Enums;

/**
 * Order lifecycle states (B2-T2, A1-D03).
 *
 * - placed: order recorded under a visit; work items are pending.
 * - in_progress: at least one work item has started (specimen collected).
 * - completed: every work item is completed or cancelled.
 * - cancelled: order cancelled before completion; requires a reason and
 *   cascades cancellation to its still-pending work items.
 *
 * completed and cancelled are terminal. Payment state is a separate
 * machine (PaymentStatus) and never implies order state (A1-D04).
 * Transitions are enforced by ManageOrderWorkflowService.
 */
enum OrderStatus: string
{
    case Placed = 'placed';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Placed => 'Placed',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled], true);
    }

    /**
     * States this state may transition to.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Placed => [self::InProgress, self::Completed, self::Cancelled],
            self::InProgress => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
