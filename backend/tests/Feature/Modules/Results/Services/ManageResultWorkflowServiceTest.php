<?php

namespace Tests\Feature\Modules\Results\Services;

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
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultRelease;
use App\Modules\Results\Services\ManageResultWorkflowService;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManageResultWorkflowServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ManageResultWorkflowService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManageResultWorkflowService::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    public function test_result_moves_draft_to_entered_to_authorized_to_released(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::InProgress]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Draft,
            'entered_by' => $entrant->id,
            'value' => '5.4',
        ]);

        $this->service->submitForReview($entrant, $result);
        $this->assertSame(ResultStatus::Entered, $result->fresh()->status);

        $this->service->authorize($authorizer, $result);
        $fresh = $result->fresh();
        $this->assertSame(ResultStatus::Authorized, $fresh->status);
        $this->assertSame($authorizer->id, $fresh->authorized_by);
        $this->assertNotNull($fresh->authorized_at);
        $this->assertNotNull($fresh->reviewed_at);
        $this->assertSame(OrderedExaminationStatus::Completed, $workItem->fresh()->status);

        $review = $fresh->reviews()->where('decision', 'approved')->first();
        $this->assertNotNull($review);
        $this->assertSame($authorizer->id, $review->reviewer_id);

        $this->service->release($releaser, $result);
        $fresh = $result->fresh();
        $this->assertSame(ResultStatus::Released, $fresh->status);
        $this->assertNotNull($fresh->released_at);
        $release = $fresh->releases()->firstOrFail();
        $this->assertSame($releaser->id, $release->released_by);
        $this->assertSame($fresh->released_at->toISOString(), $release->released_at->toISOString());
        $this->assertSame('5.4', $release->report_snapshot['result']['value']);
        $this->assertSame($fresh->authorized_at->toISOString(), $release->report_snapshot['result']['authorized_at']);
    }

    public function test_releasing_an_already_released_result_reuses_its_immutable_release(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::InProgress]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Entered,
            'entered_by' => $entrant->id,
            'value' => '5.4',
            'validation_status' => 'valid',
            'metadata_missing' => false,
        ]);

        $this->service->authorize($authorizer, $result);
        $this->service->release($releaser, $result);
        $original = $result->fresh()->releases()->firstOrFail();

        $this->service->release($releaser, $result->fresh());

        $this->assertSame(1, ResultRelease::query()->where('result_id', $result->id)->count());
        $this->assertSame($original->release_reference, $result->fresh()->releases()->firstOrFail()->release_reference);
        $releaseEvents = AuditEvent::query()
            ->where('entity_type', Result::class)
            ->where('entity_id', $result->id)
            ->where('action', AuditAction::ResultReleased->value)
            ->get();
        $this->assertCount(1, $releaseEvents);
        $this->assertSame($original->id, $releaseEvents->first()->details['release_id']);
    }

    public function test_actor_without_release_permission_cannot_release_a_result(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $result = Result::factory()->create([
            'status' => ResultStatus::Entered,
        ]);

        $this->expectException(AuthorizationException::class);

        $this->service->release($cashier, $result);
    }

    public function test_result_release_snapshot_cannot_be_updated_or_deleted(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::InProgress]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Entered,
            'entered_by' => $entrant->id,
            'value' => '5.4',
            'validation_status' => 'valid',
            'metadata_missing' => false,
        ]);

        $this->service->authorize($authorizer, $result);
        $this->service->release($releaser, $result);
        $release = $result->fresh()->releases()->firstOrFail();

        try {
            $release->update(['report_snapshot' => ['result' => ['value' => 'tampered']]]);
            $this->fail('Expected RuntimeException on result release update.');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }

        try {
            ResultRelease::query()
                ->whereKey($release->id)
                ->update(['report_snapshot' => json_encode(['result' => ['value' => 'tampered']])]);
            $this->fail('Expected RuntimeException on result release mass update.');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame('5.4', $release->fresh()->report_snapshot['result']['value']);

        try {
            ResultRelease::query()->whereKey($release->id)->delete();
            $this->fail('Expected RuntimeException on result release mass delete.');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }

        $this->expectException(\RuntimeException::class);
        $release->delete();
    }

    public function test_draft_result_cannot_be_authorized_or_released_directly(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);
        $result = Result::factory()->create([
            'status' => ResultStatus::Draft,
            'entered_by' => $entrant->id,
        ]);

        try {
            $this->service->authorize($authorizer, $result);
            $this->fail('Expected InvalidWorkflowTransitionException.');
        } catch (InvalidWorkflowTransitionException $exception) {
            $this->assertSame(409, $exception->status());
        }

        $this->expectException(InvalidWorkflowTransitionException::class);

        $this->service->release($releaser, $result);
    }

    public function test_entrant_cannot_authorize_their_own_result(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $entrant->role->permissions()->attach(
            Permission::query()
                ->where('name', 'authorize_results')
                ->firstOrFail()
        );
        $entrant->load('role.permissions');

        $result = Result::factory()->create([
            'status' => ResultStatus::Entered,
            'entered_by' => $entrant->id,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->authorize($entrant, $result);
    }

    public function test_result_without_a_value_cannot_be_authorized(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $result = Result::factory()->create([
            'status' => ResultStatus::Entered,
            'entered_by' => $entrant->id,
            'value' => null,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->authorize($authorizer, $result);
    }

    public function test_reviewer_can_request_changes_with_a_reason_and_result_can_be_resubmitted(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $reviewer = $this->makeUser(RoleName::ResultReviewer);
        $result = Result::factory()->create([
            'status' => ResultStatus::Entered,
            'entered_by' => $entrant->id,
        ]);

        try {
            $this->service->requestChanges($reviewer, $result, '');
            $this->fail('Expected ValidationException for missing reason.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->service->requestChanges($reviewer, $result, 'Unit missing');

        $fresh = $result->fresh();
        $this->assertSame(ResultStatus::NeedsReview, $fresh->status);
        $this->assertNotNull($fresh->reviewed_at);

        $review = $fresh->reviews()->where('decision', 'changes_requested')->first();
        $this->assertNotNull($review);
        $this->assertSame('Unit missing', $review->reason);

        $this->service->submitForReview($entrant, $result);
        $this->assertSame(ResultStatus::Entered, $result->fresh()->status);
    }

    public function test_repeated_authorization_by_the_same_actor_is_a_noop(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::InProgress]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Entered,
            'entered_by' => $entrant->id,
            'value' => '5.4',
            'validation_status' => 'valid',
            'metadata_missing' => false,
        ]);

        $this->service->authorize($authorizer, $result);
        $first = $result->fresh();
        $this->service->authorize($authorizer, $first);

        $this->assertSame(1, $first->fresh()->reviews()->where('decision', 'approved')->count());
        $this->assertSame($authorizer->id, $first->fresh()->authorized_by);
    }

    public function test_authorization_by_a_different_actor_after_authorization_is_conflict(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $firstAuthorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $secondAuthorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::InProgress]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Entered,
            'entered_by' => $entrant->id,
            'value' => '5.4',
            'validation_status' => 'valid',
            'metadata_missing' => false,
        ]);

        $this->service->authorize($firstAuthorizer, $result);

        $this->expectException(InvalidWorkflowTransitionException::class);
        $this->service->authorize($secondAuthorizer, $result);
    }

    public function test_amendment_is_denied_until_the_amend_permission_is_assigned(): void
    {
        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);
        $result = Result::factory()->create([
            'status' => ResultStatus::Released,
            'value' => '5.4',
        ]);

        $this->expectException(AuthorizationException::class);

        $this->service->amend($releaser, $result, '5.5', 'Transcription error');
    }

    public function test_amendment_records_a_revision_and_requires_reauthorization(): void
    {
        $amender = $this->makeUser(RoleName::ResultAuthorizer);
        $amender->role->permissions()->attach(
            Permission::query()
                ->where('name', 'amend_results')
                ->firstOrFail()
        );
        $amender->load('role.permissions');

        $result = Result::factory()->create([
            'status' => ResultStatus::Released,
            'value' => '5.4',
            'authorized_by' => $amender->id,
            'authorized_at' => now(),
            'released_at' => now(),
        ]);

        $this->service->amend($amender, $result, '5.5', 'Transcription error');

        $fresh = $result->fresh();
        $this->assertSame(ResultStatus::Amended, $fresh->status);
        $this->assertSame('5.5', $fresh->value);
        $this->assertNotNull($fresh->amended_at);
        $this->assertNull($fresh->authorized_by);
        $this->assertNull($fresh->authorized_at);
        $this->assertNull($fresh->released_at);

        $revision = $fresh->revisions()->first();
        $this->assertNotNull($revision);
        $this->assertSame('5.4', $revision->prior_value);
        $this->assertSame('5.5', $revision->replacement_value);
        $this->assertSame('Transcription error', $revision->reason);
        $this->assertSame($amender->id, $revision->revised_by);

        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);

        $this->expectException(InvalidWorkflowTransitionException::class);

        $this->service->release($releaser, $result);
    }

    public function test_unauthorized_actor_cannot_submit_a_result(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $result = Result::factory()->create(['status' => ResultStatus::Draft]);

        $this->expectException(AuthorizationException::class);

        $this->service->submitForReview($cashier, $result);
    }

    public function test_enter_snapshots_only_current_approved_metadata_and_sets_server_provenance(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $approver = $this->makeUser(RoleName::CatalogAdministrator);
        $examination = Examination::factory()->create([
            'reference_range' => '4.0-10.0',
            'critical_threshold' => null,
            'unit' => 'mg/dL',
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
            'examination_id' => $examination->id,
        ]);

        $result = $this->service->enter($entrant, $workItem, [
            'value' => '5.4',
            'unit' => 'mg/dL',
            'entry_source' => 'instrument', // Caller provenance is ignored.
            'entered_by' => $entrant->id + 999,
        ]);

        $this->assertSame('5.4', $result->value);
        $this->assertSame('mg/dL', $result->unit);
        $this->assertSame('manual', $result->entry_source);
        $this->assertSame($entrant->id, $result->entered_by);
        $this->assertNotNull($result->entered_at);
        $this->assertFalse($result->metadata_missing);
        $this->assertSame('valid', $result->validation_status);
        $this->assertSame([], $result->validation_flags);
        $this->assertSame('4.0-10.0', $result->reference_range_snapshot);
    }

    public function test_enter_marks_missing_metadata_and_blocks_authorization_and_release(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);
        $examination = Examination::factory()->create(['reference_range' => 'pending clinic value']);
        $workItem = OrderedExamination::factory()->create(['examination_id' => $examination->id]);

        $result = $this->service->enter($entrant, $workItem, ['value' => '5.4']);

        $this->assertTrue($result->metadata_missing);
        $this->assertSame('missing_metadata', $result->validation_status);
        $this->assertContains('metadata_missing', array_column($result->validation_flags, 'code'));

        $this->service->submitForReview($entrant, $result);

        try {
            $this->service->authorize($authorizer, $result);
            $this->fail('Expected missing metadata to block authorization.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('clinical_metadata', $exception->errors());
        }

        try {
            $this->service->release($releaser, $result);
            $this->fail('Expected missing metadata to block release.');
        } catch (InvalidWorkflowTransitionException) {
            // Draft/entered status is already not releasable.
        }
    }

    public function test_enter_marks_incomplete_and_invalid_units_explicitly(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $workItemOne = OrderedExamination::factory()->create();
        $incomplete = $this->service->enter($entrant, $workItemOne, ['value' => '']);
        $this->assertSame('incomplete', $incomplete->validation_status);
        $this->assertContains('value_missing', array_column($incomplete->validation_flags, 'code'));

        $examination = Examination::factory()->create(['unit' => 'mg/dL']);
        $workItemTwo = OrderedExamination::factory()->create(['examination_id' => $examination->id]);
        $invalid = $this->service->enter($entrant, $workItemTwo, [
            'value' => '5.4',
            'unit' => 'g/L',
        ]);
        $this->assertSame('invalid', $invalid->validation_status);
        $this->assertContains('unit_mismatch', array_column($invalid->validation_flags, 'code'));
    }

    public function test_duplicate_result_entry_is_rejected(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $workItem = OrderedExamination::factory()->create();

        $this->service->enter($entrant, $workItem, ['value' => '5.4']);

        $this->expectException(ValidationException::class);
        $this->service->enter($entrant, $workItem, ['value' => '5.5']);
    }
}
