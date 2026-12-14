<?php

namespace Database\Factories;

use App\Modules\PatientRegistry\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Patient>
 */
class PatientFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * Explicit because the model lives outside App\Models, so Laravel's
     * factory-name resolution cannot infer it (same fix as UserFactory).
     */
    protected $model = Patient::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            //
        ];
    }
}
