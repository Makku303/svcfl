<?php

namespace Tests\Feature\Modules\Orders\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\PaymentStatus;
use App\Modules\Orders\Enums\PaymentTransactionType;
use App\Modules\Orders\Http\Resources\PaymentResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentItem;
use App\Modules\Orders\Services\ManagePaymentWorkflowService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class ManagePaymentWorkflowServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ManagePaymentWorkflowService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManagePaymentWorkflowService::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    /**
     * @return array{0: Order, 1: OrderItem, 2: OrderItem}
     */
    protected function makeOrder(): array
    {
        $order = Order::factory()->create();
        $first = OrderItem::factory()->create([
            'order_id' => $order->id,
            'description_snapshot' => 'Synthetic CBC',
            'quantity' => 1,
            'line_total_snapshot' => '60.00',
        ]);
        $second = OrderItem::factory()->create([
            'order_id' => $order->id,
            'description_snapshot' => 'Synthetic glucose',
            'quantity' => 1,
            'line_total_snapshot' => '40.00',
        ]);

        return [$order, $first, $second];
    }

    /**
     * @param  array<int, array{order_item_id: int, amount: string}>  $allocations
     * @return array<string, mixed>
     */
    protected function paymentPayload(string $key, string $reference, array $allocations, string $method = 'cash'): array
    {
        return [
            'idempotency_key' => $key,
            'method' => $method,
            'reference' => $reference,
            'allocations' => $allocations,
        ];
    }

    public function test_posting_allocates_partial_payments_and_billing_balances_exactly(): void
    {
        [$order, $first, $second] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);

        $partial = $this->service->post($cashier, $order, $this->paymentPayload(
            'cashier-payment-001',
            'cash-slip-1001',
            [
                ['order_item_id' => $first->id, 'amount' => '35.00'],
                ['order_item_id' => $second->id, 'amount' => '15.00'],
            ],
        ));

        $this->assertSame(PaymentTransactionType::Payment, $partial->transaction_type);
        $this->assertSame('50.00', $partial->amount);
        $this->assertSame(PaymentStatus::Posted, $partial->status);
        $this->assertNotEmpty($partial->receipt_number);
        $this->assertSame(64, strlen($partial->reference_fingerprint));
        $this->assertSame(hash('sha256', 'cash|cash-slip-1001'), $partial->reference_fingerprint);
        $this->assertSame(
            ['35.00', '15.00'],
            $partial->paymentItems()->orderBy('order_item_id')->get()->pluck('amount')->all(),
        );
        $postedAudit = AuditEvent::query()
            ->where('action', AuditAction::PaymentPosted->value)
            ->firstOrFail();
        $this->assertArrayNotHasKey('reference', $postedAudit->details ?? []);

        $billing = $this->service->billing($cashier, $order->order_number);
        $this->assertSame('50.00', $billing['totals']['paid_total']);
        $this->assertSame('50.00', $billing['totals']['balance_due']);
        $this->assertSame('25.00', $billing['items'][0]['balance_due']);
        $this->assertSame('25.00', $billing['items'][1]['balance_due']);

        $remainder = $this->service->post($cashier, $order, $this->paymentPayload(
            'cashier-payment-002',
            'cash-slip-1002',
            [
                ['order_item_id' => $first->id, 'amount' => '25.00'],
                ['order_item_id' => $second->id, 'amount' => '25.00'],
            ],
            'card',
        ));

        $this->assertNotSame($partial->receipt_number, $remainder->receipt_number);
        $this->assertSame('100.00', $this->service->billing($cashier, $order->order_number)['totals']['paid_total']);
        $this->assertSame('0.00', $this->service->billing($cashier, $order->order_number)['totals']['balance_due']);
        $this->assertSame(2, Payment::query()->where('order_id', $order->id)->count());
        $this->assertSame(2, AuditEvent::query()->where('action', AuditAction::PaymentPosted->value)->count());
    }

    public function test_idempotent_retry_returns_the_original_without_duplicate_audit_and_changed_payload_conflicts(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);
        $payload = $this->paymentPayload(
            'same-cashier-key',
            'cash-slip-2001',
            [['order_item_id' => $first->id, 'amount' => '20.00']],
        );

        $original = $this->service->post($cashier, $order, $payload);
        $auditCount = AuditEvent::query()->count();
        $retry = $this->service->post($cashier, $order, $payload);

        $this->assertSame($original->id, $retry->id);
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame($auditCount, AuditEvent::query()->count());

        $changedPayload = $payload;
        $changedPayload['allocations'][0]['amount'] = '21.00';

        try {
            $this->service->post($cashier, $order, $changedPayload);
            $this->fail('A changed payload must not reuse an idempotency key.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame($auditCount, AuditEvent::query()->count());
    }

    public function test_idempotency_keys_are_scoped_to_the_cashier(): void
    {
        [$order, $first] = $this->makeOrder();
        $firstCashier = $this->makeUser(RoleName::Cashier);
        $secondCashier = $this->makeUser(RoleName::Cashier);

        $firstPayment = $this->service->post($firstCashier, $order, $this->paymentPayload(
            'cashier-local-key',
            'cash-slip-3001',
            [['order_item_id' => $first->id, 'amount' => '10.00']],
        ));
        $secondPayment = $this->service->post($secondCashier, $order, $this->paymentPayload(
            'cashier-local-key',
            'cash-slip-3002',
            [['order_item_id' => $first->id, 'amount' => '10.00']],
        ));

        $this->assertNotSame($firstPayment->id, $secondPayment->id);
        $this->assertSame(2, Payment::query()->count());
    }

    public function test_cross_order_allocations_overpayments_and_card_number_like_references_are_rejected(): void
    {
        [$order, $first] = $this->makeOrder();
        [$otherOrder, $otherItem] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);

        try {
            $this->service->post($cashier, $order, $this->paymentPayload(
                'cross-order-key',
                'cash-slip-4001',
                [['order_item_id' => $otherItem->id, 'amount' => '10.00']],
            ));
            $this->fail('An allocation from a different order must be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
        }

        try {
            $this->service->post($cashier, $order, $this->paymentPayload(
                'overpayment-key',
                'cash-slip-4002',
                [['order_item_id' => $first->id, 'amount' => '60.01']],
            ));
            $this->fail('An allocation above the line balance must be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
        }

        try {
            $this->service->post($cashier, $order, $this->paymentPayload(
                'card-number-key',
                '4111 1111 1111 1111',
                [['order_item_id' => $first->id, 'amount' => '10.00']],
                'card',
            ));
            $this->fail('A card-number-like reference must be rejected.');
        } catch (ValidationException) {
            $this->assertSame(0, Payment::query()->count());
        }
    }

    public function test_card_credentials_are_rejected_from_references_idempotency_keys_and_reasons(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);

        try {
            $this->service->post($cashier, $order, $this->paymentPayload(
                '4111111111111111',
                'cash-slip-card-key',
                [['order_item_id' => $first->id, 'amount' => '10.00']],
            ));
            $this->fail('Card-number-like idempotency keys must not be persisted.');
        } catch (ValidationException) {
            $this->assertSame(0, Payment::query()->count());
        }

        $original = $this->service->post($cashier, $order, $this->paymentPayload(
            'safe-source-key',
            'cash-slip-safe-source',
            [['order_item_id' => $first->id, 'amount' => '10.00']],
        ));

        try {
            $this->service->refund($cashier, $original, [
                'idempotency_key' => 'safe-refund-key',
                'method' => 'cash',
                'reference' => 'cash-refund-safe',
                'reason' => 'CVV 123',
                'allocations' => [['order_item_id' => $first->id, 'amount' => '1.00']],
            ]);
            $this->fail('Card security credentials must not be persisted in audit reasons.');
        } catch (ValidationException) {
            $this->assertSame(1, Payment::query()->count());
            $this->assertSame(0, AuditEvent::query()->where('action', AuditAction::PaymentRefunded->value)->count());
        }
    }

    public function test_refund_and_adjustment_create_linked_negative_allocations_without_over_refunding(): void
    {
        [$order, $first, $second] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);
        $original = $this->service->post($cashier, $order, $this->paymentPayload(
            'original-payment-key',
            'cash-slip-5001',
            [
                ['order_item_id' => $first->id, 'amount' => '60.00'],
                ['order_item_id' => $second->id, 'amount' => '40.00'],
            ],
        ));

        $refundPayload = [
            'idempotency_key' => 'partial-refund-key',
            'method' => 'cash',
            'reference' => 'cash-refund-5002',
            'reason' => 'Customer overcharge',
            'allocations' => [['order_item_id' => $first->id, 'amount' => '15.00']],
        ];
        $refund = $this->service->refund($cashier, $original, $refundPayload);
        $refundAuditCount = AuditEvent::query()->where('action', AuditAction::PaymentRefunded->value)->count();
        $refundRetry = $this->service->refund($cashier, $original, $refundPayload);

        $this->assertSame($refund->id, $refundRetry->id);
        $this->assertSame($refundAuditCount, AuditEvent::query()->where('action', AuditAction::PaymentRefunded->value)->count());
        $this->assertSame(PaymentTransactionType::Refund, $refund->transaction_type);
        $this->assertSame($original->id, $refund->related_payment_id);
        $this->assertSame('-15.00', $refund->amount);
        $this->assertSame('-15.00', (string) $refund->paymentItems()->value('amount'));
        $this->assertDatabaseHas('audit_events', ['action' => AuditAction::PaymentRefunded->value]);

        $adjustment = $this->service->adjust($cashier, $original, [
            'idempotency_key' => 'partial-adjustment-key',
            'method' => 'card',
            'reference' => 'card-adjust-5003',
            'reason' => 'Approved price adjustment',
            'allocations' => [['order_item_id' => $first->id, 'amount' => '5.00']],
        ]);
        $this->assertSame(PaymentTransactionType::Adjustment, $adjustment->transaction_type);
        $this->assertSame($original->id, $adjustment->related_payment_id);
        $this->assertSame('-5.00', $adjustment->amount);
        $this->assertDatabaseHas('audit_events', ['action' => AuditAction::PaymentAdjusted->value]);

        try {
            $this->service->refund($cashier, $original, [
                'idempotency_key' => 'over-refund-key',
                'method' => 'cash',
                'reference' => 'cash-refund-5004',
                'reason' => 'Excess refund',
                'allocations' => [['order_item_id' => $first->id, 'amount' => '41.00']],
            ]);
            $this->fail('Refund allocations cannot exceed the amount remaining on the original line.');
        } catch (ValidationException) {
            $this->assertSame(3, Payment::query()->count());
        }

        $billing = $this->service->billing($cashier, $order->order_number);
        $this->assertSame('80.00', $billing['totals']['paid_total']);
        $this->assertSame('20.00', $billing['totals']['balance_due']);
    }

    public function test_full_reversal_is_a_distinct_linked_negative_transaction_and_retry_is_safe(): void
    {
        [$order, $first, $second] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);
        $original = $this->service->post($cashier, $order, $this->paymentPayload(
            'reversal-source-key',
            'cash-slip-6001',
            [
                ['order_item_id' => $first->id, 'amount' => '60.00'],
                ['order_item_id' => $second->id, 'amount' => '40.00'],
            ],
        ));

        $reversal = $this->service->reverse($cashier, $original, 'Duplicate charge', 'cash-reversal-6002');
        $retry = $this->service->reverse($cashier, $original->fresh(), 'Duplicate charge', 'cash-reversal-6002');

        $this->assertSame($reversal->id, $retry->id);
        $this->assertSame(PaymentTransactionType::Reversal, $reversal->transaction_type);
        $this->assertSame($original->id, $reversal->reverses_payment_id);
        $this->assertNull($reversal->related_payment_id);
        $this->assertSame('-100.00', $reversal->amount);
        $this->assertSame(
            ['-60.00', '-40.00'],
            $reversal->paymentItems()->orderBy('order_item_id')->get()->pluck('amount')->all(),
        );
        $this->assertNotSame($original->receipt_number, $reversal->receipt_number);
        $this->assertSame(PaymentStatus::Reversed, $original->fresh()->status);
        $this->assertSame('100.00', $original->fresh()->amount);
        $this->assertSame('0.00', $this->service->billing($cashier, $order->order_number)['totals']['paid_total']);
        $this->assertSame(1, AuditEvent::query()->where('action', AuditAction::PaymentReversed->value)->count());
    }

    public function test_legacy_card_like_references_are_redacted_and_unallocated_reversals_do_not_count_as_paid(): void
    {
        [$order, $first, $second] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);
        $original = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '100.00',
            'method' => 'card',
            'reference' => '4111111111111111',
            'received_by' => $cashier->id,
            'status' => PaymentStatus::Reversed,
            'transaction_type' => PaymentTransactionType::Payment,
            'reversed_at' => now(),
            'reversal_reason' => 'Legacy full reversal',
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $original->id,
            'order_item_id' => $first->id,
            'amount' => '60.00',
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $original->id,
            'order_item_id' => $second->id,
            'amount' => '40.00',
        ]);
        $legacyReversal = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '-100.00',
            'method' => 'card',
            'reference' => 'Legacy reversal reference',
            'received_by' => $cashier->id,
            'transaction_type' => PaymentTransactionType::Payment,
            'reverses_payment_id' => $original->id,
        ]);

        $billing = $this->service->billing($cashier, $order->order_number);
        $originalRow = collect($billing['payments'])->firstWhere('id', $original->id);
        $reversalRow = collect($billing['payments'])->firstWhere('id', $legacyReversal->id);

        $this->assertSame('0.00', $billing['totals']['paid_total']);
        $this->assertSame('100.00', $billing['totals']['balance_due']);
        $this->assertSame('0.00', $billing['items'][0]['paid_amount']);
        $this->assertSame('[redacted]', $originalRow['reference']);
        $this->assertSame(PaymentTransactionType::Reversal->value, $reversalRow['transaction_type']);
        $this->assertSame('4111111111111111', $original->fresh()->reference);

        $receipt = $this->service->receipt($cashier, $original);
        $this->assertSame('[redacted]', $receipt['reference']);
        $this->assertSame('4111111111111111', $original->fresh()->reference);

        $resource = (new PaymentResource($original))->toArray(request());
        $this->assertSame('[redacted]', $resource['reference']);

        $this->service->post($cashier, $order, $this->paymentPayload(
            'post-legacy-reversed-balance',
            'cash-slip-after-legacy-reversal',
            [
                ['order_item_id' => $first->id, 'amount' => '60.00'],
                ['order_item_id' => $second->id, 'amount' => '40.00'],
            ],
        ));
        $reconciledBilling = $this->service->billing($cashier, $order->order_number);
        $this->assertSame('100.00', $reconciledBilling['totals']['paid_total']);
        $this->assertSame('0.00', $reconciledBilling['totals']['balance_due']);
    }

    public function test_refunds_and_reversals_require_unique_references_even_for_legacy_raw_references(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);
        $legacy = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '20.00',
            'method' => 'cash',
            'reference' => 'Legacy-Reference',
            'reference_fingerprint' => null,
            'received_by' => $cashier->id,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $legacy->id,
            'order_item_id' => $first->id,
            'amount' => '20.00',
        ]);

        try {
            $this->service->refund($cashier, $legacy, [
                'idempotency_key' => 'legacy-reference-key',
                'method' => 'cash',
                'reference' => ' legacy-reference ',
                'reason' => 'Reference collision',
                'allocations' => [['order_item_id' => $first->id, 'amount' => '1.00']],
            ]);
            $this->fail('New transactions must check duplicate references on legacy rows.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame(1, Payment::query()->count());
    }

    public function test_transaction_and_audit_roll_back_together_when_audit_fails(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser(RoleName::Cashier);
        $auditRecorder = Mockery::mock(RecordAuditEventService::class);
        $auditRecorder->shouldReceive('record')
            ->once()
            ->andThrow(new RuntimeException('Synthetic audit failure.'));
        $service = new ManagePaymentWorkflowService($auditRecorder);

        try {
            $service->post($cashier, $order, $this->paymentPayload(
                'audit-rollback-key',
                'cash-slip-7001',
                [['order_item_id' => $first->id, 'amount' => '10.00']],
            ));
            $this->fail('An audit write failure must abort payment posting.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic audit failure.', $exception->getMessage());
        }

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, PaymentItem::query()->count());
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_unauthorized_actor_cannot_post_payment_and_exact_order_lookup_is_required(): void
    {
        [$order, $first] = $this->makeOrder();
        $registration = $this->makeUser(RoleName::RegistrationStaff);

        try {
            $this->service->post($registration, $order, $this->paymentPayload(
                'unauthorized-key',
                'cash-slip-8001',
                [['order_item_id' => $first->id, 'amount' => '10.00']],
            ));
            $this->fail('Payment posting requires the Gate create ability.');
        } catch (AuthorizationException) {
            $this->assertSame(0, Payment::query()->count());
        }

        $cashier = $this->makeUser(RoleName::Cashier);
        try {
            $this->service->billing($cashier, $order->order_number.'-not-exact');
            $this->fail('Billing lookup must use the exact order number.');
        } catch (ModelNotFoundException) {
            $this->assertSame(0, Payment::query()->count());
        }
    }
}
