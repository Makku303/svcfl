<?php

namespace Tests\Feature\Modules\Results;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Enums\DeliveryStatus;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultRelease;
use App\Modules\Results\Services\ManageResultDeliveryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ResultDeliveryAttemptTest extends TestCase
{
    use RefreshDatabase;

    protected ManageResultDeliveryService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManageResultDeliveryService::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    protected function makeReleasedResult(User $releasedBy): array
    {
        $workItem = OrderedExamination::factory()->create([
            'status' => OrderedExaminationStatus::Completed,
        ]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Released,
            'authorized_by' => $releasedBy->id,
            'authorized_at' => now(),
            'released_at' => now(),
            'value' => '5.4',
        ]);
        $release = ResultRelease::query()->create([
            'result_id' => $result->id,
            'release_number' => 1,
            'release_reference' => (string) Str::uuid(),
            'released_by' => $releasedBy->id,
            'released_at' => now(),
            'report_snapshot' => ['result' => ['value' => '5.4']],
        ]);

        return [$result, $release];
    }

    public function test_delivery_attempt_is_pending_and_failure_is_visible_before_retry(): void
    {
        $actor = $this->makeUser(RoleName::ResultReleaseStaff);
        [$result] = $this->makeReleasedResult($actor);

        $attempt = $this->service->start(
            $actor,
            $result,
            'handover',
            'staff_identity_check',
            'delivery-operation-1',
        );

        $this->assertSame(DeliveryStatus::Pending, $attempt->status);
        $this->assertSame(1, $attempt->attempt_number);
        $this->assertSame('handover', $attempt->channel);

        $failed = $this->service->recordOutcome(
            $actor,
            $attempt,
            false,
            'Recipient unavailable',
        );

        $this->assertSame(DeliveryStatus::Failed, $failed->status);
        $this->assertSame('Recipient unavailable', $failed->failure_reason);
        $this->assertNotNull($failed->next_retry_at);
        $failed->forceFill(['next_retry_at' => now()->copy()->subMinute()])->save();

        $retry = $this->service->retry($actor, $failed);
        $this->assertSame(DeliveryStatus::Pending, $retry->status);
        $this->assertSame(2, $retry->attempt_number);
        $this->assertSame($failed->delivery_reference, $retry->delivery_reference);
    }

    public function test_successful_outcome_is_delivered_and_terminal(): void
    {
        $actor = $this->makeUser(RoleName::ResultReleaseStaff);
        [$result] = $this->makeReleasedResult($actor);
        $attempt = $this->service->start($actor, $result);

        $delivered = $this->service->recordOutcome($actor, $attempt, true);

        $this->assertSame(DeliveryStatus::Delivered, $delivered->status);
        $this->assertNotNull($delivered->completed_at);
        $this->assertNull($delivered->next_retry_at);
        $this->assertSame(1, $result->deliveryAttempts()->count());
    }

    public function test_failed_delivery_is_bounded_and_exhausted_at_three_attempts(): void
    {
        $actor = $this->makeUser(RoleName::ResultReleaseStaff);
        [$result] = $this->makeReleasedResult($actor);

        $attemptOne = $this->service->start($actor, $result);
        $attemptOne = $this->service->recordOutcome($actor, $attemptOne, false, 'Unavailable');
        $attemptOne->forceFill(['next_retry_at' => now()->copy()->subMinute()])->save();
        $attemptTwo = $this->service->retry($actor, $attemptOne);
        $attemptTwo = $this->service->recordOutcome($actor, $attemptTwo, false, 'Unavailable');
        $attemptTwo->forceFill(['next_retry_at' => now()->copy()->subMinute()])->save();
        $attemptThree = $this->service->retry($actor, $attemptTwo);
        $attemptThree = $this->service->recordOutcome($actor, $attemptThree, false, 'Unavailable');

        $this->assertSame(DeliveryStatus::Exhausted, $attemptThree->status);
        $this->assertNull($attemptThree->next_retry_at);
        $this->assertSame(3, $result->deliveryAttempts()->count());

        try {
            $this->service->retry($actor, $attemptThree);
            $this->fail('Expected exhausted delivery retry to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
    }

    public function test_idempotency_replays_the_same_delivery_and_conflicts_for_another_result(): void
    {
        $actor = $this->makeUser(RoleName::ResultReleaseStaff);
        [$resultOne] = $this->makeReleasedResult($actor);
        [$resultTwo] = $this->makeReleasedResult($actor);

        $first = $this->service->start($actor, $resultOne, 'handover', null, 'stable-operation');
        $replay = $this->service->start($actor, $resultOne, 'handover', null, 'stable-operation');

        $this->assertSame($first->id, $replay->id);

        try {
            $this->service->start($actor, $resultTwo, 'handover', null, 'stable-operation');
            $this->fail('Expected idempotency key conflict.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('idempotency_key', $exception->errors());
        }
    }
}
