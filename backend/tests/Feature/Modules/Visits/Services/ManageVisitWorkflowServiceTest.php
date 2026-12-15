<?php

namespace Tests\Feature\Modules\Visits\Services;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use App\Modules\Visits\Enums\VisitStatus;
use App\Modules\Visits\Models\Visit;
use App\Modules\Visits\Services\ManageVisitWorkflowService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManageVisitWorkflowServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ManageVisitWorkflowService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManageVisitWorkflowService::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    public function test_visit_can_start_progress_and_complete_when_orders_are_terminal(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);
        Order::factory()->create([
            'visit_id' => $visit->id,
            'status' => OrderStatus::Completed,
        ]);

        $this->service->startProgress($actor, $visit);
        $this->assertSame(VisitStatus::InProgress, $visit->fresh()->status);

        $this->service->complete($actor, $visit);
        $fresh = $visit->fresh();
        $this->assertSame(VisitStatus::Completed, $fresh->status);
        $this->assertNotNull($fresh->completed_at);

        // C1-T2: each committed transition appends a status-history row.
        $this->assertDatabaseHas('visit_status_histories', [
            'visit_id' => $visit->id,
            'status' => VisitStatus::InProgress->value,
            'actor_id' => $actor->id,
        ]);
        $this->assertDatabaseHas('visit_status_histories', [
            'visit_id' => $visit->id,
            'status' => VisitStatus::Completed->value,
            'actor_id' => $actor->id,
        ]);
    }

    public function test_visit_cannot_complete_with_active_orders(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::InProgress]);
        Order::factory()->create(['visit_id' => $visit->id, 'status' => OrderStatus::Placed]);

        $this->expectException(ValidationException::class);

        $this->service->complete($actor, $visit);
    }

    public function test_cancelling_a_visit_cancels_active_orders_in_the_same_transaction(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::InProgress]);
        $active = Order::factory()->create(['visit_id' => $visit->id, 'status' => OrderStatus::Placed]);
        $done = Order::factory()->create(['visit_id' => $visit->id, 'status' => OrderStatus::Completed]);

        $this->service->cancel($actor, $visit, 'Patient left before testing');

        $freshVisit = $visit->fresh();
        $this->assertSame(VisitStatus::Cancelled, $freshVisit->status);
        $this->assertNotNull($freshVisit->cancelled_at);
        $this->assertSame('Patient left before testing', $freshVisit->cancellation_reason);

        $freshActive = $active->fresh();
        $this->assertSame(OrderStatus::Cancelled, $freshActive->status);
        $this->assertNotNull($freshActive->cancelled_at);
        $this->assertSame('Patient left before testing', $freshActive->cancellation_reason);

        $this->assertSame(OrderStatus::Completed, $done->fresh()->status);

        // C1-T2: cancellation appends a history row carrying the reason.
        $this->assertDatabaseHas('visit_status_histories', [
            'visit_id' => $visit->id,
            'status' => VisitStatus::Cancelled->value,
            'actor_id' => $actor->id,
        ]);
    }

    public function test_cancelling_a_visit_requires_a_reason(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);

        $this->expectException(ValidationException::class);

        $this->service->cancel($actor, $visit, '  ');
    }

    public function test_terminal_visit_rejects_further_transitions_with_explicit_conflict(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::Completed]);

        try {
            $this->service->cancel($actor, $visit, 'Too late');
            $this->fail('Expected InvalidWorkflowTransitionException.');
        } catch (InvalidWorkflowTransitionException $exception) {
            $this->assertSame(409, $exception->status());
            $this->assertStringContainsString('completed', $exception->getMessage());
            $this->assertStringContainsString('cancelled', $exception->getMessage());
        }

        $this->assertSame(VisitStatus::Completed, $visit->fresh()->status);
    }

    public function test_unauthorized_actor_cannot_transition_a_visit(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);

        $this->expectException(AuthorizationException::class);

        $this->service->startProgress($cashier, $visit);
    }
}
