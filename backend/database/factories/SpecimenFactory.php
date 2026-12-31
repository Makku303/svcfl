<?php

namespace Database\Factories;

use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Specimen>
 */
class SpecimenFactory extends Factory
{
    protected $model = Specimen::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        self::$sequence++;

        return [
            'ordered_examination_id' => OrderedExamination::factory(),
            'accession_number' => sprintf('ACC-%s-%04d', now()->format('Ymd'), self::$sequence),
            'barcode_identifier' => sprintf('BC-%s-%04d', now()->format('Ymd'), self::$sequence),
            'specimen_type' => fake()->randomElement(['blood', 'urine', 'serum']),
            'status' => SpecimenStatus::AwaitingCollection,
            'collected_by' => null,
            'collected_at' => null,
            'received_by' => null,
            'received_at' => null,
            'rejected_at' => null,
            'recollection_required_at' => null,
            'replaces_specimen_id' => null,
            'rejection_reason_code' => null,
            'rejection_reason_detail' => null,
        ];
    }
}
