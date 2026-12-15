<?php

namespace Tests\Feature\Modules\Visits;

use App\Modules\IdentityAccess\Enums\AccountStatus;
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
 * C1-T3 (A1-D02, A1-D10): privacy and edge-case verification for the
 * visit surface — exact minimized response shapes, the full
 * unauthorized-access matrix, duplicate submissions, and
 * visit-number collisions (including a gapped day sequence).
 */
class VisitPrivacyEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName, AccountStatus $status = AccountStatus::Active): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'account_status' => $status,
            'activated_at' => $status === AccountStatus::Active ? now() : null,
        ]);
    }

    protected function richPatient(array $overrides = []): Patient
    {
        return Patient::factory()->create(array_merge([
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-05-12',
            'sex' => 'Female',
            'contact_phone' => '09171234567',
            'email' => 'maria@example.com',
            'address' => '123 Secret Street',
        ], $overrides));
    }

    public function test_check_in_response_exposes_exactly_the_minimized_field_set(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'privacy-shape-1',
            ])
            ->assertCreated();

        $visit = $response->json('visit');

        $this->assertSame(
            ['id', 'first_name', 'last_name', 'date_of_birth'],
            array_keys($visit['patient']),
        );
        $this->assertArrayNotHasKey('idempotency_key', $visit);
        $this->assertArrayNotHasKey('status_history', $visit);

        $this->assertStringNotContainsString('09171234567', $response->getContent());
        $this->assertStringNotContainsString('maria@example.com', $response->getContent());
        $this->assertStringNotContainsString('123 Secret Street', $response->getContent());
        $this->assertStringNotContainsString('Female', $response->getContent());
    }

    public function test_visit_summary_patient_is_minimized_and_history_is_present(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();

        $created = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'privacy-shape-2',
            ])
            ->assertCreated();

        $response = $this->actingAs($staff, 'web')
            ->getJson('/api/v1/visits/'.$created->json('visit.id'))
            ->assertOk();

        $visit = $response->json('visit');

        $this->assertSame(
            ['id', 'first_name', 'last_name', 'date_of_birth'],
            array_keys($visit['patient']),
        );
        $this->assertArrayHasKey('status_history', $visit);
        $this->assertStringNotContainsString('09171234567', $response->getContent());
        $this->assertStringNotContainsString('maria@example.com', $response->getContent());
        $this->assertStringNotContainsString('123 Secret Street', $response->getContent());
    }

    public function test_non_registration_roles_are_denied_by_visit_policy(): void
    {
        $policy = app(\App\Modules\Visits\Policies\VisitPolicy::class);
        $visit = Visit::factory()->create();

        foreach (['administrator', 'cashier', 'collection_staff', 'bench_staff', 'result_reviewer', 'result_authorizer', 'result_release_staff', 'catalog_administrator', 'auditor'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->assertFalse($policy->create($user), $roleName);
            $this->assertFalse($policy->view($user, $visit), $roleName);
        }
    }

    public function test_cashier_is_denied_check_in_and_summary_over_http(): void
    {
        $cashier = $this->makeUser('cashier');
        $patient = $this->richPatient();
        $visit = Visit::factory()->create(['patient_id' => $patient->id]);

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'probe-cashier',
            ])
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/visits/'.$visit->id)
            ->assertForbidden();

        // Denied attempts created no visits and no audit rows.
        $this->assertSame(1, Visit::query()->count());
        $this->assertSame(0, AuditEvent::query()
            ->where('action', AuditAction::VisitCheckedIn->value)
            ->count());
    }

    public function test_auditor_is_denied_check_in_and_summary_over_http(): void
    {
        $auditor = $this->makeUser('auditor');
        $patient = $this->richPatient();
        $visit = Visit::factory()->create(['patient_id' => $patient->id]);

        $this->actingAs($auditor, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'probe-auditor',
            ])
            ->assertForbidden();

        $this->actingAs($auditor, 'web')
            ->getJson('/api/v1/visits/'.$visit->id)
            ->assertForbidden();

        $this->assertSame(1, Visit::query()->count());
    }

    public function test_inactive_registration_lead_is_denied_by_visit_policy(): void
    {
        $policy = app(\App\Modules\Visits\Policies\VisitPolicy::class);
        $visit = Visit::factory()->create();

        foreach ([AccountStatus::Suspended, AccountStatus::Deactivated, AccountStatus::PendingActivation] as $status) {
            $user = $this->makeUser('registration_lead', $status);

            $this->assertFalse($policy->create($user), $status->value);
            $this->assertFalse($policy->view($user, $visit), $status->value);
        }
    }

    public function test_suspended_lead_is_denied_check_in_and_summary_over_http(): void
    {
        $suspended = $this->makeUser('registration_lead', AccountStatus::Suspended);
        $patient = $this->richPatient();
        $visit = Visit::factory()->create(['patient_id' => $patient->id]);

        $this->actingAs($suspended, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'inactive-suspended',
            ])
            ->assertForbidden();

        $this->actingAs($suspended, 'web')
            ->getJson('/api/v1/visits/'.$visit->id)
            ->assertForbidden();

        $this->assertSame(1, Visit::query()->count());
    }

    public function test_role_less_user_is_denied_check_in_over_http(): void
    {
        $roleLess = User::factory()->create([
            'role_id' => null,
            'account_status' => AccountStatus::Active,
        ]);
        $patient = $this->richPatient();

        $this->actingAs($roleLess, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'role-less-1',
            ])
            ->assertForbidden();

        $this->assertSame(0, Visit::query()->count());
    }

    public function test_duplicate_check_in_submission_replays_without_new_rows(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();
        $payload = [
            'patient_id' => $patient->id,
            'idempotency_key' => 'double-submit-1',
        ];

        $first = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', $payload)
            ->assertCreated();

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', $payload)
            ->assertOk()
            ->assertJsonPath('visit.id', $first->json('visit.id'))
            ->assertJsonPath('visit.visit_number', $first->json('visit.visit_number'));

        $this->assertSame(1, Visit::query()->count());
        $this->assertSame(1, Visit::query()->firstOrFail()->statusHistories()->count());
        $this->assertSame(1, AuditEvent::query()
            ->where('action', AuditAction::VisitCheckedIn->value)
            ->count());
    }

    public function test_visit_number_allocation_skips_past_a_gapped_sequence(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();
        $prefix = now()->format('Ymd');

        // A gapped day: 0001 and 0003 exist, 0002 does not (e.g. a
        // rolled-back or legacy-imported number). Count-based
        // allocation would compute 0003 forever and collide; the
        // next check-in must land on 0004.
        Visit::factory()->create([
            'patient_id' => $patient->id,
            'registered_by' => $staff->id,
            'visit_number' => $prefix.'-0001',
        ]);
        Visit::factory()->create([
            'patient_id' => $patient->id,
            'registered_by' => $staff->id,
            'visit_number' => $prefix.'-0003',
        ]);

        $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'gap-1',
            ])
            ->assertCreated()
            ->assertJsonPath('visit.visit_number', $prefix.'-0004');

        $this->assertSame(3, Visit::query()->count());
        $this->assertSame(
            3,
            Visit::query()->distinct()->count('visit_number'),
        );
    }

    public function test_visit_numbers_stay_unique_across_many_check_ins(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();

        $numbers = [];

        for ($i = 1; $i <= 5; $i++) {
            $numbers[] = $this->actingAs($staff, 'web')
                ->postJson('/api/v1/visits', [
                    'patient_id' => $patient->id,
                    'idempotency_key' => 'bulk-'.$i,
                ])
                ->assertCreated()
                ->json('visit.visit_number');
        }

        $this->assertSame($numbers, array_unique($numbers));
        $this->assertSame(5, Visit::query()->count());
    }

    public function test_check_in_audit_payload_carries_identifiers_only(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/visits', [
                'patient_id' => $patient->id,
                'idempotency_key' => 'audit-shape-1',
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::VisitCheckedIn->value)
            ->where('entity_id', $response->json('visit.id'))
            ->firstOrFail();

        $this->assertSame(
            ['visit_number', 'patient_id', 'status'],
            array_keys($event->details ?? []),
        );

        $serialized = $event->toJson();
        $this->assertStringNotContainsString('09171234567', $serialized);
        $this->assertStringNotContainsString('maria@example.com', $serialized);
        $this->assertStringNotContainsString('123 Secret Street', $serialized);
        $this->assertStringNotContainsString('Maria', $serialized);
        $this->assertStringNotContainsString('Santos', $serialized);
    }
}
