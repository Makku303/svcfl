<?php

namespace App\Modules\Orders\Enums;

/**
 * Ordered examination (work item) lifecycle states (B2-T2, A1-D03).
 *
 * - pending: work item created from an order line; awaiting collection.
 * - in_progress: specimen collected; the examination is being processed.
 * - completed: result authorized (release is a separate result state).
 * - cancelled: work item cancelled, directly or via its order; requires
 *   a reason. A cancelled work item cannot be completed afterwards.
 *
 * completed and cancelled are terminal. Transitions are enforced by
 * ManageOrderWorkflowService (order-level) and the specimen/result
 * services (work-item progress), never by direct status edits.
 */
enum OrderedExaminationStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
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
            self::Pending => [self::InProgress, self::Completed, self::Cancelled],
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
