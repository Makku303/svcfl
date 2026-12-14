<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ResultRevision>
 */
class ResultRevisionFactory extends Factory
{
    protected $model = ResultRevision::class;

    public function definition(): array
    {
        return [
            'result_id' => Result::factory(),
            'prior_value' => (string) fake()->randomFloat(2, 1, 100),
            'replacement_value' => (string) fake()->randomFloat(2, 1, 100),
            'reason' => fake()->sentence(),
            'revised_by' => User::factory(),
            'revised_at' => now(),
        ];
    }
}
