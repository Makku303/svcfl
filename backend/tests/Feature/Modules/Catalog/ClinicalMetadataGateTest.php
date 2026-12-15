<?php

namespace Tests\Feature\Modules\Catalog;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationClinicalMetadataApproval;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Permission;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * C2-T3 (A1-D07): gated clinical metadata on examinations.
 *
 * specimen_type, preparation_instructions, reference_range, and
 * critical_threshold may only be entered/changed to a new non-empty
 * value with the enable_clinical_metadata permission plus approval
 * details (source, approver role label, effective window). Values
 * stored before the gate remain readable as pending_review until
 * approved in place. Test payloads use synthetic placeholder values
 * only — no clinical values are asserted as approved policy.
 */
class ClinicalMetadataGateTest extends TestCase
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

    /**
     * A catalog administrator stripped of enable_clinical_metadata:
     * holds manage_catalog only. No seeded role has that combination
     * (catalog_administrator holds both), so the permission is
     * detached for this fixture user.
     */
    protected function makeCatalogManagerWithoutEnablePermission(): User
    {
        $user = $this->makeUser('catalog_administrator');
        $permission = Permission::query()
            ->where('name', PermissionName::EnableClinicalMetadata->value)
            ->firstOrFail();

        $user->role->permissions()->detach($permission->id);
        $user->setRelation('role', $user->role->fresh());

        return $user;
    }

    /**
     * @return array<string, array<string, string>>
     */
    protected function approvalDetails(string $field): array
    {
        return [
            $field => [
                'source' => 'Synthetic approval source',
                'approver_role_label' => 'Laboratory Lead',
                'effective_from' => now()->subDay()->toDateTimeString(),
            ],
        ];
    }

    public function test_creating_with_gated_values_without_approval_details_is_rejected_and_nothing_is_persisted(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'GATE-001',
                'name' => 'Gated Create',
                'unit_price' => '100.00',
                'specimen_type' => 'blood',
                'preparation_instructions' => 'Synthetic preparation note',
                'reference_range' => 'Synthetic reference note',
                'critical_threshold' => 'Synthetic threshold note',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'specimen_type',
                'preparation_instructions',
                'reference_range',
                'critical_threshold',
            ]);

        $this->assertSame(0, Examination::query()->where('code', 'GATE-001')->count());
        $this->assertSame(0, ExaminationClinicalMetadataApproval::query()->count());
    }

    public function test_creating_with_approval_details_as_catalog_administrator_approves_the_values(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        $response = $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'GATE-002',
                'name' => 'Approved Create',
                'unit_price' => '100.00',
                'specimen_type' => 'blood',
                'reference_range' => 'Synthetic reference note',
                'clinical_metadata_approvals' => [
                    'specimen_type' => [
                        'source' => 'Synthetic approval source',
                        'approver_role_label' => 'Laboratory Lead',
                        'effective_from' => now()->subDay()->toDateTimeString(),
                    ],
                    'reference_range' => [
                        'source' => 'Synthetic approval source',
                        'approver_role_label' => 'Clinical Governance Lead',
                        'effective_from' => now()->subDay()->toDateTimeString(),
                        'effective_to' => now()->addYear()->toDateTimeString(),
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('examination.specimen_type', 'blood')
            ->assertJsonPath('examination.clinical_metadata_status.specimen_type', 'approved')
            ->assertJsonPath('examination.clinical_metadata_status.reference_range', 'approved')
            ->assertJsonPath('examination.clinical_metadata_status.preparation_instructions', 'not_recorded')
            ->assertJsonPath('examination.clinical_metadata_status.critical_threshold', 'not_recorded')
            ->assertJsonCount(2, 'examination.clinical_metadata_approvals');

        $examination = Examination::query()->findOrFail($response->json('examination.id'));

        $this->assertSame(2, $examination->clinicalMetadataApprovals()->count());
        $this->assertDatabaseHas('examination_clinical_metadata_approvals', [
            'examination_id' => $examination->id,
            'field_name' => 'specimen_type',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('blood'),
            'approver_id' => $admin->id,
            'approver_role_label' => 'Laboratory Lead',
        ]);
        $this->assertSame('approved', $examination->clinicalMetadataStatus()['specimen_type']);
    }

    public function test_creating_with_approval_details_without_enable_permission_is_rejected(): void
    {
        $manager = $this->makeCatalogManagerWithoutEnablePermission();

        $this->actingAs($manager, 'web')
            ->postJson('/api/v1/catalog/examinations', [
                'code' => 'GATE-003',
                'name' => 'Denied Create',
                'unit_price' => '100.00',
                'specimen_type' => 'blood',
                'clinical_metadata_approvals' => $this->approvalDetails('specimen_type'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('specimen_type');

        $this->assertSame(0, Examination::query()->where('code', 'GATE-003')->count());
        $this->assertSame(0, ExaminationClinicalMetadataApproval::query()->count());
    }

    public function test_updating_a_gated_field_to_a_new_value_without_approval_is_rejected_and_the_stored_value_is_unchanged(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-004',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'specimen_type' => 'serum',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('specimen_type');

        $this->assertSame('blood', $examination->refresh()->specimen_type);
        $this->assertSame(0, $examination->clinicalMetadataApprovals()->count());
    }

    public function test_updating_a_gated_field_with_approval_succeeds_and_approves_the_new_value(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-005',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'specimen_type' => 'serum',
                'clinical_metadata_approvals' => $this->approvalDetails('specimen_type'),
            ])
            ->assertOk()
            ->assertJsonPath('examination.specimen_type', 'serum')
            ->assertJsonPath('examination.clinical_metadata_status.specimen_type', 'approved');

        $this->assertSame('serum', $examination->refresh()->specimen_type);
        $this->assertDatabaseHas('examination_clinical_metadata_approvals', [
            'examination_id' => $examination->id,
            'field_name' => 'specimen_type',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('serum'),
            'approver_id' => $admin->id,
        ]);
    }

    public function test_updating_non_gated_fields_without_approval_succeeds(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-006',
            'name' => 'Old Name',
            'specimen_type' => 'blood',
        ]);

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'name' => 'New Name',
                'unit_price' => '150.00',
            ])
            ->assertOk()
            ->assertJsonPath('examination.name', 'New Name')
            ->assertJsonPath('examination.unit_price', '150.00');

        $this->assertSame('blood', $examination->refresh()->specimen_type);
    }

    public function test_clearing_a_gated_field_succeeds_without_approval(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-007',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'specimen_type' => null,
            ])
            ->assertOk()
            ->assertJsonPath('examination.specimen_type', null)
            ->assertJsonPath('examination.clinical_metadata_status.specimen_type', 'not_recorded');

        $this->assertNull($examination->refresh()->specimen_type);
    }

    public function test_resubmitting_an_unchanged_gated_value_without_approval_succeeds(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-008',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'specimen_type' => 'blood',
            ])
            ->assertOk()
            ->assertJsonPath('examination.specimen_type', 'blood');

        $this->assertSame(0, $examination->clinicalMetadataApprovals()->count());
    }

    public function test_grandfathered_value_is_pending_review_until_approved_in_place(): void
    {
        $admin = $this->makeUser('catalog_administrator');

        // Direct model creation bypasses the service gate, as with
        // pre-gate legacy rows: the value stays stored/readable but
        // is flagged pending_review, never silently approved.
        $examination = Examination::factory()->create([
            'code' => 'GATE-009',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->assertSame('pending_review', $examination->clinicalMetadataStatus()['specimen_type']);

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/catalog/examinations/'.$examination->id)
            ->assertOk()
            ->assertJsonPath('examination.specimen_type', 'blood')
            ->assertJsonPath('examination.clinical_metadata_status.specimen_type', 'pending_review');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/clinical-metadata-approvals', [
                'field' => 'specimen_type',
                'source' => 'Synthetic approval source',
                'approver_role_label' => 'Medical Director',
                'effective_from' => now()->subDay()->toDateTimeString(),
            ])
            ->assertCreated()
            ->assertJsonPath('examination.clinical_metadata_status.specimen_type', 'approved')
            ->assertJsonCount(1, 'examination.clinical_metadata_approvals');

        $this->assertSame('approved', $examination->refresh()->clinicalMetadataStatus()['specimen_type']);
        $this->assertSame('blood', $examination->specimen_type);
    }

    public function test_approve_endpoint_is_denied_without_enable_clinical_metadata(): void
    {
        $examination = Examination::factory()->create([
            'code' => 'GATE-010',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        foreach (['registration_staff', 'cashier'] as $roleName) {
            $user = $this->makeUser($roleName);

            $this->actingAs($user, 'web')
                ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/clinical-metadata-approvals', [
                    'field' => 'specimen_type',
                    'source' => 'Synthetic approval source',
                    'approver_role_label' => 'Laboratory Lead',
                    'effective_from' => now()->subDay()->toDateTimeString(),
                ])
                ->assertForbidden();
        }

        $this->assertSame(0, $examination->clinicalMetadataApprovals()->count());
    }

    public function test_expired_approval_reports_approval_expired_and_the_value_stays_readable(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-011',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        ExaminationClinicalMetadataApproval::factory()->create([
            'examination_id' => $examination->id,
            'field_name' => 'specimen_type',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('blood'),
            'approver_id' => $admin->id,
            'effective_from' => now()->subDays(30),
            'effective_to' => now()->subDay(),
        ]);

        $this->assertSame('approval_expired', $examination->clinicalMetadataStatus()['specimen_type']);

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/catalog/examinations/'.$examination->id)
            ->assertOk()
            ->assertJsonPath('examination.specimen_type', 'blood')
            ->assertJsonPath('examination.clinical_metadata_status.specimen_type', 'approval_expired');
    }

    public function test_approval_is_audited_with_actor_and_no_clinical_value(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-012',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/clinical-metadata-approvals', [
                'field' => 'specimen_type',
                'source' => 'Synthetic approval source',
                'approver_role_label' => 'Designated Product Owner',
                'effective_from' => now()->subDay()->toDateTimeString(),
            ])
            ->assertCreated();

        $event = AuditEvent::query()
            ->where('action', AuditAction::ExaminationClinicalMetadataApproved->value)
            ->where('entity_type', Examination::class)
            ->where('entity_id', $examination->id)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('specimen_type', $event->details['field']);
        $this->assertSame('Synthetic approval source', $event->details['source']);
        $this->assertSame('Designated Product Owner', $event->details['approver_role_label']);
        $this->assertArrayNotHasKey('value', $event->details);
        $this->assertStringStartsWith(
            substr(ExaminationClinicalMetadataApproval::hashValue('blood'), 0, 12),
            $event->details['value_hash_prefix'],
        );
    }

    public function test_future_dated_approval_reports_approval_expired_until_effective(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-014',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        ExaminationClinicalMetadataApproval::factory()->create([
            'examination_id' => $examination->id,
            'field_name' => 'specimen_type',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('blood'),
            'approver_id' => $admin->id,
            'effective_from' => now()->addDays(7),
            'effective_to' => null,
        ]);

        // An approval exists for the current value but is not yet
        // effective: reported as approval_expired (documented
        // conflation), never as approved.
        $this->assertSame('approval_expired', $examination->clinicalMetadataStatus()['specimen_type']);
        $this->assertSame(
            'approved',
            $examination->clinicalMetadataStatus(now()->addDays(8))['specimen_type'],
        );
    }

    public function test_approve_endpoint_is_denied_for_manage_catalog_only_user(): void
    {
        $manager = $this->makeCatalogManagerWithoutEnablePermission();
        $examination = Examination::factory()->create([
            'code' => 'GATE-015',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($manager, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/clinical-metadata-approvals', [
                'field' => 'specimen_type',
                'source' => 'Synthetic approval source',
                'approver_role_label' => 'Laboratory Lead',
                'effective_from' => now()->subDay()->toDateTimeString(),
            ])
            ->assertForbidden();

        $this->assertSame(0, $examination->clinicalMetadataApprovals()->count());
    }

    public function test_editing_a_gated_field_invalidates_the_prior_approval_for_the_old_value(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-016',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        ExaminationClinicalMetadataApproval::factory()->create([
            'examination_id' => $examination->id,
            'field_name' => 'specimen_type',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('blood'),
            'approver_id' => $admin->id,
            'effective_from' => now()->subDay(),
            'effective_to' => null,
        ]);

        $this->assertSame('approved', $examination->clinicalMetadataStatus()['specimen_type']);

        // Change the value with approval for the NEW value: the old
        // approval (bound to 'blood') no longer covers the field.
        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'specimen_type' => 'serum',
                'clinical_metadata_approvals' => $this->approvalDetails('specimen_type'),
            ])
            ->assertOk()
            ->assertJsonPath('examination.clinical_metadata_status.specimen_type', 'approved');

        // Reverting to the old value without new approval details is
        // rejected even though an approval for that value exists in
        // history — entry of a changed value always needs details.
        $this->actingAs($admin, 'web')
            ->putJson('/api/v1/catalog/examinations/'.$examination->id, [
                'specimen_type' => 'blood',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('specimen_type');

        $this->assertSame('serum', $examination->refresh()->specimen_type);
    }

    public function test_unrecognized_approver_role_label_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-017',
            'specimen_type' => 'blood',
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/clinical-metadata-approvals', [
                'field' => 'specimen_type',
                'source' => 'Synthetic approval source',
                'approver_role_label' => 'Some Unapproved Role',
                'effective_from' => now()->subDay()->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('clinical_metadata_approval.approver_role_label');

        $this->assertSame(0, $examination->clinicalMetadataApprovals()->count());
    }

    public function test_approving_a_field_with_no_current_value_is_rejected(): void
    {
        $admin = $this->makeUser('catalog_administrator');
        $examination = Examination::factory()->create([
            'code' => 'GATE-013',
            'specimen_type' => null,
            'preparation_instructions' => null,
            'reference_range' => null,
            'critical_threshold' => null,
        ]);

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/catalog/examinations/'.$examination->id.'/clinical-metadata-approvals', [
                'field' => 'specimen_type',
                'source' => 'Synthetic approval source',
                'approver_role_label' => 'Laboratory Lead',
                'effective_from' => now()->subDay()->toDateTimeString(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('field');

        $this->assertSame(0, $examination->clinicalMetadataApprovals()->count());
    }
}
