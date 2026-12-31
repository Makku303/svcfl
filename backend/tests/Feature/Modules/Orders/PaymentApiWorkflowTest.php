<?php

namespace Tests\Feature\Modules\Orders;

use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\PaymentStatus;
use App\Modules\Orders\Http\Resources\PaymentResource;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentItem;
use App\Modules\Results\Models\Result;
use App\Modules\Specimens\Models\Specimen;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentApiWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create(['role_id' => $role->id]);
    }

    protected function makeOrder(): array
    {
        $orderedBy = $this->makeUser('registration_staff');
        $order = Order::factory()->create([
            'ordered_by' => $orderedBy->id,
            'status' => OrderStatus::Placed,
        ]);
        $first = OrderItem::factory()->create([
            'order_id' => $order->id,
            'description_snapshot' => 'Synthetic CBC',
            'unit_price_snapshot' => '60.00',
            'quantity' => 1,
            'line_total_snapshot' => '60.00',
        ]);
        $second = OrderItem::factory()->create([
            'order_id' => $order->id,
            'description_snapshot' => 'Synthetic glucose',
            'unit_price_snapshot' => '40.00',
            'quantity' => 1,
            'line_total_snapshot' => '40.00',
        ]);

        return [$order, $first, $second];
    }

    protected function postPayload(string $key, array $allocations, string $reference = 'SYNTH-CASH-001'): array
    {
        return [
            'idempotency_key' => $key,
            'method' => 'cash',
            'reference' => $reference,
            'allocations' => $allocations,
        ];
    }

    protected function adjustmentPayload(string $key, array $allocations, string $reference, string $reason): array
    {
        return [
            'idempotency_key' => $key,
            'method' => 'cash',
            'reference' => $reference,
            'reason' => $reason,
            'allocations' => $allocations,
        ];
    }

    public function test_cashier_can_lookup_exact_order_number_and_post_partial_allocations(): void
    {
        [$order, $first, $second] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/billing/orders?order_number='.urlencode($order->order_number))
            ->assertOk()
            ->assertJsonPath('billing.order_number', $order->order_number)
            ->assertJsonPath('billing.totals.balance_due', '100.00');

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/billing/orders?order_number='.urlencode(substr($order->order_number, 0, -1).'X'))
            ->assertNotFound();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $this->postPayload(
                'payment-partial-001',
                [
                    ['order_item_id' => $first->id, 'amount' => '35.00'],
                    ['order_item_id' => $second->id, 'amount' => '15.00'],
                ],
            ))
            ->assertCreated()
            ->assertJsonPath('payment.amount', '50.00')
            ->assertJsonCount(2, 'payment.allocations')
            ->assertJsonPath('payment.allocations.0.order_item_id', $first->id)
            ->assertJsonPath('payment.allocations.1.order_item_id', $second->id);

        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
        $this->assertSame(2, PaymentItem::query()->count());
        $this->assertSame('35.00', (string) PaymentItem::query()->where('order_item_id', $first->id)->value('amount'));
        $this->assertSame('15.00', (string) PaymentItem::query()->where('order_item_id', $second->id)->value('amount'));
    }

    public function test_non_cashier_is_denied_posting_and_reversal(): void
    {
        [$order, $first] = $this->makeOrder();
        $staff = $this->makeUser('registration_staff');
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '40.00',
            'status' => PaymentStatus::Posted,
        ]);

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $this->postPayload(
                'payment-denied-001',
                [['order_item_id' => $first->id, 'amount' => '40.00']],
            ))
            ->assertForbidden();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/payments/'.$payment->id.'/reverse', [
                'reason' => 'Synthetic reversal',
                'reference' => 'SYNTH-REV-DENIED-001',
            ])
            ->assertForbidden();

        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
    }

    public function test_request_retry_does_not_duplicate_payment_or_audit_and_changed_payload_conflicts(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');
        $payload = $this->postPayload(
            'payment-retry-001',
            [['order_item_id' => $first->id, 'amount' => '60.00']],
        );

        $firstResponse = $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $payload)
            ->assertCreated();
        $auditCount = AuditEvent::query()->count();

        $retry = $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $payload)
            ->assertCreated();

        $this->assertSame($firstResponse->json('payment.id'), $retry->json('payment.id'));
        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
        $this->assertSame($auditCount, AuditEvent::query()->count());

        $changed = $payload;
        $changed['allocations'][0]['amount'] = '61.00';
        $changed['reference'] = 'SYNTH-CASH-CHANGED';
        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $changed)
            ->assertConflict();

        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
        $this->assertSame($auditCount, AuditEvent::query()->count());
    }

    public function test_rejects_cross_order_object_mismatch_and_overpayment(): void
    {
        [$order, $first] = $this->makeOrder();
        [$otherOrder, $otherFirst] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $this->postPayload(
                'payment-mismatch-001',
                [['order_item_id' => $otherFirst->id, 'amount' => '10.00']],
            ))
            ->assertUnprocessable();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $this->postPayload(
                'payment-overpay-001',
                [['order_item_id' => $first->id, 'amount' => '101.00']],
            ))
            ->assertUnprocessable();

        $this->assertSame(0, Payment::query()->whereIn('order_id', [$order->id, $otherOrder->id])->count());
    }

    public function test_rejects_over_refund_unsupported_methods_and_card_number_like_reference(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '40.00',
            'method' => 'cash',
            'reference' => 'SYNTH-CASH-ORIGINAL',
            'status' => PaymentStatus::Posted,
            'received_by' => $cashier->id,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $first->id,
            'amount' => '40.00',
        ]);

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/payments/'.$payment->id.'/refund', $this->adjustmentPayload(
                'refund-overpay-001',
                [['order_item_id' => $first->id, 'amount' => '40.01']],
                'SYNTH-REFUND-EXCESS',
                'Synthetic excess',
            ))
            ->assertUnprocessable();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/payments/'.$payment->id.'/reverse', [
                'reason' => 'Synthetic duplicate reference',
                'reference' => 'SYNTH-CASH-ORIGINAL',
            ])
            ->assertConflict();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', [
                ...$this->postPayload('payment-method-001', [['order_item_id' => $first->id, 'amount' => '10.00']], 'SYNTH-CRYPTO-001'),
                'method' => 'crypto',
            ])
            ->assertUnprocessable();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', [
                ...$this->postPayload('payment-card-ref-001', [['order_item_id' => $first->id, 'amount' => '10.00']], '4111111111111111'),
                'method' => 'card',
                'reference' => '4111111111111111',
            ])
            ->assertUnprocessable();

        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
    }

    public function test_failed_transaction_leaves_no_partial_payment_allocation_or_audit(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');
        $paymentCount = Payment::query()->count();
        $paymentItemCount = PaymentItem::query()->count();
        $auditCount = AuditEvent::query()->count();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $this->postPayload(
                'payment-failed-001',
                [
                    ['order_item_id' => $first->id, 'amount' => '60.00'],
                    ['order_item_id' => 999999999, 'amount' => '40.00'],
                ],
            ))
            ->assertUnprocessable();

        $this->assertSame($paymentCount, Payment::query()->count());
        $this->assertSame($paymentItemCount, PaymentItem::query()->count());
        $this->assertSame($auditCount, AuditEvent::query()->count());
    }

    public function test_refund_reversal_history_and_receipt_amount_are_linked_and_append_only(): void
    {
        [$order, $first, $second] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '100.00',
            'method' => 'cash',
            'reference' => 'SYNTH-CASH-ORIGINAL',
            'receipt_number' => 'RCPT-SYNTH-0001',
            'received_by' => $cashier->id,
            'status' => PaymentStatus::Posted,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $first->id,
            'amount' => '60.00',
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $second->id,
            'amount' => '40.00',
        ]);

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/payments/'.$payment->id.'/receipt')
            ->assertOk()
            ->assertJsonPath('receipt.receipt_number', 'RCPT-SYNTH-0001')
            ->assertJsonPath('receipt.amount', '100.00');

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/payments/'.$payment->id.'/refund', $this->adjustmentPayload(
                'refund-synthetic-001',
                [['order_item_id' => $first->id, 'amount' => '20.00']],
                'SYNTH-REFUND-001',
                'Synthetic duplicate charge',
            ))
            ->assertCreated();

        $reversalPayment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '100.00',
            'method' => 'cash',
            'reference' => 'SYNTH-CASH-FULL-REVERSAL',
            'receipt_number' => 'RCPT-SYNTH-0002',
            'received_by' => $cashier->id,
            'status' => PaymentStatus::Posted,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $reversalPayment->id,
            'order_item_id' => $first->id,
            'amount' => '60.00',
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $reversalPayment->id,
            'order_item_id' => $second->id,
            'amount' => '40.00',
        ]);

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/payments/'.$reversalPayment->id.'/reverse', [
                'reason' => 'Synthetic full reversal',
                'reference' => 'SYNTH-REV-001',
            ])
            ->assertCreated();

        $reversalPayment->refresh();
        $this->assertSame(PaymentStatus::Reversed, $reversalPayment->status);
        $this->assertSame('100.00', (string) $reversalPayment->amount);

        $linked = Payment::query()->where('reverses_payment_id', $reversalPayment->id)->get();
        $this->assertGreaterThanOrEqual(1, $linked->count());
        $this->assertSame('-100.00', (string) $linked->firstWhere('amount', '-100.00')->amount);

        $refund = Payment::query()->where('transaction_type', 'refund')->where('related_payment_id', $payment->id)->first();
        $this->assertNotNull($refund);
        $this->assertSame('-20.00', (string) $refund->amount);
        $this->assertSame('-20.00', (string) $refund->paymentItems()->where('order_item_id', $first->id)->value('amount'));
    }

    public function test_legacy_sensitive_reference_is_preserved_in_database_and_redacted_from_api_responses(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');
        $rawReference = '4111111111111111';

        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '100.00',
            'method' => 'card',
            'reference' => $rawReference,
            'reference_fingerprint' => null,
            'receipt_number' => 'RCPT-SYNTH-LEGACY-0001',
            'received_by' => $cashier->id,
            'status' => PaymentStatus::Posted,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $first->id,
            'amount' => '100.00',
        ]);

        $this->assertSame($rawReference, $payment->fresh()->reference);

        $billingResponse = $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/billing/orders?order_number='.urlencode($order->order_number))
            ->assertOk()
            ->assertJsonPath('billing.payments.0.reference', '[redacted]');
        $this->assertStringNotContainsString($rawReference, $billingResponse->getContent());

        $receiptResponse = $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/payments/'.$payment->id.'/receipt')
            ->assertOk()
            ->assertJsonPath('receipt.reference', '[redacted]');
        $this->assertStringNotContainsString($rawReference, $receiptResponse->getContent());

        $resource = (new PaymentResource($payment->fresh()))->toArray(request());
        $this->assertSame('[redacted]', $resource['reference']);
        $this->assertStringNotContainsString($rawReference, json_encode($resource, JSON_THROW_ON_ERROR));

        $this->assertSame($rawReference, $payment->fresh()->reference);
    }

    public function test_adjustment_creates_a_linked_auditable_transaction(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'amount' => '100.00',
            'method' => 'cash',
            'reference' => 'SYNTH-CASH-ADJUST-ORIGINAL',
            'received_by' => $cashier->id,
            'status' => PaymentStatus::Posted,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $first->id,
            'amount' => '100.00',
        ]);

        $before = AuditEvent::query()->count();
        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/payments/'.$payment->id.'/adjustment', $this->adjustmentPayload(
                'adjustment-synthetic-001',
                [['order_item_id' => $first->id, 'amount' => '5.00']],
                'SYNTH-ADJUST-001',
                'Synthetic approved discount',
            ))
            ->assertCreated();

        $this->assertGreaterThan($before, AuditEvent::query()->count());
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'related_payment_id' => $payment->id,
        ]);

        $adjustment = Payment::query()->where('transaction_type', 'adjustment')->where('related_payment_id', $payment->id)->first();
        $this->assertNotNull($adjustment);
        $this->assertSame('-5.00', (string) $adjustment->amount);
        $this->assertSame('-5.00', (string) $adjustment->paymentItems()->where('order_item_id', $first->id)->value('amount'));
    }

    public function test_payment_state_does_not_change_order_specimen_or_result_lifecycle(): void
    {
        [$order, $first] = $this->makeOrder();
        $cashier = $this->makeUser('cashier');
        $orderedExamination = OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'order_item_id' => $first->id,
        ]);
        $specimen = Specimen::factory()->create([
            'ordered_examination_id' => $orderedExamination->id,
        ]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $orderedExamination->id,
        ]);

        $orderStatus = $order->status;
        $specimenStatus = $specimen->status;
        $resultStatus = $result->status;

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/orders/'.$order->order_number.'/payments', $this->postPayload(
                'payment-lifecycle-001',
                [['order_item_id' => $first->id, 'amount' => '60.00']],
            ))
            ->assertCreated();

        $this->assertEquals($orderStatus, $order->fresh()->status);
        $this->assertEquals($specimenStatus, $specimen->fresh()->status);
        $this->assertEquals($resultStatus, $result->fresh()->status);
    }
}
