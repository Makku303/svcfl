<?php

namespace Database\Factories;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditEventFactory>
 */
class AuditEventFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * Explicit because the model lives outside App\Models, so Laravel's
     * factory-name resolution cannot infer it (same fix as UserFactory).
     */
    protected $model = AuditEvent::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'actor_id' => User::factory(),
            'action' => AuditAction::StaffAccountCreated,
            'entity_type' => User::class,
            'entity_id' => User::factory(),
            'subject_id' => User::factory(),
            'details' => null,
            'ip_address' => null,
        ];
    }
}
