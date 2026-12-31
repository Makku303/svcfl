<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderedExamination>
 */
class OrderedExaminationFactory extends Factory
{
    protected $model = OrderedExamination::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'order_item_id' => OrderItem::factory(),
            'examination_id' => Examination::factory(),
            'package_id' => null,
            'package_version_id' => null,
            'package_item_id' => null,
            'description_snapshot' => fake()->sentence(),
            'specimen_type_snapshot' => fake()->randomElement(['blood', 'urine', 'serum']),
            'status' => OrderedExaminationStatus::Pending,
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ];
    }
}
