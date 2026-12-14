<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Models\SpecimenEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpecimenEvent>
 */
class SpecimenEventFactory extends Factory
{
    protected $model = SpecimenEvent::class;

    public function definition(): array
    {
        return [
            'specimen_id' => Specimen::factory(),
            'event_type' => 'collected',
            'actor_id' => User::factory(),
            'occurred_at' => now(),
            'details' => null,
        ];
    }
}
