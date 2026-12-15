<?php

namespace Tests\Feature\Modules\PatientRegistry;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Exceptions\RegistrationIdempotencyKeyConflictException;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\PatientRegistry\Services\ManagePatientRegistryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C1-T1 (A1-D01): registration creates a new record, surfaces exact
 * name + DOB candidates for review, and never auto-merges.
 */
class PatientRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_registration_creates_patient_and_returns_no_candidates_when_unique(): void
    {
        $staff = $this->makeUser('registration_staff');

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'date_of_birth' => '1990-05-12',
                'contact_phone' => '09171234567',
            ])
            ->assertCreated()
            ->assertJsonPath('patient.first_name', 'Maria')
            ->assertJsonPath('patient.last_name', 'Santos')
            ->assertJsonCount(0, 'candidates');

        $this->assertDatabaseHas('patients', [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
        ]);
    }

    public function test_registration_with_exact_match_returns_candidate_without_merging(): void
    {
        $staff = $this->makeUser('registration_staff');
        $existing = Patient::factory()->create([
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '2000-01-01',
            'contact_phone' => '09170001111',
        ]);

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Juan',
                'last_name' => 'Dela Cruz',
                'date_of_birth' => '2000-01-01',
                'contact_phone' => '09170002222',
            ])
            ->assertCreated()
            ->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.id', $existing->id)
            ->assertJsonPath('candidates.0.contact_phone_last4', '1111')
            ->assertJsonMissingPath('candidates.0.contact_phone');

        $newId = $response->json('patient.id');

        // Never auto-merged: both records stay active and separate.
        $this->assertSame(2, Patient::query()->count());
        $this->assertNull(Patient::query()->findOrFail($existing->id)->merged_into_patient_id);
        $this->assertNull(Patient::query()->findOrFail($newId)->merged_into_patient_id);
    }

    public function test_registration_is_audited_without_demographics(): void
    {
        $staff = $this->makeUser('registration_staff');

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'date_of_birth' => '1990-05-12',
                'contact_phone' => '09171234567',
                'email' => 'maria@example.com',
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::PatientRegistered->value)
            ->where('entity_type', Patient::class)
            ->where('entity_id', $response->json('patient.id'))
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($staff->id, $event->actor_id);
        $this->assertSame($response->json('patient.id'), $event->details['patient_id']);
        $this->assertArrayNotHasKey('first_name', $event->details ?? []);
        $this->assertArrayNotHasKey('contact_phone', $event->details ?? []);
        $this->assertArrayNotHasKey('email', $event->details ?? []);
    }

    public function test_unauthorized_role_cannot_register_patient(): void
    {
        $cashier = $this->makeUser('cashier');

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
            ])
            ->assertForbidden();

        $this->assertSame(0, Patient::query()->count());
    }

    public function test_unauthenticated_registration_is_denied(): void
    {
        $this->postJson('/api/v1/patients', ['first_name' => 'Maria'])
            ->assertUnauthorized();
    }

    public function test_idempotent_replay_returns_original_without_duplicate_or_second_audit(): void
    {
        $staff = $this->makeUser('registration_staff');

        $payload = [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-05-12',
            'contact_phone' => '09171234567',
            'idempotency_key' => 'reg-replay-1',
        ];

        $first = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', $payload)
            ->assertCreated();

        $second = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', $payload)
            ->assertCreated();

        $this->assertSame($first->json('patient.id'), $second->json('patient.id'));
        $this->assertSame(1, Patient::query()->count());
        $this->assertSame(1, AuditEvent::query()
            ->where('action', AuditAction::PatientRegistered->value)
            ->count());
    }

    public function test_idempotency_key_reused_by_different_actor_is_a_conflict(): void
    {
        // Within one test method the stateful session guard keeps the
        // first actingAs user (see C1-T3 note), so the cross-actor
        // replay is exercised at the service boundary instead.
        $staff = $this->makeUser('registration_staff');
        $other = $this->makeUser('registration_lead');

        $payload = [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'idempotency_key' => 'reg-actor-1',
        ];

        $service = app(ManagePatientRegistryService::class);
        $service->register($staff, $payload);

        try {
            $service->register($other, $payload);
            $this->fail('Expected RegistrationIdempotencyKeyConflictException.');
        } catch (RegistrationIdempotencyKeyConflictException $exception) {
            $this->assertSame(409, $exception->status());
        }

        $this->assertSame(1, Patient::query()->count());
    }

    public function test_idempotency_key_reused_with_different_payload_is_a_conflict(): void
    {
        $staff = $this->makeUser('registration_staff');

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'idempotency_key' => 'reg-payload-1',
            ])
            ->assertCreated();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Juan',
                'last_name' => 'Dela Cruz',
                'idempotency_key' => 'reg-payload-1',
            ])
            ->assertStatus(409);

        $this->assertSame(1, Patient::query()->count());
    }

    public function test_registration_without_idempotency_key_still_creates_separate_records(): void
    {
        $staff = $this->makeUser('registration_staff');

        $payload = ['first_name' => 'Maria', 'last_name' => 'Santos'];

        $this->actingAs($staff, 'web')->postJson('/api/v1/patients', $payload)->assertCreated();
        $this->actingAs($staff, 'web')->postJson('/api/v1/patients', $payload)->assertCreated();

        $this->assertSame(2, Patient::query()->count());
    }

    public function test_invalid_date_of_birth_is_rejected(): void
    {
        $staff = $this->makeUser('registration_staff');

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Maria',
                'date_of_birth' => '2999-01-01',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_of_birth');
    }
}
