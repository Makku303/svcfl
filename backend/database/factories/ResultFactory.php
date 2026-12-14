<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Result>
 */
class ResultFactory extends Factory
{
    protected $model = Result::class;

    public function definition(): array
    {
        return [
            'ordered_examination_id' => OrderedExamination::factory(),
            'value' => (string) fake()->randomFloat(2, 1, 100),
            'unit' => null,
            'reference_range_snapshot' => null,
            'flag' => null,
            'status' => ResultStatus::Draft,
            'entry_source' => 'manual',
            'entered_by' => User::factory(),
            'entered_at' => now(),
            'authorized_by' => null,
            'authorized_at' => null,
            'reviewed_at' => null,
            'released_at' => null,
            'amended_at' => null,
        ];
    }
}
