<?php

namespace Tests\Feature\Modules\Orders\Services;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Services\ManageOrderWorkflowService;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManageOrderWorkflowServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ManageOrderWorkflowService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManageOrderWorkflowService::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    public function test_order_can_start_progress_and_complete_when_work_items_are_terminal(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $order = Order::factory()->create(['status' => OrderStatus::Placed]);
        OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'status' => OrderedExaminationStatus::Completed,
        ]);

        $this->service->startProgress($actor, $order);
        $this->assertSame(OrderStatus::InProgress, $order->fresh()->status);

        $this->service->complete($actor, $order);
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_order_cannot_complete_with_pending_work_items(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $order = Order::factory()->create(['status' => OrderStatus::InProgress]);
        OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'status' => OrderedExaminationStatus::Pending,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->complete($actor, $order);
    }

    public function test_cancelling_an_order_cancels_pending_work_items_in_the_same_transaction(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationLead);
        $order = Order::factory()->create(['status' => OrderStatus::Placed]);
        $pending = OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'status' => OrderedExaminationStatus::Pending,
        ]);
        $started = OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'status' => OrderedExaminationStatus::InProgress,
        ]);

        $this->service->cancel($actor, $order, 'Ordered in error');

        $freshOrder = $order->fresh();
        $this->assertSame(OrderStatus::Cancelled, $freshOrder->status);
        $this->assertNotNull($freshOrder->cancelled_at);
        $this->assertSame('Ordered in error', $freshOrder->cancellation_reason);

        $freshPending = $pending->fresh();
        $this->assertSame(OrderedExaminationStatus::Cancelled, $freshPending->status);
        $this->assertNotNull($freshPending->cancelled_at);
        $this->assertSame('Ordered in error', $freshPending->cancellation_reason);

        $this->assertSame(OrderedExaminationStatus::InProgress, $started->fresh()->status);
    }

    public function test_cancelling_an_order_requires_a_reason_and_cancel_permission(): void
    {
        $order = Order::factory()->create(['status' => OrderStatus::Placed]);
        $lead = $this->makeUser(RoleName::RegistrationLead);
        $staff = $this->makeUser(RoleName::RegistrationStaff);

        try {
            $this->service->cancel($lead, $order, '');
            $this->fail('Expected ValidationException for missing reason.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->expectException(AuthorizationException::class);

        $this->service->cancel($staff, $order, 'Ordered in error');
    }

    public function test_completed_order_rejects_cancellation_with_explicit_conflict(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationLead);
        $order = Order::factory()->create(['status' => OrderStatus::Completed]);

        try {
            $this->service->cancel($actor, $order, 'Too late');
            $this->fail('Expected InvalidWorkflowTransitionException.');
        } catch (InvalidWorkflowTransitionException $exception) {
            $this->assertSame(409, $exception->status());
        }

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_work_item_can_be_cancelled_with_reason_but_not_after_completion(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationLead);
        $pending = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::Pending]);
        $completed = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::Completed]);

        $this->service->cancelWorkItem($actor, $pending, 'Duplicate work item');
        $fresh = $pending->fresh();
        $this->assertSame(OrderedExaminationStatus::Cancelled, $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertSame('Duplicate work item', $fresh->cancellation_reason);

        $this->expectException(InvalidWorkflowTransitionException::class);

        $this->service->cancelWorkItem($actor, $completed, 'Too late');
    }

    public function test_work_item_progress_helpers_are_idempotent(): void
    {
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::Pending]);

        $this->service->markWorkItemInProgress($workItem);
        $this->assertSame(OrderedExaminationStatus::InProgress, $workItem->fresh()->status);

        $this->service->markWorkItemInProgress($workItem);
        $this->assertSame(OrderedExaminationStatus::InProgress, $workItem->fresh()->status);

        $this->service->markWorkItemCompleted($workItem);
        $this->assertSame(OrderedExaminationStatus::Completed, $workItem->fresh()->status);

        $this->service->markWorkItemCompleted($workItem);
        $this->assertSame(OrderedExaminationStatus::Completed, $workItem->fresh()->status);
    }
}
