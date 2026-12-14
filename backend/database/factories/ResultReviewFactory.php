<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ResultReview>
 */
class ResultReviewFactory extends Factory
{
    protected $model = ResultReview::class;

    public function definition(): array
    {
        return [
            'result_id' => Result::factory(),
            'reviewer_id' => User::factory(),
            'decision' => 'approved',
            'reason' => null,
            'reviewed_at' => now(),
        ];
    }
}
