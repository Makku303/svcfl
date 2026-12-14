<?php

namespace App\Modules\Visits\Enums;

/**
 * Visit lifecycle states (B2-T2, A1-D03).
 *
 * - checked_in: encounter opened at check-in; orders may be placed.
 * - in_progress: at least one order is active; the encounter is being worked.
 * - completed: all orders are in a terminal state; outstanding balances and
 *   follow-up tasks may still be shown at close (ARCHITECTURE section 5).
 * - cancelled: encounter cancelled before completion; requires a reason.
 *
 * completed and cancelled are terminal. Transitions are enforced by
 * ManageVisitWorkflowService; this enum is the single source of truth for
 * the allowed edges.
 */
enum VisitStatus: string
{
    case CheckedIn = 'checked_in';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::CheckedIn => 'Checked in',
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
            self::CheckedIn => [self::InProgress, self::Completed, self::Cancelled],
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
