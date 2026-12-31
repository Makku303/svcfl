<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    public function definition(): array
    {
        $examination = Examination::factory();
        $unitPrice = fake()->randomFloat(2, 10, 500);

        return [
            'order_id' => Order::factory(),
            'line_type' => 'examination',
            'examination_id' => $examination,
            'package_id' => null,
            'description_snapshot' => fake()->sentence(),
            'unit_price_snapshot' => $unitPrice,
            'quantity' => 1,
            'line_total_snapshot' => $unitPrice,
        ];
    }

    public function forPackage(): static
    {
        return $this->state(fn (array $attributes) => [
            'line_type' => 'package',
            'examination_id' => null,
            'package_id' => Package::factory(),
        ]);
    }
}
