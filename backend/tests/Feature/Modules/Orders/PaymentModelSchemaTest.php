<?php

namespace Tests\Feature\Modules\Orders;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\PaymentTransactionType;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentItem;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentModelSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_defaults_preserve_existing_payment_fixtures(): void
    {
        $payment = Payment::factory()->create();

        $this->assertSame(PaymentTransactionType::Payment, $payment->transaction_type);
        $this->assertNull($payment->related_payment_id);
        $this->assertNull($payment->idempotency_key);
        $this->assertNull($payment->idempotency_payload_hash);
        $this->assertNull($payment->reference_fingerprint);
    }

    public function test_refunds_link_to_original_and_full_reversals_keep_their_existing_link(): void
    {
        $original = Payment::factory()->create();
        $refund = Payment::factory()->create([
            'transaction_type' => PaymentTransactionType::Refund,
            'related_payment_id' => $original->id,
        ]);
        $reversal = Payment::factory()->create([
            'transaction_type' => PaymentTransactionType::Reversal,
            'reverses_payment_id' => $original->id,
        ]);

        $this->assertSame(PaymentTransactionType::Refund, $refund->fresh()->transaction_type);
        $this->assertSame($original->id, $refund->relatedPayment->id);
        $this->assertTrue($original->relatedTransactions->contains($refund));
        $this->assertSame(PaymentTransactionType::Reversal, $reversal->fresh()->transaction_type);
        $this->assertSame($original->id, $reversal->reversesPayment->id);
        $this->assertTrue($original->reversalTransactions->contains($reversal));
    }

    public function test_reference_fingerprint_is_unique_but_legacy_raw_references_are_not_rewritten(): void
    {
        $legacyAttributes = [
            'method' => 'card',
            'reference' => 'LEGACY-REF-1',
            'reference_fingerprint' => null,
        ];
        $legacyFirst = Payment::factory()->create($legacyAttributes);
        $legacySecond = Payment::factory()->create($legacyAttributes);

        $this->assertSame('LEGACY-REF-1', $legacyFirst->reference);
        $this->assertSame('LEGACY-REF-1', $legacySecond->reference);
        $this->assertNull($legacyFirst->reference_fingerprint);
        $this->assertNull($legacySecond->reference_fingerprint);

        $fingerprint = hash('sha256', 'card|NEW-REF-1');
        Payment::factory()->create([
            'method' => 'card',
            'reference' => 'NEW-REF-1',
            'reference_fingerprint' => $fingerprint,
        ]);

        $this->expectException(QueryException::class);
        Payment::factory()->create([
            'method' => 'card',
            'reference' => 'NEW-REF-1',
            'reference_fingerprint' => $fingerprint,
        ]);
    }

    public function test_migration_classifies_legacy_reversals_without_rewriting_references_or_amounts(): void
    {
        $connection = 'payment_migration_test';
        $originalDefault = config('database.default');
        config([
            'database.default' => $connection,
            "database.connections.{$connection}" => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge($connection);

        try {
            Schema::create('payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('received_by');
                $table->decimal('amount', 12, 2);
                $table->string('method');
                $table->string('reference')->nullable();
                $table->unsignedBigInteger('reverses_payment_id')->nullable();
                $table->timestamps();
            });

            DB::table('payments')->insert([
                [
                    'id' => 1,
                    'received_by' => 10,
                    'amount' => 125.50,
                    'method' => 'card',
                    'reference' => 'SHARED-LEGACY-REF',
                    'reverses_payment_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'id' => 2,
                    'received_by' => 10,
                    'amount' => -125.50,
                    'method' => 'card',
                    'reference' => 'SHARED-LEGACY-REF',
                    'reverses_payment_id' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);

            $migration = require database_path('migrations/2026_12_31_000002_add_payment_transaction_links_and_idempotency.php');
            $migration->up();

            $original = DB::table('payments')->where('id', 1)->first();
            $reversal = DB::table('payments')->where('id', 2)->first();

            $this->assertSame('payment', $original->transaction_type);
            $this->assertSame('reversal', $reversal->transaction_type);
            $this->assertSame('SHARED-LEGACY-REF', $original->reference);
            $this->assertSame('SHARED-LEGACY-REF', $reversal->reference);
            $this->assertEquals(125.50, $original->amount);
            $this->assertEquals(-125.50, $reversal->amount);
            $this->assertNull($original->reference_fingerprint);
            $this->assertNull($reversal->reference_fingerprint);
        } finally {
            DB::purge($connection);
            config(['database.default' => $originalDefault]);
        }
    }

    public function test_idempotency_key_is_unique_per_receiver_and_nullable_for_legacy_records(): void
    {
        $firstReceiver = User::factory()->create();
        $secondReceiver = User::factory()->create();

        Payment::factory()->create([
            'received_by' => $firstReceiver->id,
            'idempotency_key' => 'post-payment-1',
            'idempotency_payload_hash' => str_repeat('a', 64),
        ]);
        Payment::factory()->create([
            'received_by' => $secondReceiver->id,
            'idempotency_key' => 'post-payment-1',
        ]);
        Payment::factory()->create(['received_by' => $firstReceiver->id]);
        Payment::factory()->create(['received_by' => $firstReceiver->id]);

        $this->expectException(QueryException::class);
        Payment::factory()->create([
            'received_by' => $firstReceiver->id,
            'idempotency_key' => 'post-payment-1',
        ]);
    }

    public function test_receipt_numbers_remain_independently_unique(): void
    {
        Payment::factory()->create(['receipt_number' => 'RCPT-MODEL-1']);

        $this->expectException(QueryException::class);
        Payment::factory()->create(['receipt_number' => 'RCPT-MODEL-1']);
    }

    public function test_signed_allocations_can_sum_to_the_transaction_amount(): void
    {
        $payment = Payment::factory()->create(['amount' => 75.00]);
        $positiveItem = OrderItem::factory()->create();
        $negativeItem = OrderItem::factory()->create();

        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $positiveItem->id,
            'amount' => 100.00,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => $negativeItem->id,
            'amount' => -25.00,
        ]);

        $this->assertEquals(75.00, $payment->fresh()->paymentItems->sum('amount'));
    }

    public function test_linked_transactions_and_allocations_prevent_payment_deletion(): void
    {
        $payment = Payment::factory()->create();
        Payment::factory()->create([
            'transaction_type' => PaymentTransactionType::Refund,
            'related_payment_id' => $payment->id,
        ]);
        PaymentItem::factory()->create([
            'payment_id' => $payment->id,
            'order_item_id' => OrderItem::factory(),
        ]);

        $this->expectException(QueryException::class);
        $payment->delete();
    }
}
