<?php

namespace Database\Factories;

use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentItem>
 */
class PaymentItemFactory extends Factory
{
    protected $model = PaymentItem::class;

    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory(),
            'order_item_id' => OrderItem::factory(),
            'amount' => fake()->randomFloat(2, 10, 1000),
        ];
    }
}
