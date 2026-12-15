<?php

namespace App\Modules\Orders\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\PaymentStatus;
use App\Modules\Orders\Models\Payment;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Payment reversal transitions (B2-T2, A1-D03/A1-D04).
 *
 * A reversal is a new payment transaction linked via
 * reverses_payment_id with a negated amount; the original payment is
 * marked reversed with actor time and reason in the same transaction.
 * Originals are never edited or deleted (A1-D04). Payment posting,
 * receipt generation, and allocation rules are C4.
 *
 * Audit (B3-T1): a committed reversal emits one append-only audit
 * event against the original payment, recording the reversal
 * transaction, amount, and reason. Amounts are financial facts, not
 * patient data, so they are recorded; no other payment fields are.
 */
class ManagePaymentWorkflowService
{
    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}
    public function reverse(User $actor, Payment $payment, string $reason): Payment
    {
        $this->guardReasonProvided($reason, 'reversal_reason');
        $this->authorize($actor, PermissionName::ReversePayments);

        if (! $payment->status->canTransitionTo(PaymentStatus::Reversed)) {
            throw new InvalidWorkflowTransitionException(
                'payment',
                $payment->status,
                PaymentStatus::Reversed,
                $payment->status->allowedTransitions(),
            );
        }

        return DB::transaction(function () use ($actor, $payment, $reason) {
            $reversal = Payment::query()->create([
                'order_id' => $payment->order_id,
                'amount' => bcsub('0', (string) $payment->amount, 2),
                'method' => $payment->method,
                'reference' => $payment->reference,
                'receipt_number' => null,
                'received_by' => $actor->id,
                'received_at' => now(),
                'status' => PaymentStatus::Posted,
                'reverses_payment_id' => $payment->id,
            ]);

            $payment->forceFill([
                'status' => PaymentStatus::Reversed,
                'reversed_at' => now(),
                'reversal_reason' => trim($reason),
            ])->save();

            $this->auditRecorder->record($actor, AuditAction::PaymentReversed, $payment, [
                'previous_status' => PaymentStatus::Posted->value,
                'new_status' => PaymentStatus::Reversed->value,
                'amount' => (string) $payment->amount,
                'reversal_payment_id' => $reversal->id,
                'reversal_amount' => (string) $reversal->amount,
                'reason' => trim($reason),
                'order_id' => $payment->order_id,
            ]);

            return $reversal;
        });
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
