<?php

namespace App\Modules\Orders\Enums;

/**
 * Payment transaction lifecycle states (B2-T2, A1-D03/A1-D04).
 *
 * - posted: payment recorded against an order; the only state a new
 *   payment transaction is created in.
 * - reversed: a reversal/refund transaction (a new payment row linked
 *   via reverses_payment_id) has reversed this payment. The original
 *   row is never edited to a negative amount or deleted (A1-D04).
 *
 * Payment state is independent of laboratory state: neither implies
 * the other (A1-D04). Transitions are enforced by
 * ManagePaymentWorkflowService; posting rules are C4.
 */
enum PaymentStatus: string
{
    case Posted = 'posted';
    case Reversed = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::Posted => 'Posted',
            self::Reversed => 'Reversed',
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Reversed;
    }

    /**
     * States this state may transition to.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Posted => [self::Reversed],
            self::Reversed => [],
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
