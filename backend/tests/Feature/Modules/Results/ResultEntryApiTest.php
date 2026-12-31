<?php

namespace Tests\Feature\Modules\Results;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationClinicalMetadataApproval;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Permission;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Models\Result;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResultEntryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function makeBenchUser(): User
    {
        $role = Role::query()->where('name', RoleName::BenchStaff->value)->firstOrFail();

        return User::factory()->create(['role_id' => $role->id]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_authenticated_bench_staff_can_enter_a_structured_result(): void
    {
        $actor = $this->makeBenchUser();
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $response = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
            'unit' => null,
            'flag' => 'H',
            'entered_by' => 999999,
            'entry_source' => 'instrument',
        ]);

        $response->assertCreated()
            ->assertJsonPath('result.value', '5.4')
            ->assertJsonPath('result.flag', 'H')
            ->assertJsonPath('result.entered_by', $actor->id)
            ->assertJsonPath('result.entry_source', 'manual')
            ->assertJsonPath('result.validation_status', 'missing_metadata');
    }

    public function test_duplicate_entry_api_request_is_rejected(): void
    {
        $actor = $this->makeBenchUser();
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $payload = [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ];

        $this->postJson('/api/v1/results', $payload)->assertCreated();

        $auditCount = AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->count();

        $this->postJson('/api/v1/results', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('ordered_examination_id');

        $this->assertSame($auditCount, AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->count());
        $this->assertSame(1, Result::query()->where('ordered_examination_id', $workItem->id)->count());
    }

    public function test_unauthorized_actor_cannot_enter_a_result(): void
    {
        $role = Role::query()->where('name', RoleName::Cashier->value)->firstOrFail();
        $actor = User::factory()->create(['role_id' => $role->id]);
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ])->assertForbidden();

        $this->assertSame(0, Result::query()->where('ordered_examination_id', $workItem->id)->count());
        $this->assertSame(0, AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->count());
    }

    public function test_unauthenticated_actor_cannot_enter_a_result(): void
    {
        $workItem = OrderedExamination::factory()->create();

        $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ])->assertUnauthorized();

        $this->assertSame(0, Result::query()->where('ordered_examination_id', $workItem->id)->count());
    }

    public function test_successful_entry_is_attributed_to_the_authenticated_actor(): void
    {
        $actor = $this->makeBenchUser();
        $workItem = OrderedExamination::factory()->create();

        Sanctum::actingAs($actor);

        $response = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ]);

        $response->assertCreated();

        $resultId = $response->json('result.id');
        $event = AuditEvent::query()
            ->where('action', AuditAction::ResultEntered->value)
            ->where('entity_type', Result::class)
            ->where('entity_id', $resultId)
            ->sole();

        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame($workItem->id, $event->details['ordered_examination_id']);
        $this->assertSame('manual', $event->details['entry_source']);
        $this->assertArrayNotHasKey('value', $event->details);
    }

    public function test_authorization_api_enforces_role_and_records_history(): void
    {
        $entrant = $this->makeBenchUser();
        $authorizerRole = Role::query()->where('name', RoleName::ResultAuthorizer->value)->firstOrFail();
        $authorizer = User::factory()->create(['role_id' => $authorizerRole->id]);
        $approver = User::factory()->create([
            'role_id' => Role::query()->where('name', RoleName::CatalogAdministrator->value)->firstOrFail()->id,
        ]);
        $examination = Examination::factory()->create([
            'reference_range' => '4.0-10.0',
            'unit' => null,
        ]);
        ExaminationClinicalMetadataApproval::factory()->create([
            'examination_id' => $examination->id,
            'field_name' => 'reference_range',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('4.0-10.0'),
            'source' => 'Approved LIS protocol',
            'approver_id' => $approver->id,
            'effective_from' => now()->subDay(),
            'effective_to' => null,
        ]);
        $workItem = OrderedExamination::factory()->create([
            'status' => OrderedExaminationStatus::InProgress,
            'examination_id' => $examination->id,
        ]);

        Sanctum::actingAs($entrant);
        $entry = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ]);
        $entry->assertCreated();
        $resultId = $entry->json('result.id');

        $this->postJson("/api/v1/results/{$resultId}/submit-for-review")
            ->assertOk();

        Sanctum::actingAs($authorizer);
        $this->postJson("/api/v1/results/{$resultId}/authorize")
            ->assertOk()
            ->assertJsonPath('result.status', 'authorized');

        $this->getJson("/api/v1/results/{$resultId}/reviews")
            ->assertOk()
            ->assertJsonCount(1, 'reviews')
            ->assertJsonPath('reviews.0.decision', 'approved')
            ->assertJsonPath('reviews.0.reviewer_id', $authorizer->id);

        $this->postJson("/api/v1/results/{$resultId}/authorize")
            ->assertOk();
    }

    public function test_entrant_cannot_authorize_through_api(): void
    {
        $entrant = $this->makeBenchUser();
        $entrantRole = Role::query()->where('name', RoleName::BenchStaff->value)->firstOrFail();
        $entrantRole->permissions()->attach(
            Permission::query()
                ->where('name', 'authorize_results')
                ->firstOrFail()
        );
        $entrant->load('role.permissions');
        $workItem = OrderedExamination::factory()->create([
            'status' => OrderedExaminationStatus::InProgress,
        ]);

        Sanctum::actingAs($entrant);
        $entry = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ]);
        $entry->assertCreated();
        $resultId = $entry->json('result.id');
        $this->postJson("/api/v1/results/{$resultId}/submit-for-review")->assertOk();

        $this->postJson("/api/v1/results/{$resultId}/authorize")
            ->assertStatus(422);
    }

    public function test_reviewable_result_api_is_role_restricted(): void
    {
        $cashier = Role::query()->where('name', RoleName::Cashier->value)->firstOrFail();
        $actor = User::factory()->create(['role_id' => $cashier->id]);

        Sanctum::actingAs($actor);

        $this->getJson('/api/v1/results')
            ->assertForbidden();
    }

    public function test_reviewer_and_authorizer_can_read_reviewable_result_details(): void
    {
        $entrant = $this->makeBenchUser();
        $reviewerRole = Role::query()->where('name', RoleName::ResultReviewer->value)->firstOrFail();
        $reviewer = User::factory()->create(['role_id' => $reviewerRole->id]);
        $workItem = OrderedExamination::factory()->create([
            'status' => OrderedExaminationStatus::InProgress,
        ]);

        Sanctum::actingAs($entrant);
        $entry = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ]);
        $entry->assertCreated();
        $resultId = $entry->json('result.id');
        $this->postJson("/api/v1/results/{$resultId}/submit-for-review")
            ->assertOk();

        Sanctum::actingAs($reviewer);

        $this->getJson('/api/v1/results')
            ->assertOk()
            ->assertJsonFragment(['id' => $resultId]);

        $this->getJson("/api/v1/results/{$resultId}")
            ->assertOk()
            ->assertJsonPath('result.id', $resultId)
            ->assertJsonPath('result.status', 'entered')
            ->assertJsonPath('result.validation_status', 'missing_metadata');
    }

    public function test_concurrent_authorization_by_different_actors_is_denied(): void
    {
        $entrant = $this->makeBenchUser();
        $firstAuthorizerRole = Role::query()->where('name', RoleName::ResultAuthorizer->value)->firstOrFail();
        $firstAuthorizer = User::factory()->create(['role_id' => $firstAuthorizerRole->id]);
        $secondAuthorizer = User::factory()->create(['role_id' => $firstAuthorizerRole->id]);
        $examination = Examination::factory()->create([
            'reference_range' => '4.0-10.0',
            'unit' => null,
        ]);
        $approver = User::factory()->create([
            'role_id' => Role::query()->where('name', RoleName::CatalogAdministrator->value)->firstOrFail()->id,
        ]);
        ExaminationClinicalMetadataApproval::factory()->create([
            'examination_id' => $examination->id,
            'field_name' => 'reference_range',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('4.0-10.0'),
            'source' => 'Approved LIS protocol',
            'approver_id' => $approver->id,
            'effective_from' => now()->subDay(),
            'effective_to' => null,
        ]);
        $workItem = OrderedExamination::factory()->create([
            'status' => OrderedExaminationStatus::InProgress,
            'examination_id' => $examination->id,
        ]);

        Sanctum::actingAs($entrant);
        $entry = $this->postJson('/api/v1/results', [
            'ordered_examination_id' => $workItem->id,
            'value' => '5.4',
        ]);
        $entry->assertCreated();
        $resultId = $entry->json('result.id');
        $this->postJson("/api/v1/results/{$resultId}/submit-for-review")
            ->assertOk();

        Sanctum::actingAs($firstAuthorizer);
        $this->postJson("/api/v1/results/{$resultId}/authorize")
            ->assertOk();

        Sanctum::actingAs($secondAuthorizer);
        $this->postJson("/api/v1/results/{$resultId}/authorize")
            ->assertStatus(409);
    }
}
