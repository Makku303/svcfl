<?php

namespace Tests\Feature\Modules\PatientRegistry;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\PatientRegistry\Models\PatientMerge;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C1-T3 (A1-D01, A1-D10): privacy and edge-case verification for the
 * patient registry surface — exact minimized response shapes, the
 * full unauthorized-access matrix, duplicate submissions, ambiguous
 * matches, and audit hygiene on denied attempts.
 */
class PatientPrivacyEdgeCasesTest extends TestCase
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

    public function test_search_candidate_exposes_exactly_the_minimized_field_set(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();

        $response = $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertOk();

        $candidate = $response->json('data.0');

        $this->assertSame(
            ['id', 'first_name', 'last_name', 'date_of_birth', 'contact_phone_last4'],
            array_keys($candidate),
        );
        $this->assertSame('4567', $candidate['contact_phone_last4']);
        $this->assertStringNotContainsString('09171234567', $response->getContent());
        $this->assertStringNotContainsString('maria@example.com', $response->getContent());
        $this->assertStringNotContainsString('123 Secret Street', $response->getContent());
    }

    public function test_search_candidate_without_phone_returns_null_last4(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient(['contact_phone' => null]);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertOk()
            ->assertJsonPath('data.0.contact_phone_last4', null);
    }

    public function test_registration_candidates_are_minimized_and_full_record_is_only_for_the_new_patient(): void
    {
        $staff = $this->makeUser('registration_staff');
        $existing = $this->richPatient();

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'Maria',
                'last_name' => 'Santos',
                'date_of_birth' => '1990-05-12',
                'contact_phone' => '09179998888',
                'email' => 'new@example.com',
                'address' => '456 New Street',
            ])
            ->assertCreated();

        $candidate = $response->json('candidates.0');

        $this->assertSame(
            ['id', 'first_name', 'last_name', 'date_of_birth', 'contact_phone_last4'],
            array_keys($candidate),
        );
        $this->assertSame($existing->id, $candidate['id']);
        $this->assertSame('4567', $candidate['contact_phone_last4']);

        // The full representation is returned only for the record the
        // caller just created (their own submitted data).
        $this->assertSame('09179998888', $response->json('patient.contact_phone'));
        $this->assertSame('new@example.com', $response->json('patient.email'));

        // The existing patient's contact details never leak.
        $this->assertStringNotContainsString('09171234567', $response->getContent());
        $this->assertStringNotContainsString('maria@example.com', $response->getContent());
        $this->assertStringNotContainsString('123 Secret Street', $response->getContent());
    }

    public function test_non_registration_roles_are_denied_by_patient_policy(): void
    {
        $policy = app(\App\Modules\PatientRegistry\Policies\PatientPolicy::class);
        $source = Patient::factory()->create();
        $target = Patient::factory()->create();

        foreach (['administrator', 'cashier', 'collection_staff', 'bench_staff', 'result_reviewer', 'result_authorizer', 'result_release_staff', 'catalog_administrator', 'auditor'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->assertFalse($policy->viewAny($user), $roleName);
            $this->assertFalse($policy->view($user, $source), $roleName);
            $this->assertFalse($policy->create($user), $roleName);
            $this->assertFalse($policy->merge($user, $source, $target), $roleName);
        }
    }

    public function test_cashier_is_denied_search_registration_and_merge_over_http(): void
    {
        $cashier = $this->makeUser('cashier');
        $patient = $this->richPatient();
        $target = Patient::factory()->create();

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/patients', ['first_name' => 'Probe'])
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->postJson("/api/v1/patients/{$patient->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Probe',
            ])
            ->assertForbidden();

        // Denied attempts created nothing and merged nothing.
        $this->assertSame(2, Patient::query()->count());
        $this->assertSame(0, PatientMerge::query()->count());
        $this->assertNull($patient->refresh()->merged_into_patient_id);
    }

    public function test_administrator_has_no_patient_access_over_http(): void
    {
        $administrator = $this->makeUser('administrator');
        $patient = $this->richPatient();

        $this->actingAs($administrator, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertForbidden();

        $this->actingAs($administrator, 'web')
            ->postJson('/api/v1/patients', ['first_name' => 'Probe'])
            ->assertForbidden();

        $this->assertSame(1, Patient::query()->count());
    }

    public function test_inactive_registration_lead_is_denied_by_patient_policy(): void
    {
        $policy = app(\App\Modules\PatientRegistry\Policies\PatientPolicy::class);
        $patient = Patient::factory()->create();

        foreach ([AccountStatus::Suspended, AccountStatus::Deactivated, AccountStatus::PendingActivation] as $status) {
            $user = $this->makeUser('registration_lead', $status);

            $this->assertFalse($policy->viewAny($user), $status->value);
            $this->assertFalse($policy->create($user), $status->value);
            $this->assertFalse($policy->update($user, $patient), $status->value);
        }
    }

    public function test_suspended_lead_is_denied_over_http(): void
    {
        $suspended = $this->makeUser('registration_lead', AccountStatus::Suspended);
        $patient = $this->richPatient();

        $this->actingAs($suspended, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertForbidden();

        $this->actingAs($suspended, 'web')
            ->postJson('/api/v1/patients', ['first_name' => 'Probe'])
            ->assertForbidden();

        $this->assertSame(1, Patient::query()->count());
    }

    public function test_role_less_user_is_denied_over_http(): void
    {
        $roleLess = User::factory()->create([
            'role_id' => null,
            'account_status' => AccountStatus::Active,
        ]);
        $patient = $this->richPatient();

        $this->actingAs($roleLess, 'web')
            ->getJson('/api/v1/patients/search?patient_id='.$patient->id)
            ->assertForbidden();

        $this->actingAs($roleLess, 'web')
            ->postJson('/api/v1/patients', ['first_name' => 'Probe'])
            ->assertForbidden();

        $this->assertSame(1, Patient::query()->count());
    }

    public function test_denied_registration_writes_no_audit_event(): void
    {
        $cashier = $this->makeUser('cashier');

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/patients', ['first_name' => 'Probe'])
            ->assertForbidden();

        $this->assertSame(0, AuditEvent::query()
            ->where('action', AuditAction::PatientRegistered->value)
            ->count());
    }

    public function test_denied_merge_writes_no_audit_event(): void
    {
        $staff = $this->makeUser('registration_staff');
        $patient = $this->richPatient();
        $target = Patient::factory()->create();

        $this->actingAs($staff, 'web')
            ->postJson("/api/v1/patients/{$patient->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Probe',
            ])
            ->assertForbidden();

        $this->assertSame(0, AuditEvent::query()
            ->where('action', AuditAction::PatientMerged->value)
            ->count());
        $this->assertSame(0, PatientMerge::query()->count());
    }

    public function test_ambiguous_exact_name_and_dob_returns_all_candidates_for_review(): void
    {
        $staff = $this->makeUser('registration_staff');
        $first = $this->richPatient(['contact_phone' => '09170001111']);
        $second = $this->richPatient(['contact_phone' => '09170002222']);
        $this->richPatient(['date_of_birth' => '1985-06-06']);

        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?first_name=Maria&last_name=Santos&date_of_birth=1990-05-12')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.contact_phone_last4', '1111')
            ->assertJsonPath('data.1.contact_phone_last4', '2222');

        $ids = Patient::query()->whereIn('id', [$first->id, $second->id])->pluck('id')->all();
        $this->assertCount(2, $ids);
    }

    public function test_partial_or_unapproved_identifiers_never_widen_the_search(): void
    {
        $staff = $this->makeUser('registration_staff');
        $this->richPatient();

        // Partial name (first name only) is not an approved identifier.
        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?first_name=Mar')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');

        // Email is not an approved identifier.
        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?email=maria@example.com')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');

        // Address is not an approved identifier.
        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search?address=123%20Secret%20Street')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');

        // Empty criteria are rejected, not treated as "match all".
        $this->actingAs($staff, 'web')
            ->getJson('/api/v1/patients/search')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('search');
    }

    public function test_duplicate_registration_submission_surfaces_candidates_without_merging(): void
    {
        $staff = $this->makeUser('registration_staff');
        $payload = [
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-05-12',
            'contact_phone' => '09171234567',
        ];

        $first = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', $payload)
            ->assertCreated()
            ->assertJsonCount(0, 'candidates');

        // An identical resubmission (double-click / retry) creates a
        // second record — registration has no idempotency key — but
        // the first record is surfaced as a candidate for review and
        // neither record is merged or altered.
        $second = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', $payload)
            ->assertCreated()
            ->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.id', $first->json('patient.id'));

        $this->assertSame(2, Patient::query()->count());
        $this->assertNull(Patient::query()->findOrFail($first->json('patient.id'))->merged_into_patient_id);
        $this->assertNull(Patient::query()->findOrFail($second->json('patient.id'))->merged_into_patient_id);
        $this->assertSame(0, PatientMerge::query()->count());
    }

    public function test_merge_replay_is_denied_and_writes_no_second_history_or_audit_row(): void
    {
        $lead = $this->makeUser('registration_lead');
        $source = $this->richPatient();
        $target = Patient::factory()->create();

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Confirmed duplicate',
            ])
            ->assertOk();

        // Replaying the identical merge (retry / double submit) is
        // denied: the source is already merged.
        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Confirmed duplicate',
            ])
            ->assertForbidden();

        $this->assertSame(1, PatientMerge::query()->count());
        $this->assertSame(1, AuditEvent::query()
            ->where('action', AuditAction::PatientMerged->value)
            ->count());
        $this->assertSame($target->id, $source->refresh()->merged_into_patient_id);
    }

    public function test_registration_audit_payload_carries_identifiers_only(): void
    {
        $staff = $this->makeUser('registration_staff');

        $response = $this->actingAs($staff, 'web')
            ->postJson('/api/v1/patients', [
                'first_name' => 'New',
                'last_name' => 'Person',
                'date_of_birth' => '2001-02-03',
                'contact_phone' => '09170009999',
                'email' => 'new@example.com',
                'address' => '789 Other Street',
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::PatientRegistered->value)
            ->where('entity_id', $response->json('patient.id'))
            ->firstOrFail();

        $this->assertSame(['patient_id'], array_keys($event->details ?? []));

        $serialized = $event->toJson();
        $this->assertStringNotContainsString('09170009999', $serialized);
        $this->assertStringNotContainsString('new@example.com', $serialized);
        $this->assertStringNotContainsString('789 Other Street', $serialized);
        $this->assertStringNotContainsString('Person', $serialized);
    }

    public function test_merge_audit_payload_carries_identifiers_and_reason_only(): void
    {
        $lead = $this->makeUser('registration_lead');
        $source = $this->richPatient();
        $target = Patient::factory()->create();

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Duplicate registration',
            ])
            ->assertOk();

        $event = AuditEvent::query()
            ->where('action', AuditAction::PatientMerged->value)
            ->where('entity_id', $source->id)
            ->firstOrFail();

        $this->assertSame(
            ['source_patient_id', 'target_patient_id', 'merge_id', 'reason'],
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
