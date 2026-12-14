<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Visits\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        self::$sequence++;

        return [
            'visit_id' => Visit::factory(),
            'order_number' => sprintf('ORD-%s-%04d', now()->format('Ymd'), self::$sequence),
            'ordered_by' => User::factory(),
            'source' => 'walk_in',
            'status' => OrderStatus::Placed,
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ];
    }
}
