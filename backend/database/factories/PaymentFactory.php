<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\PaymentStatus;
use App\Modules\Orders\Enums\PaymentTransactionType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        self::$sequence++;

        return [
            'order_id' => Order::factory(),
            'amount' => fake()->randomFloat(2, 10, 1000),
            'method' => fake()->randomElement(['cash', 'card']),
            'reference' => null,
            'receipt_number' => sprintf('RCPT-%s-%04d', now()->format('Ymd'), self::$sequence),
            'received_by' => User::factory(),
            'received_at' => now(),
            'status' => PaymentStatus::Posted,
            'transaction_type' => PaymentTransactionType::Payment,
            'related_payment_id' => null,
            'idempotency_key' => null,
            'idempotency_payload_hash' => null,
            'reference_fingerprint' => null,
            'reversed_at' => null,
            'reversal_reason' => null,
            'reverses_payment_id' => null,
        ];
    }
}
