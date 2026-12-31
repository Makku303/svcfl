<?php

namespace App\Modules\Orders\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\PaymentStatus;
use App\Modules\Orders\Enums\PaymentTransactionType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentItem;
use App\Modules\Orders\Support\PaymentReferenceRedactor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ManagePaymentWorkflowService
{
    protected const MAX_AMOUNT_CENTS = 999_999_999_999;

    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function post(User $actor, Order $order, array $input): Payment
    {
        Gate::forUser($actor)->authorize('create', Payment::class);

        $method = $this->validatedMethod($input['method'] ?? null);
        $reference = $this->validatedReference($input['reference'] ?? null);
        $key = $this->validatedIdempotencyKey($input['idempotency_key'] ?? null);
        $allocations = $this->validatedAllocations($input['allocations'] ?? null);
        $payloadHash = $this->payloadHash('payment', $order->id, $method, $reference, $allocations);

        try {
            return DB::transaction(function () use ($actor, $order, $method, $reference, $key, $allocations, $payloadHash) {
                $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $existing = $this->idempotentTransaction($actor, $key, $payloadHash);

                if ($existing !== null) {
                    return $existing;
                }

                $items = $this->lockOrderItems($lockedOrder, $allocations);
                $this->assertNoOverpayment($lockedOrder, $items, $allocations);
                $this->assertReferenceAvailable($method, $reference);

                $amountCents = array_sum(array_column($allocations, 'cents'));
                $this->assertAmountFits($amountCents, 'allocations');
                $payment = $this->createTransaction(
                    $actor,
                    $lockedOrder,
                    PaymentTransactionType::Payment,
                    $method,
                    $reference,
                    $this->centsToAmount($amountCents),
                    $key,
                    $payloadHash,
                );
                $this->createAllocations($payment, $allocations);
                $this->auditRecorder->record($actor, AuditAction::PaymentPosted, $payment, [
                    'transaction_type' => PaymentTransactionType::Payment->value,
                    'amount' => $payment->amount,
                    'order_id' => $lockedOrder->id,
                    'allocation_count' => count($allocations),
                ]);

                return $payment->load('paymentItems');
            }, 3);
        } catch (QueryException $exception) {
            return $this->recoverUniqueConflict($actor, $key, $payloadHash, $method, $reference, $exception);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function refund(User $actor, Payment $payment, array $input): Payment
    {
        Gate::forUser($actor)->authorize('refund', $payment);

        return $this->createRelatedAdjustment(
            $actor,
            $payment,
            PaymentTransactionType::Refund,
            AuditAction::PaymentRefunded,
            $input,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function adjust(User $actor, Payment $payment, array $input): Payment
    {
        Gate::forUser($actor)->authorize('adjust', $payment);

        return $this->createRelatedAdjustment(
            $actor,
            $payment,
            PaymentTransactionType::Adjustment,
            AuditAction::PaymentAdjusted,
            $input,
        );
    }

    public function reverse(User $actor, Payment $payment, string $reason, string $reference): Payment
    {
        Gate::forUser($actor)->authorize('reverse', $payment);
        $reason = $this->validatedReason($reason);
        $reference = $this->validatedReference($reference);

        try {
            return DB::transaction(function () use ($actor, $payment, $reason, $reference) {
                $lockedOrder = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
                $original = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $method = $this->validatedMethod($original->method);

                $existingReversal = Payment::query()
                    ->where('reverses_payment_id', $original->id)
                    ->first();

                if ($existingReversal !== null) {
                    if (
                        $original->status === PaymentStatus::Reversed
                        && $original->reversal_reason === $reason
                        && $existingReversal->received_by === $actor->id
                        && $this->normalizeReference($existingReversal->reference) === $this->normalizeReference($reference)
                        && $this->normalizeMethod($existingReversal->method) === $method
                    ) {
                        return $existingReversal->load('paymentItems');
                    }

                    throw new ConflictHttpException('This payment has already been reversed.');
                }

                if ($this->transactionType($original) !== PaymentTransactionType::Payment) {
                    throw new ConflictHttpException('Only an original payment transaction can be reversed.');
                }

                if ($original->status !== PaymentStatus::Posted) {
                    throw new ConflictHttpException('Only a posted payment can be reversed.');
                }

                if ($original->relatedTransactions()->exists()) {
                    throw new ConflictHttpException('A payment with a refund or adjustment cannot be fully reversed.');
                }

                $sourceAllocations = $original->paymentItems()
                    ->lockForUpdate()
                    ->orderBy('order_item_id')
                    ->get();
                $allocations = [];
                foreach ($sourceAllocations as $sourceAllocation) {
                    $cents = $this->decimalToCents($sourceAllocation->amount, 'payment');
                    if ($cents <= 0) {
                        throw new ConflictHttpException('The payment has invalid allocation history and cannot be reversed.');
                    }
                    $allocations[] = [
                        'order_item_id' => (int) $sourceAllocation->order_item_id,
                        'cents' => -$cents,
                    ];
                }

                if ($allocations === [] || array_sum(array_column($allocations, 'cents')) !== -$this->decimalToCents($original->amount, 'payment')) {
                    throw new ConflictHttpException('The payment allocations do not match its recorded amount.');
                }

                $this->lockOrderItems(
                    $lockedOrder,
                    array_map(
                        fn (array $allocation) => [
                            'order_item_id' => $allocation['order_item_id'],
                            'cents' => abs($allocation['cents']),
                        ],
                        $allocations,
                    ),
                );

                $this->assertReferenceAvailable($method, $reference);
                $reversal = $this->createTransaction(
                    $actor,
                    $lockedOrder,
                    PaymentTransactionType::Reversal,
                    $method,
                    $reference,
                    $this->centsToAmount(array_sum(array_column($allocations, 'cents'))),
                    null,
                    null,
                    relatedPaymentId: null,
                    reversesPaymentId: $original->id,
                );
                $this->createAllocations($reversal, $allocations);
                $original->forceFill([
                    'status' => PaymentStatus::Reversed,
                    'reversed_at' => now(),
                    'reversal_reason' => $reason,
                ])->save();

                $this->auditRecorder->record($actor, AuditAction::PaymentReversed, $original, [
                    'previous_status' => PaymentStatus::Posted->value,
                    'new_status' => PaymentStatus::Reversed->value,
                    'amount' => $original->amount,
                    'reversal_payment_id' => $reversal->id,
                    'reversal_amount' => $reversal->amount,
                    'reason' => $reason,
                    'order_id' => $lockedOrder->id,
                ]);

                return $reversal->load('paymentItems');
            }, 3);
        } catch (QueryException $exception) {
            $existing = Payment::query()
                ->where('reverses_payment_id', $payment->id)
                ->first();

            if (
                $existing !== null
                && $existing->received_by === $actor->id
                && $this->normalizeReference($existing->reference) === $this->normalizeReference($reference)
                && $payment->fresh()?->reversal_reason === $reason
            ) {
                return $existing->load('paymentItems');
            }

            if ($this->referenceFingerprintExists($this->validatedMethod($payment->method), $reference)) {
                throw new ConflictHttpException('This payment reference has already been used.');
            }

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function billing(User $actor, string $orderNumber): array
    {
        Gate::forUser($actor)->authorize('viewAny', Payment::class);

        $order = Order::query()->where('order_number', $orderNumber)->firstOrFail();
        $items = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get();
        $payments = Payment::query()
            ->with('paymentItems')
            ->where('order_id', $order->id)
            ->orderBy('received_at')
            ->orderBy('id')
            ->get();
        $paidByItem = [];
        $legacyUnallocatedReversals = $payments
            ->filter(fn (Payment $transaction) => $transaction->reverses_payment_id !== null && $transaction->paymentItems->isEmpty())
            ->pluck('reverses_payment_id')
            ->flip();

        foreach ($payments as $payment) {
            if (
                $payment->reverses_payment_id === null
                && $legacyUnallocatedReversals->has($payment->id)
            ) {
                continue;
            }

            foreach ($payment->paymentItems as $allocation) {
                $itemId = (int) $allocation->order_item_id;
                $paidByItem[$itemId] = ($paidByItem[$itemId] ?? 0) + $this->decimalToCents($allocation->amount, 'payment');
            }
        }

        $chargeTotal = 0;
        $paidTotal = 0;
        $billingItems = $items->map(function (OrderItem $item) use (&$chargeTotal, &$paidTotal, $paidByItem) {
            $chargeCents = $this->decimalToCents($item->line_total_snapshot, 'line_total_snapshot');
            $paidCents = $paidByItem[$item->id] ?? 0;
            $chargeTotal += $chargeCents;
            $paidTotal += $paidCents;

            return [
                'id' => $item->id,
                'description_snapshot' => $item->description_snapshot,
                'quantity' => $item->quantity,
                'line_total_snapshot' => $this->centsToAmount($chargeCents),
                'paid_amount' => $this->centsToAmount($paidCents),
                'balance_due' => $this->centsToAmount($chargeCents - $paidCents),
            ];
        })->values()->all();

        return [
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'items' => $billingItems,
            'totals' => [
                'charge_total' => $this->centsToAmount($chargeTotal),
                'paid_total' => $this->centsToAmount($paidTotal),
                'balance_due' => $this->centsToAmount($chargeTotal - $paidTotal),
            ],
            'payments' => $payments->map(fn (Payment $payment) => $this->transactionSummary($payment))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function receipt(User $actor, Payment $payment): array
    {
        Gate::forUser($actor)->authorize('view', $payment);

        $payment->loadMissing(['order', 'paymentItems.orderItem', 'receivedBy']);
        $items = $payment->paymentItems->map(fn (PaymentItem $allocation) => [
            'order_item_id' => $allocation->order_item_id,
            'description' => $allocation->orderItem->description_snapshot,
            'description_snapshot' => $allocation->orderItem->description_snapshot,
            'quantity' => $allocation->orderItem->quantity,
            'amount' => (string) $allocation->amount,
        ])->values()->all();

        return [
            'id' => $payment->id,
            'payment_id' => $payment->id,
            'order_number' => $payment->order->order_number,
            'transaction_type' => $this->transactionType($payment)->value,
            'amount' => (string) $payment->amount,
            'method' => $payment->method,
            'reference' => PaymentReferenceRedactor::display($payment->reference),
            'receipt_number' => $payment->receipt_number,
            'status' => $payment->status->value,
            'received_at' => $payment->received_at?->toISOString(),
            'issued_at' => $payment->received_at?->toISOString(),
            'cashier_name' => $payment->receivedBy->name,
            'cashier' => [
                'id' => $payment->receivedBy->id,
                'name' => $payment->receivedBy->name,
            ],
            'related_payment_id' => $payment->related_payment_id,
            'reverses_payment_id' => $payment->reverses_payment_id,
            'reason' => $payment->reversesPayment?->reversal_reason,
            'items' => $items,
            'allocations' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected function createRelatedAdjustment(
        User $actor,
        Payment $payment,
        PaymentTransactionType $type,
        AuditAction $auditAction,
        array $input,
    ): Payment {
        $method = $this->validatedMethod($input['method'] ?? null);
        $reference = $this->validatedReference($input['reference'] ?? null);
        $key = $this->validatedIdempotencyKey($input['idempotency_key'] ?? null);
        $reason = $this->validatedReason($input['reason'] ?? '');
        $allocations = $this->validatedAllocations($input['allocations'] ?? null);
        $payloadHash = $this->payloadHash($type->value, $payment->id, $method, $reference, $allocations, $reason);

        try {
            return DB::transaction(function () use ($actor, $payment, $type, $auditAction, $method, $reference, $key, $reason, $allocations, $payloadHash) {
                $lockedOrder = Order::query()->whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
                $original = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                $existing = $this->idempotentTransaction($actor, $key, $payloadHash);

                if ($existing !== null) {
                    return $existing;
                }

                if ($this->transactionType($original) !== PaymentTransactionType::Payment || $original->status !== PaymentStatus::Posted) {
                    throw new ConflictHttpException('Refunds and adjustments require an original posted payment.');
                }

                $items = $this->lockOrderItems($lockedOrder, $allocations);
                $this->assertRefundWithinPaidAllocations($original, $items, $allocations);
                $this->assertReferenceAvailable($method, $reference);

                $amountCents = -array_sum(array_column($allocations, 'cents'));
                $this->assertAmountFits($amountCents, 'allocations');
                $transaction = $this->createTransaction(
                    $actor,
                    $lockedOrder,
                    $type,
                    $method,
                    $reference,
                    $this->centsToAmount($amountCents),
                    $key,
                    $payloadHash,
                    relatedPaymentId: $original->id,
                );
                $negativeAllocations = array_map(
                    fn (array $allocation) => [
                        'order_item_id' => $allocation['order_item_id'],
                        'cents' => -$allocation['cents'],
                    ],
                    $allocations,
                );
                $this->createAllocations($transaction, $negativeAllocations);

                $this->auditRecorder->record($actor, $auditAction, $transaction, [
                    'transaction_type' => $type->value,
                    'amount' => $transaction->amount,
                    'related_payment_id' => $original->id,
                    'order_id' => $lockedOrder->id,
                    'allocation_count' => count($allocations),
                    'reason' => $reason,
                ]);

                return $transaction->load('paymentItems');
            }, 3);
        } catch (QueryException $exception) {
            return $this->recoverUniqueConflict($actor, $key, $payloadHash, $method, $reference, $exception);
        }
    }

    protected function createTransaction(
        User $actor,
        Order $order,
        PaymentTransactionType $type,
        string $method,
        string $reference,
        string $amount,
        ?string $idempotencyKey,
        ?string $payloadHash,
        ?int $relatedPaymentId = null,
        ?int $reversesPaymentId = null,
    ): Payment {
        return Payment::query()->create([
            'order_id' => $order->id,
            'amount' => $amount,
            'method' => $method,
            'reference' => $reference,
            'reference_fingerprint' => $this->referenceFingerprint($method, $reference),
            'receipt_number' => $this->receiptNumber(),
            'received_by' => $actor->id,
            'received_at' => now(),
            'status' => PaymentStatus::Posted,
            'transaction_type' => $type,
            'related_payment_id' => $relatedPaymentId,
            'reverses_payment_id' => $reversesPaymentId,
            'idempotency_key' => $idempotencyKey,
            'idempotency_payload_hash' => $payloadHash,
        ]);
    }

    /**
     * @param  array<int, array{order_item_id: int, cents: int}>  $allocations
     */
    protected function createAllocations(Payment $payment, array $allocations): void
    {
        foreach ($allocations as $allocation) {
            PaymentItem::query()->create([
                'payment_id' => $payment->id,
                'order_item_id' => $allocation['order_item_id'],
                'amount' => $this->centsToAmount($allocation['cents']),
            ]);
        }
    }

    /**
     * @param  array<int, array{order_item_id: int, cents: int}>  $allocations
     * @return Collection<int, OrderItem>
     */
    protected function lockOrderItems(Order $order, array $allocations)
    {
        $ids = array_column($allocations, 'order_item_id');
        $items = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereIn('id', $ids)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($items->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'allocations' => ['Every allocation must reference a billable item on the target order.'],
            ]);
        }

        return $items;
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  array<int, array{order_item_id: int, cents: int}>  $allocations
     */
    protected function assertNoOverpayment(Order $order, $items, array $allocations): void
    {
        $paidQuery = PaymentItem::query()
            ->join('payments', 'payments.id', '=', 'payment_items.payment_id')
            ->where('payments.order_id', $order->id)
            ->whereIn('payment_items.order_item_id', array_column($allocations, 'order_item_id'));
        $legacyReversedOriginalIds = Payment::query()
            ->where('order_id', $order->id)
            ->whereNotNull('reverses_payment_id')
            ->whereDoesntHave('paymentItems')
            ->pluck('reverses_payment_id');

        if ($legacyReversedOriginalIds->isNotEmpty()) {
            $paidQuery->whereNotIn('payments.id', $legacyReversedOriginalIds);
        }

        $paid = $paidQuery
            ->selectRaw('payment_items.order_item_id, SUM(payment_items.amount) AS paid_amount')
            ->groupBy('payment_items.order_item_id')
            ->pluck('paid_amount', 'payment_items.order_item_id');

        foreach ($allocations as $allocation) {
            $item = $items->get($allocation['order_item_id']);
            $charge = $this->decimalToCents($item->line_total_snapshot, 'line_total_snapshot');
            $alreadyPaid = isset($paid[$item->id]) ? $this->decimalToCents($paid[$item->id], 'paid_amount') : 0;
            $due = $charge - $alreadyPaid;

            if ($allocation['cents'] > $due) {
                throw ValidationException::withMessages([
                    'allocations' => ['An allocation cannot exceed the item balance due.'],
                ]);
            }
        }
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  array<int, array{order_item_id: int, cents: int}>  $allocations
     */
    protected function assertRefundWithinPaidAllocations(Payment $original, $items, array $allocations): void
    {
        $sourceAllocations = $original->paymentItems()
            ->lockForUpdate()
            ->get()
            ->keyBy('order_item_id');

        if ($sourceAllocations->isEmpty()) {
            throw ValidationException::withMessages([
                'allocations' => ['The original payment has no billable allocations to refund or adjust.'],
            ]);
        }

        $relatedAllocations = PaymentItem::query()
            ->join('payments', 'payments.id', '=', 'payment_items.payment_id')
            ->where('payments.related_payment_id', $original->id)
            ->whereIn('payment_items.order_item_id', array_column($allocations, 'order_item_id'))
            ->selectRaw('payment_items.order_item_id, SUM(payment_items.amount) AS adjusted_amount')
            ->groupBy('payment_items.order_item_id')
            ->pluck('adjusted_amount', 'payment_items.order_item_id');

        foreach ($allocations as $allocation) {
            $source = $sourceAllocations->get($allocation['order_item_id']);
            if ($source === null) {
                throw ValidationException::withMessages([
                    'allocations' => ['Every refund or adjustment must target an item allocated by the original payment.'],
                ]);
            }

            $originalCents = $this->decimalToCents($source->amount, 'payment');
            $adjustedCents = isset($relatedAllocations[$allocation['order_item_id']])
                ? $this->decimalToCents($relatedAllocations[$allocation['order_item_id']], 'adjusted_amount')
                : 0;
            $remainingCents = $originalCents + $adjustedCents;

            if ($allocation['cents'] > $remainingCents) {
                throw ValidationException::withMessages([
                    'allocations' => ['A refund or adjustment cannot exceed the remaining amount paid on an item.'],
                ]);
            }

            if (! $items->has($allocation['order_item_id'])) {
                throw ValidationException::withMessages([
                    'allocations' => ['Every refund or adjustment must target an item on the original order.'],
                ]);
            }
        }
    }

    /**
     * @return array<int, array{order_item_id: int, cents: int}>
     */
    protected function validatedAllocations(mixed $input): array
    {
        if (! is_array($input) || $input === []) {
            throw ValidationException::withMessages([
                'allocations' => ['At least one allocation is required.'],
            ]);
        }

        $allocations = [];
        $seen = [];

        foreach ($input as $index => $allocation) {
            if (! is_array($allocation) || ! isset($allocation['order_item_id']) || ! array_key_exists('amount', $allocation)) {
                throw ValidationException::withMessages([
                    "allocations.{$index}" => ['An order item and positive amount are required.'],
                ]);
            }

            $itemId = filter_var($allocation['order_item_id'], FILTER_VALIDATE_INT);
            if ($itemId === false || $itemId < 1 || isset($seen[$itemId])) {
                throw ValidationException::withMessages([
                    "allocations.{$index}.order_item_id" => ['Each allocation must reference a distinct valid order item.'],
                ]);
            }

            $cents = $this->decimalToCents($allocation['amount'], "allocations.{$index}.amount");
            if ($cents <= 0) {
                throw ValidationException::withMessages([
                    "allocations.{$index}.amount" => ['Allocation amounts must be greater than zero.'],
                ]);
            }

            $seen[$itemId] = true;
            $allocations[] = ['order_item_id' => (int) $itemId, 'cents' => $cents];
        }

        usort($allocations, fn (array $left, array $right) => $left['order_item_id'] <=> $right['order_item_id']);

        return $allocations;
    }

    protected function validatedMethod(mixed $method): string
    {
        if (! is_string($method)) {
            throw ValidationException::withMessages([
                'method' => ['Payment method must be cash or card.'],
            ]);
        }

        $method = $this->normalizeMethod($method);
        if (! in_array($method, ['cash', 'card'], true)) {
            throw ValidationException::withMessages([
                'method' => ['Payment method must be cash or card.'],
            ]);
        }

        return $method;
    }

    protected function validatedReference(mixed $reference): string
    {
        if (! is_string($reference)) {
            throw ValidationException::withMessages([
                'reference' => ['A payment reference is required.'],
            ]);
        }

        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 255) {
            throw ValidationException::withMessages([
                'reference' => ['A payment reference of at most 255 characters is required.'],
            ]);
        }

        if (PaymentReferenceRedactor::containsCardCredentials($reference)) {
            throw ValidationException::withMessages([
                'reference' => ['References must not contain card numbers or card security credentials.'],
            ]);
        }

        return $reference;
    }

    protected function validatedIdempotencyKey(mixed $key): string
    {
        if (
            ! is_string($key)
            || trim($key) === ''
            || mb_strlen(trim($key)) > 255
            || PaymentReferenceRedactor::containsCardCredentials(trim($key))
        ) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['A non-empty idempotency key of at most 255 characters without card data is required.'],
            ]);
        }

        return trim($key);
    }

    protected function validatedReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255 || PaymentReferenceRedactor::containsCardCredentials($reason)) {
            throw ValidationException::withMessages([
                'reason' => ['A reason of at most 255 characters without card data is required.'],
            ]);
        }

        return $reason;
    }

    protected function decimalToCents(mixed $amount, string $field): int
    {
        if (is_float($amount)) {
            $amount = json_encode($amount, JSON_THROW_ON_ERROR);
        }

        if (! is_string($amount) && ! is_int($amount)) {
            throw ValidationException::withMessages([
                $field => ['Amounts must be decimal values with at most two fractional digits.'],
            ]);
        }

        $amount = (string) $amount;
        if (preg_match('/^-?\d{1,10}(?:\.\d{1,2})?$/D', $amount) !== 1) {
            throw ValidationException::withMessages([
                $field => ['Amounts must be decimal values with at most two fractional digits.'],
            ]);
        }

        $negative = str_starts_with($amount, '-');
        $absolute = $negative ? substr($amount, 1) : $amount;
        [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
        $cents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($negative) {
            $cents *= -1;
        }

        return $cents;
    }

    protected function centsToAmount(int $cents): string
    {
        $absolute = abs($cents);

        return ($cents < 0 ? '-' : '').intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    protected function assertAmountFits(int $cents, string $field): void
    {
        if (abs($cents) > self::MAX_AMOUNT_CENTS) {
            throw ValidationException::withMessages([
                $field => ['The transaction amount exceeds the supported maximum.'],
            ]);
        }
    }

    /**
     * @param  array<int, array{order_item_id: int, cents: int}>  $allocations
     */
    protected function payloadHash(
        string $operation,
        int $targetId,
        string $method,
        string $reference,
        array $allocations,
        string $reason = '',
    ): string {
        return hash('sha256', json_encode([
            'operation' => $operation,
            'target_id' => $targetId,
            'method' => $method,
            'reference' => $this->normalizeReference($reference),
            'reason' => trim($reason),
            'allocations' => array_map(
                fn (array $allocation) => [$allocation['order_item_id'], $allocation['cents']],
                $allocations,
            ),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    protected function referenceFingerprint(string $method, string $reference): string
    {
        return hash('sha256', $this->normalizeMethod($method).'|'.$this->normalizeReference($reference));
    }

    protected function normalizeMethod(string $method): string
    {
        return mb_strtolower(trim($method));
    }

    protected function normalizeReference(?string $reference): string
    {
        return mb_strtolower(trim((string) $reference));
    }

    protected function assertReferenceAvailable(string $method, string $reference): void
    {
        if ($this->legacyReferenceExists($method, $reference)) {
            throw new ConflictHttpException('This payment reference has already been used.');
        }
    }

    protected function legacyReferenceExists(string $method, string $reference): bool
    {
        return Payment::query()
            ->whereRaw('LOWER(TRIM(method)) = ?', [$this->normalizeMethod($method)])
            ->whereRaw('LOWER(TRIM(reference)) = ?', [$this->normalizeReference($reference)])
            ->exists();
    }

    protected function referenceFingerprintExists(string $method, string $reference): bool
    {
        return Payment::query()
            ->where('reference_fingerprint', $this->referenceFingerprint($method, $reference))
            ->exists();
    }

    protected function receiptNumber(): string
    {
        return 'RCPT-'.now()->format('Ymd').'-'.strtoupper(Str::uuid()->toString());
    }

    protected function idempotentTransaction(User $actor, string $key, string $payloadHash): ?Payment
    {
        $existing = Payment::query()
            ->where('received_by', $actor->id)
            ->where('idempotency_key', $key)
            ->first();

        if ($existing === null) {
            return null;
        }

        if (! hash_equals((string) $existing->idempotency_payload_hash, $payloadHash)) {
            throw new ConflictHttpException('The idempotency key has already been used with a different payment request.');
        }

        return $existing->load('paymentItems');
    }

    protected function recoverUniqueConflict(
        User $actor,
        string $key,
        string $payloadHash,
        string $method,
        string $reference,
        QueryException $exception,
    ): Payment {
        $existing = Payment::query()
            ->where('received_by', $actor->id)
            ->where('idempotency_key', $key)
            ->first();

        if ($existing !== null) {
            if (! hash_equals((string) $existing->idempotency_payload_hash, $payloadHash)) {
                throw new ConflictHttpException('The idempotency key has already been used with a different payment request.');
            }

            return $existing->load('paymentItems');
        }

        if ($this->referenceFingerprintExists($method, $reference)) {
            throw new ConflictHttpException('This payment reference has already been used.');
        }

        throw $exception;
    }

    protected function transactionType(Payment $payment): PaymentTransactionType
    {
        if ($payment->reverses_payment_id !== null) {
            return PaymentTransactionType::Reversal;
        }

        return $payment->transaction_type instanceof PaymentTransactionType
            ? $payment->transaction_type
            : PaymentTransactionType::from((string) $payment->transaction_type);
    }

    /**
     * @return array<string, mixed>
     */
    protected function transactionSummary(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'transaction_type' => $this->transactionType($payment)->value,
            'amount' => (string) $payment->amount,
            'method' => $payment->method,
            'reference' => PaymentReferenceRedactor::display($payment->reference),
            'receipt_number' => $payment->receipt_number,
            'status' => $payment->status->value,
            'received_at' => $payment->received_at?->toISOString(),
            'paid_at' => $payment->received_at?->toISOString(),
            'created_at' => $payment->created_at?->toISOString(),
            'related_payment_id' => $payment->related_payment_id,
            'reverses_payment_id' => $payment->reverses_payment_id,
            'allocations' => $payment->paymentItems->map(fn (PaymentItem $allocation) => [
                'order_item_id' => $allocation->order_item_id,
                'amount' => (string) $allocation->amount,
            ])->values()->all(),
        ];
    }
}
