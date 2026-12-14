<?php

namespace Database\Factories;

use App\Modules\Catalog\Models\Examination;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Examination>
 */
class ExaminationFactory extends Factory
{
    protected $model = Examination::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        self::$sequence++;

        return [
            'code' => sprintf('EXAM-%04d', self::$sequence),
            'name' => fake()->words(2, true).' examination',
            'description' => fake()->sentence(),
            'specimen_type' => fake()->randomElement(['blood', 'urine', 'serum']),
            'preparation_instructions' => fake()->sentence(),
            'unit_price' => fake()->randomFloat(2, 10, 500),
            'unit' => null,
            'reference_range' => null,
            'critical_threshold' => null,
            'is_active' => true,
        ];
    }
}
