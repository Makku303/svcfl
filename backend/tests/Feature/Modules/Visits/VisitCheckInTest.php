<?php

namespace Tests\Feature\Modules\Visits;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C1-T2 (A1-D02): transactional check-in with atomic visit-number
 * allocation, idempotent replay, status history, and audit.
 */
class VisitCheckInTest extends TestCase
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

    public function test_registration_staff_can_check_in_a_patient(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-05-12',
            'contact_phone' => '09171234567',
            'email' => 'maria@example.com',
            'address' => '123 Rizal St',
        ]);

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'checkin-key-1',
            ])
            ->assertCreated()
            ->assertJsonPath('visit.patient_id', $patient->id)
            ->assertJsonPath('visit.status', 'checked_in')
            ->assertJsonPath('visit.status_label', 'Checked in')
            ->assertJsonPath('visit.registered_by', $staff->id)
            ->assertJsonPath('visit.registered_by_name', $staff->name)
            ->assertJsonPath('visit.patient.first_name', 'Maria')
            ->assertJsonMissingPath('visit.patient.contact_phone')
            ->assertJsonMissingPath('visit.patient.email')
            ->assertJsonMissingPath('visit.patient.address')
            ->assertJsonMissingPath('visit.status_history');

        $visitNumber = $response->json('visit.visit_number');
        $this->assertMatchesRegularExpression('/^\d{8}-\d{4}$/', $visitNumber);
        $this->assertStringStartsWith(now()->format('Ymd').'-', $visitNumber);
        $this->assertNotNull($response->json('visit.checked_in_at'));

        $this->assertDatabaseHas('visits', [
            'id' => $response->json('visit.id'),
            'patient_id' => $patient->id,
            'visit_number' => $visitNumber,
            'registered_by' => $staff->id,
            'status' => 'checked_in',
            'idempotency_key' => 'checkin-key-1',
        ]);
        $this->assertDatabaseHas('visit_status_histories', [
            'visit_id' => $response->json('visit.id'),
            'status' => 'checked_in',
            'actor_id' => $staff->id,
        ]);
    }

    public function test_check_in_is_audited_without_demographics(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'contact_phone' => '09171234567',
        ]);

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'checkin-audit-1',
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::VisitCheckedIn->value)
            ->where('entity_type', Visit::class)
            ->where('entity_id', $response->json('visit.id'))
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($staff->id, $event->actor_id);
        $this->assertSame($response->json('visit.visit_number'), $event->details['visit_number']);
        $this->assertSame($patient->id, $event->details['patient_id']);
        $this->assertArrayNotHasKey('first_name', $event->details ?? []);
        $this->assertArrayNotHasKey('contact_phone', $event->details ?? []);
        $this->assertArrayNotHasKey('email', $event->details ?? []);
    }

    public function test_sequential_check_ins_get_sequential_visit_numbers(): void
    {
        $staff = $this->makeUser('registration_staff');
        $first = Patient::factory()->create();
        $second = Patient::factory()->create();

        $one = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $first->id, 'idempotency_key' => 'seq-1'])
            ->assertCreated()
            ->json('visit.visit_number');

        $two = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $second->id, 'idempotency_key' => 'seq-2'])
            ->assertCreated()
            ->json('visit.visit_number');

        $prefix = now()->format('Ymd');
        $this->assertSame($prefix.'-0001', $one);
        $this->assertSame($prefix.'-0002', $two);
    }

    public function test_visit_number_continues_after_existing_visits_for_the_day(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create();

        // Seed a high sequence for today; the next allocation must
        // continue after the existing count, never reuse a number.
        Visit::factory()->count(3)->create([
            'patient_id' => $patient->id,
            'registered_by' => $staff->id,
        ]);

        $existingNumbers = Visit::query()->pluck('visit_number')->all();

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $patient->id, 'idempotency_key' => 'seq-continue'])
            ->assertCreated();

        $visitNumber = $response->json('visit.visit_number');
        $this->assertMatchesRegularExpression('/^\d{8}-\d{4}$/', $visitNumber);
        $this->assertNotContains($visitNumber, $existingNumbers);
        $this->assertSame(4, Visit::query()->count());
    }

    public function test_idempotent_replay_returns_the_original_visit_without_duplicates(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create();

        $first = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $patient->id, 'idempotency_key' => 'replay-1'])
            ->assertCreated();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $patient->id, 'idempotency_key' => 'replay-1'])
            ->assertOk()
            ->assertJsonPath('visit.id', $first->json('visit.id'))
            ->assertJsonPath('visit.visit_number', $first->json('visit.visit_number'));

        $this->assertSame(1, Visit::query()->count());
        $this->assertSame(1, AuditEvent::query()
            ->where('action', AuditAction::VisitCheckedIn->value)
            ->count());
        $this->assertSame(1, $first->json('visit.id') ? Visit::query()->first()->statusHistories()->count() : 0);
    }

    public function test_idempotency_key_reused_for_a_different_patient_is_a_conflict(): void
    {
        $staff = $this->makeUser('registration_staff');
        $first = Patient::factory()->create();
        $second = Patient::factory()->create();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $first->id, 'idempotency_key' => 'shared-key'])
            ->assertCreated();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $second->id, 'idempotency_key' => 'shared-key'])
            ->assertStatus(409);

        $this->assertSame(1, Visit::query()->count());
    }

    public function test_idempotency_key_reused_by_a_different_actor_is_a_conflict(): void
    {
        $staff = $this->makeUser('registration_staff');
        $lead = $this->makeUser('registration_lead');
        $patient = Patient::factory()->create();

        // Seed the original check-in directly; the HTTP call below is
        // made as the lead (a different actor reusing the key).
        Visit::factory()->create([
            'patient_id' => $patient->id,
            'registered_by' => $staff->id,
            'idempotency_key' => 'actor-key',
        ]);

        $this->actingAs($lead, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $patient->id, 'idempotency_key' => 'actor-key'])
            ->assertStatus(409);

        $this->assertSame(1, Visit::query()->count());
    }

    public function test_merged_patient_cannot_be_checked_in(): void
    {
        $staff = $this->makeUser('registration_staff');
        $survivor = Patient::factory()->create();
        $merged = Patient::factory()->create([
            'merged_into_patient_id' => $survivor->id,
            'merged_at' => now(),
        ]);

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $merged->id, 'idempotency_key' => 'merged-1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_unauthorized_role_cannot_check_in(): void
    {
        $cashier = $this->makeUser('cashier');
        $patient = Patient::factory()->create();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $patient->id, 'idempotency_key' => 'cashier-1'])
            ->assertForbidden();

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_unauthenticated_check_in_is_denied(): void
    {
        $patient = Patient::factory()->create();

        $this->postJson('/api/v1/visits', ['patient_id' => $patient->id, 'idempotency_key' => 'anon-1'])
            ->assertUnauthorized();

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_missing_idempotency_key_is_rejected(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $patient->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');
    }

    public function test_missing_patient_id_is_rejected(): void
    {
        $staff = $this->makeUser('registration_staff');

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['idempotency_key' => 'no-patient'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_nonexistent_patient_is_not_found(): void
    {
        $staff = $this->makeUser('registration_staff');

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => 999999, 'idempotency_key' => 'ghost-1'])
            ->assertNotFound();

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_visit_summary_includes_status_history(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = Patient::factory()->create(['first_name' => 'Juan', 'last_name' => 'Dela Cruz']);

        $created = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', ['patient_id' => $patient->id, 'idempotency_key' => 'summary-1'])
            ->assertCreated();

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/visits/'.$created->json('visit.id'))
            ->assertOk()
            ->assertJsonPath('visit.visit_number', $created->json('visit.visit_number'))
            ->assertJsonPath('visit.patient.first_name', 'Juan')
            ->assertJsonCount(1, 'visit.status_history')
            ->assertJsonPath('visit.status_history.0.status', 'checked_in')
            ->assertJsonPath('visit.status_history.0.status_label', 'Checked in')
            ->assertJsonPath('visit.status_history.0.actor_id', $staff->id);
    }

    public function test_unauthorized_role_cannot_view_visit_summary(): void
    {
        $staff = $this->makeUser('registration_staff');
        $cashier = $this->makeUser('cashier');
        $patient = Patient::factory()->create();

        $visit = Visit::factory()->create([
            'patient_id' => $patient->id,
            'registered_by' => $staff->id,
        ]);

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/visits/'.$visit->id)
            ->assertForbidden();
    }
}
