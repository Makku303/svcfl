<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Enums\VisitStatus;
use App\Modules\Visits\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Visit>
 */
class VisitFactory extends Factory
{
    protected $model = Visit::class;

    private static int $sequence = 0;

    public function definition(): array
    {
        self::$sequence++;

        return [
            'patient_id' => Patient::factory(),
            'visit_number' => sprintf('%s-%04d', now()->format('Ymd'), self::$sequence),
            'checked_in_at' => now(),
            'registered_by' => User::factory(),
            'status' => VisitStatus::CheckedIn,
            'completed_at' => null,
            'cancelled_at' => null,
            'cancellation_reason' => null,
        ];
    }
}
