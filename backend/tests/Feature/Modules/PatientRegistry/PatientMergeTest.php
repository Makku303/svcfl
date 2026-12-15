<?php

namespace Tests\Feature\Modules\PatientRegistry;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\PatientRegistry\Models\PatientMerge;
use App\Modules\PatientRegistry\Policies\PatientPolicy;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * C1-T1 (A1-D01): merge is registration-lead only, auditable, and
 * preserves both records and their history. Nothing is deleted and
 * no visit is rewritten.
 */
class PatientMergeTest extends TestCase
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

    public function test_registration_lead_can_merge_duplicate_preserving_both_records(): void
    {
        $lead = $this->makeUser('registration_lead');
        $target = Patient::factory()->create([
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'date_of_birth' => '1995-03-03',
        ]);
        $source = Patient::factory()->create([
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'date_of_birth' => '1995-03-03',
        ]);
        $visit = Visit::factory()->create(['patient_id' => $source->id]);

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Same person registered twice at check-in',
            ])
            ->assertOk()
            ->assertJsonPath('merge.source_patient_id', $source->id)
            ->assertJsonPath('merge.target_patient_id', $target->id)
            ->assertJsonPath('merge.merged_by', $lead->id)
            ->assertJsonPath('source.merged_into_patient_id', $target->id)
            ->assertJsonPath('target.merged_into_patient_id', null);

        // Both records preserved; source points at the survivor.
        $this->assertDatabaseHas('patients', ['id' => $source->id]);
        $this->assertDatabaseHas('patients', ['id' => $target->id]);
        $this->assertSame($target->id, $source->refresh()->merged_into_patient_id);
        $this->assertNotNull($source->merged_at);

        // History preserved: the visit stays attached to the source.
        $this->assertSame($source->id, $visit->refresh()->patient_id);

        // Durable merge history row.
        $this->assertDatabaseHas('patient_merges', [
            'source_patient_id' => $source->id,
            'target_patient_id' => $target->id,
            'merged_by' => $lead->id,
        ]);
    }

    public function test_merge_is_audited_with_actor_reason_and_ids_only(): void
    {
        $lead = $this->makeUser('registration_lead');
        $target = Patient::factory()->create();
        $source = Patient::factory()->create();

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Confirmed duplicate by phone check',
            ])
            ->assertOk();

        $event = AuditEvent::query()
            ->where('action', AuditAction::PatientMerged->value)
            ->where('entity_type', Patient::class)
            ->where('entity_id', $source->id)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($lead->id, $event->actor_id);
        $this->assertSame($source->id, $event->details['source_patient_id']);
        $this->assertSame($target->id, $event->details['target_patient_id']);
        $this->assertSame('Confirmed duplicate by phone check', $event->details['reason']);
        $this->assertArrayNotHasKey('first_name', $event->details ?? []);
        $this->assertArrayNotHasKey('contact_phone', $event->details ?? []);
    }

    public function test_registration_staff_cannot_merge(): void
    {
        $staff = $this->makeUser('registration_staff');
        $target = Patient::factory()->create();
        $source = Patient::factory()->create();

        $this->actingAs($staff, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Duplicate',
            ])
            ->assertForbidden();

        $this->assertNull($source->refresh()->merged_into_patient_id);
        $this->assertSame(0, PatientMerge::query()->count());
    }

    public function test_non_registration_roles_cannot_merge(): void
    {
        $target = Patient::factory()->create();
        $source = Patient::factory()->create();

        foreach (['cashier', 'administrator', 'auditor', 'bench_staff'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->actingAs($user, 'web')
                ->postJson("/api/v1/patients/{$source->id}/merge", [
                    'target_patient_id' => $target->id,
                    'reason' => 'Duplicate',
                ])
                ->assertForbidden();
        }

        $this->assertNull($source->refresh()->merged_into_patient_id);
    }

    public function test_merge_requires_a_reason(): void
    {
        $lead = $this->makeUser('registration_lead');
        $target = Patient::factory()->create();
        $source = Patient::factory()->create();

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertNull($source->refresh()->merged_into_patient_id);
    }

    public function test_patient_cannot_be_merged_into_itself(): void
    {
        $lead = $this->makeUser('registration_lead');
        $patient = Patient::factory()->create();

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$patient->id}/merge", [
                'target_patient_id' => $patient->id,
                'reason' => 'Self merge attempt',
            ])
            ->assertForbidden();

        $this->assertNull($patient->refresh()->merged_into_patient_id);
    }

    public function test_already_merged_patient_cannot_be_merged_again(): void
    {
        $lead = $this->makeUser('registration_lead');
        $target = Patient::factory()->create();
        $other = Patient::factory()->create();
        $source = Patient::factory()->create([
            'merged_into_patient_id' => $target->id,
            'merged_at' => now(),
        ]);

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $other->id,
                'reason' => 'Second merge attempt',
            ])
            ->assertForbidden();

        $this->assertSame($target->id, $source->refresh()->merged_into_patient_id);
    }

    public function test_merged_patient_cannot_be_used_as_merge_target(): void
    {
        $lead = $this->makeUser('registration_lead');
        $survivor = Patient::factory()->create();
        $mergedTarget = Patient::factory()->create([
            'merged_into_patient_id' => $survivor->id,
            'merged_at' => now(),
        ]);
        $source = Patient::factory()->create();

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $mergedTarget->id,
                'reason' => 'Merge into merged record',
            ])
            ->assertForbidden();

        $this->assertNull($source->refresh()->merged_into_patient_id);
    }

    public function test_merge_history_is_append_only(): void
    {
        $lead = $this->makeUser('registration_lead');
        $target = Patient::factory()->create();
        $source = Patient::factory()->create();

        $this->actingAs($lead, 'web')
            ->postJson("/api/v1/patients/{$source->id}/merge", [
                'target_patient_id' => $target->id,
                'reason' => 'Duplicate',
            ])
            ->assertOk();

        $merge = PatientMerge::query()->firstOrFail();

        $this->expectException(RuntimeException::class);
        $merge->delete();
    }

    public function test_policy_merge_requires_merge_patients_permission(): void
    {
        $policy = app(PatientPolicy::class);
        $lead = $this->makeUser('registration_lead');
        $staff = $this->makeUser('registration_staff');
        $source = Patient::factory()->create();
        $target = Patient::factory()->create();

        $this->assertTrue($policy->merge($lead, $source, $target));
        $this->assertFalse($policy->merge($staff, $source, $target));
        $this->assertFalse($policy->merge($lead, $source, $source));
    }
}
