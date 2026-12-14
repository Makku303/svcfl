<?php

namespace Tests\Feature\Modules\Results\Services;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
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
            \App\Modules\IdentityAccess\Models\Permission::query()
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
            \App\Modules\IdentityAccess\Models\Permission::query()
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
}
