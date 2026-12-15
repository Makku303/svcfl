<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationPriceRecord;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExaminationPriceRecord>
 */
class ExaminationPriceRecordFactory extends Factory
{
    protected $model = ExaminationPriceRecord::class;

    public function definition(): array
    {
        return [
            'examination_id' => Examination::factory(),
            'unit_price' => fake()->randomFloat(2, 10, 500),
            'effective_from' => now()->startOfDay(),
            'effective_to' => null,
            'recorded_by' => User::factory(),
        ];
    }
}
