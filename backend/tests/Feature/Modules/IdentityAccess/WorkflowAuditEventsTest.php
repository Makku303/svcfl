<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Permission;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Services\ManageOrderWorkflowService;
use App\Modules\Orders\Services\ManagePaymentWorkflowService;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Services\ManageResultWorkflowService;
use App\Modules\Specimens\Enums\SpecimenRejectionReason;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Services\ManageSpecimenWorkflowService;
use App\Modules\Visits\Enums\VisitStatus;
use App\Modules\Visits\Models\Visit;
use App\Modules\Visits\Services\ManageVisitWorkflowService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * B3-T1: sensitive committed workflow changes produce attributable,
 * append-only audit events; rolled-back transactions do not appear as
 * completed changes; payloads stay privacy-conscious.
 */
class WorkflowAuditEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    protected function grantPermission(User $user, string $permission): void
    {
        $user->role->permissions()->attach(
            Permission::query()->where('name', $permission)->firstOrFail()
        );
        $user->load('role.permissions');
    }

    protected function auditFor(Model $entity, AuditAction $action): ?AuditEvent
    {
        return AuditEvent::query()
            ->where('entity_type', $entity::class)
            ->where('entity_id', $entity->getKey())
            ->where('action', $action->value)
            ->latest('id')
            ->first();
    }

    public function test_visit_transitions_are_audited_with_actor_and_status_change(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);

        app(ManageVisitWorkflowService::class)->startProgress($actor, $visit);

        $started = $this->auditFor($visit, AuditAction::VisitStartedProgress);
        $this->assertNotNull($started);
        $this->assertSame($actor->id, $started->actor_id);
        $this->assertSame('checked_in', $started->details['previous_status']);
        $this->assertSame('in_progress', $started->details['new_status']);
        $this->assertSame($visit->visit_number, $started->details['visit_number']);
        $this->assertNotNull($started->created_at);

        app(ManageVisitWorkflowService::class)->complete($actor, $visit);

        $completed = $this->auditFor($visit, AuditAction::VisitCompleted);
        $this->assertNotNull($completed);
        $this->assertSame('in_progress', $completed->details['previous_status']);
        $this->assertSame('completed', $completed->details['new_status']);
    }

    public function test_visit_cancellation_audits_the_visit_and_each_cancelled_order(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::InProgress]);
        $active = Order::factory()->create(['visit_id' => $visit->id, 'status' => OrderStatus::Placed]);
        $done = Order::factory()->create(['visit_id' => $visit->id, 'status' => OrderStatus::Completed]);

        app(ManageVisitWorkflowService::class)->cancel($actor, $visit, 'Patient left before testing');

        $visitEvent = $this->auditFor($visit, AuditAction::VisitCancelled);
        $this->assertNotNull($visitEvent);
        $this->assertSame($actor->id, $visitEvent->actor_id);
        $this->assertSame('Patient left before testing', $visitEvent->details['reason']);

        $orderEvent = $this->auditFor($active, AuditAction::OrderCancelled);
        $this->assertNotNull($orderEvent);
        $this->assertSame($actor->id, $orderEvent->actor_id);
        $this->assertSame('placed', $orderEvent->details['previous_status']);
        $this->assertSame('cancelled', $orderEvent->details['new_status']);
        $this->assertTrue($orderEvent->details['caused_by_visit_cancellation']);
        $this->assertSame($visit->id, $orderEvent->details['visit_id']);

        // The already-completed order was not cancelled, so it gets no event.
        $this->assertNull($this->auditFor($done, AuditAction::OrderCancelled));
    }

    public function test_order_transitions_and_cascade_are_audited(): void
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

        app(ManageOrderWorkflowService::class)->cancel($actor, $order, 'Ordered in error');

        $orderEvent = $this->auditFor($order, AuditAction::OrderCancelled);
        $this->assertNotNull($orderEvent);
        $this->assertSame($actor->id, $orderEvent->actor_id);
        $this->assertSame('Ordered in error', $orderEvent->details['reason']);

        $workItemEvent = $this->auditFor($pending, AuditAction::OrderedExaminationCancelled);
        $this->assertNotNull($workItemEvent);
        $this->assertSame($actor->id, $workItemEvent->actor_id);
        $this->assertTrue($workItemEvent->details['caused_by_order_cancellation']);
        $this->assertSame($order->id, $workItemEvent->details['order_id']);

        // Only still-pending work items are cascade-cancelled.
        $this->assertNull($this->auditFor($started, AuditAction::OrderedExaminationCancelled));
    }

    public function test_work_item_progress_helpers_attribute_events_to_the_causing_actor(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::Pending]);

        app(ManageOrderWorkflowService::class)->markWorkItemInProgress($workItem, $collector);

        $started = $this->auditFor($workItem, AuditAction::OrderedExaminationStartedProgress);
        $this->assertNotNull($started);
        $this->assertSame($collector->id, $started->actor_id);
        $this->assertSame('pending', $started->details['previous_status']);
        $this->assertSame('in_progress', $started->details['new_status']);

        // Idempotent no-op: no second event.
        app(ManageOrderWorkflowService::class)->markWorkItemInProgress($workItem, $collector);
        $this->assertSame(1, AuditEvent::query()
            ->where('entity_type', OrderedExamination::class)
            ->where('entity_id', $workItem->id)
            ->where('action', AuditAction::OrderedExaminationStartedProgress->value)
            ->count());
    }

    public function test_payment_reversal_is_audited_against_the_original_payment(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $order = Order::factory()->create();
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'line_total_snapshot' => '250.00',
        ]);
        $service = app(ManagePaymentWorkflowService::class);
        $payment = $service->post($cashier, $order, [
            'idempotency_key' => 'workflow-audit-reversal-source',
            'method' => 'cash',
            'reference' => 'cash-audit-payment',
            'allocations' => [['order_item_id' => $item->id, 'amount' => '250.00']],
        ]);

        $reversal = $service->reverse($cashier, $payment, 'Charged twice', 'cash-audit-reversal');

        $event = $this->auditFor($payment, AuditAction::PaymentReversed);
        $this->assertNotNull($event);
        $this->assertSame($cashier->id, $event->actor_id);
        $this->assertSame('posted', $event->details['previous_status']);
        $this->assertSame('reversed', $event->details['new_status']);
        $this->assertSame('250.00', $event->details['amount']);
        $this->assertSame($reversal->id, $event->details['reversal_payment_id']);
        $this->assertSame('-250.00', $event->details['reversal_amount']);
        $this->assertSame('Charged twice', $event->details['reason']);
        $this->assertSame($payment->order_id, $event->details['order_id']);
    }

    public function test_specimen_lifecycle_is_audited_with_operational_identifiers_only(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::Pending]);
        $specimen = Specimen::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => SpecimenStatus::AwaitingCollection,
        ]);

        $service = app(ManageSpecimenWorkflowService::class);
        $service->collect($collector, $specimen);

        $collected = $this->auditFor($specimen, AuditAction::SpecimenCollected);
        $this->assertNotNull($collected);
        $this->assertSame($collector->id, $collected->actor_id);
        $this->assertSame('awaiting_collection', $collected->details['previous_status']);
        $this->assertSame('collected', $collected->details['new_status']);
        $this->assertSame($specimen->accession_number, $collected->details['accession_number']);
        $this->assertSame($specimen->barcode_identifier, $collected->details['barcode_identifier']);

        // Collection also advances the work item, attributed to the collector.
        $workItemEvent = $this->auditFor($workItem, AuditAction::OrderedExaminationStartedProgress);
        $this->assertNotNull($workItemEvent);
        $this->assertSame($collector->id, $workItemEvent->actor_id);

        $service->receive($collector, $specimen);
        $received = $this->auditFor($specimen, AuditAction::SpecimenReceived);
        $this->assertNotNull($received);
        $this->assertSame('collected', $received->details['previous_status']);
        $this->assertSame('received', $received->details['new_status']);

        $service->reject($collector, $specimen, SpecimenRejectionReason::Hemolyzed);
        $rejected = $this->auditFor($specimen, AuditAction::SpecimenRejected);
        $this->assertNotNull($rejected);
        $this->assertSame(SpecimenRejectionReason::Hemolyzed->value, $rejected->details['reason_code']);

        $recollection = $service->recollect($collector, $specimen, [
            'accession_number' => 'ACC-RECOLLECT-0001',
            'barcode_identifier' => 'BC-RECOLLECT-0001',
        ]);

        $recollected = $this->auditFor($recollection, AuditAction::SpecimenRecollected);
        $this->assertNotNull($recollected);
        $this->assertSame($collector->id, $recollected->actor_id);
        $this->assertSame($specimen->id, $recollected->details['replaces_specimen_id']);
        $this->assertSame('ACC-RECOLLECT-0001', $recollected->details['accession_number']);
    }

    public function test_result_lifecycle_is_audited_without_clinical_values(): void
    {
        $entrant = $this->makeUser(RoleName::BenchStaff);
        $reviewer = $this->makeUser(RoleName::ResultReviewer);
        $authorizer = $this->makeUser(RoleName::ResultAuthorizer);
        $releaser = $this->makeUser(RoleName::ResultReleaseStaff);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::InProgress]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => ResultStatus::Draft,
            'entered_by' => $entrant->id,
            'value' => '5.4',
        ]);

        $service = app(ManageResultWorkflowService::class);

        $service->submitForReview($entrant, $result);
        $submitted = $this->auditFor($result, AuditAction::ResultSubmittedForReview);
        $this->assertNotNull($submitted);
        $this->assertSame($entrant->id, $submitted->actor_id);
        $this->assertSame('draft', $submitted->details['previous_status']);
        $this->assertSame('entered', $submitted->details['new_status']);

        $service->requestChanges($reviewer, $result, 'Unit missing');
        $changes = $this->auditFor($result, AuditAction::ResultChangesRequested);
        $this->assertNotNull($changes);
        $this->assertSame($reviewer->id, $changes->actor_id);
        $this->assertSame('Unit missing', $changes->details['reason']);

        $service->submitForReview($entrant, $result);
        $service->authorize($authorizer, $result);
        $authorized = $this->auditFor($result, AuditAction::ResultAuthorized);
        $this->assertNotNull($authorized);
        $this->assertSame($authorizer->id, $authorized->actor_id);
        $this->assertSame('entered', $authorized->details['previous_status']);
        $this->assertSame('authorized', $authorized->details['new_status']);

        // Authorization completes the work item, attributed to the authorizer.
        $workItemEvent = $this->auditFor($workItem, AuditAction::OrderedExaminationCompleted);
        $this->assertNotNull($workItemEvent);
        $this->assertSame($authorizer->id, $workItemEvent->actor_id);

        $service->release($releaser, $result);
        $released = $this->auditFor($result, AuditAction::ResultReleased);
        $this->assertNotNull($released);
        $this->assertSame($releaser->id, $released->actor_id);
        $this->assertSame('authorized', $released->details['previous_status']);
        $this->assertSame('released', $released->details['new_status']);

        // No clinical value appears in any audit payload.
        $payload = json_encode(AuditEvent::query()->get()->toArray());
        $this->assertStringNotContainsString('5.4', $payload);
    }

    public function test_result_amendment_is_audited_without_prior_or_replacement_values(): void
    {
        $amender = $this->makeUser(RoleName::ResultAuthorizer);
        $this->grantPermission($amender, 'amend_results');
        $result = Result::factory()->create([
            'status' => ResultStatus::Released,
            'value' => '5.4',
            'authorized_by' => $amender->id,
            'authorized_at' => now(),
            'released_at' => now(),
        ]);

        app(ManageResultWorkflowService::class)->amend($amender, $result, '5.5', 'Transcription error');

        $event = $this->auditFor($result, AuditAction::ResultAmended);
        $this->assertNotNull($event);
        $this->assertSame($amender->id, $event->actor_id);
        $this->assertSame('released', $event->details['previous_status']);
        $this->assertSame('amended', $event->details['new_status']);
        $this->assertSame('Transcription error', $event->details['reason']);
        $this->assertNotNull($event->details['revision_id']);

        $payload = json_encode($event->details);
        $this->assertStringNotContainsString('5.4', $payload);
        $this->assertStringNotContainsString('5.5', $payload);
    }

    public function test_failed_or_unauthorized_transitions_produce_no_audit_event(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);

        try {
            app(ManageVisitWorkflowService::class)->startProgress($cashier, $visit);
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, AuditEvent::query()->count());
        $this->assertSame(VisitStatus::CheckedIn, $visit->fresh()->status);
    }

    public function test_audit_write_failure_rolls_back_the_workflow_change(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);

        AuditEvent::creating(function (): never {
            throw new RuntimeException('audit store unavailable');
        });

        try {
            app(ManageVisitWorkflowService::class)->startProgress($actor, $visit);
            $this->fail('Expected RuntimeException from the audit recorder.');
        } catch (RuntimeException $e) {
            $this->assertSame('audit store unavailable', $e->getMessage());
        }

        $this->assertSame(VisitStatus::CheckedIn, $visit->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_rolled_back_transaction_leaves_no_completed_change_audit_event(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationLead);
        $order = Order::factory()->create(['status' => OrderStatus::Placed]);
        $pending = OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'status' => OrderedExaminationStatus::Pending,
        ]);

        // Force the cascade's second audit write to fail: the order
        // cancellation and its first audit row must roll back together.
        $writes = 0;
        AuditEvent::creating(function () use (&$writes): void {
            $writes++;
            if ($writes === 2) {
                throw new RuntimeException('audit store unavailable');
            }
        });

        try {
            app(ManageOrderWorkflowService::class)->cancel($actor, $order, 'Ordered in error');
            $this->fail('Expected RuntimeException from the audit recorder.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(OrderStatus::Placed, $order->fresh()->status);
        $this->assertSame(OrderedExaminationStatus::Pending, $pending->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_recorder_rejects_credential_shaped_detail_keys(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $visit = Visit::factory()->create();

        try {
            app(RecordAuditEventService::class)->record(
                $actor,
                AuditAction::VisitStartedProgress,
                $visit,
                ['password' => 'must-not-be-stored'],
            );
            $this->fail('Expected InvalidArgumentException for forbidden detail key.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_workflow_audit_events_are_append_only(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);

        app(ManageVisitWorkflowService::class)->startProgress($actor, $visit);

        $event = AuditEvent::query()->firstOrFail();

        try {
            $event->update(['action' => AuditAction::VisitCompleted]);
            $this->fail('Expected RuntimeException on audit update.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        try {
            AuditEvent::query()->delete();
            $this->fail('Expected RuntimeException on mass audit delete.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(AuditAction::VisitStartedProgress, $event->fresh()->action);
        $this->assertSame(1, AuditEvent::query()->count());
    }

    public function test_auditor_can_filter_audit_events_by_entity(): void
    {
        $actor = $this->makeUser(RoleName::RegistrationStaff);
        $auditor = $this->makeUser(RoleName::Auditor);
        $visit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);
        $otherVisit = Visit::factory()->create(['status' => VisitStatus::CheckedIn]);

        app(ManageVisitWorkflowService::class)->startProgress($actor, $visit);
        app(ManageVisitWorkflowService::class)->startProgress($actor, $otherVisit);

        $this->actingAs($auditor, 'web')
            ->getJson('/api/v1/audit-events?entity_type='.urlencode(Visit::class).'&entity_id='.$visit->id)
            ->assertOk()
            ->assertJsonPath('data.0.action', 'visit.started_progress')
            ->assertJsonPath('data.0.entity_id', $visit->id)
            ->assertJsonCount(1, 'data');

        $this->actingAs($auditor, 'web')
            ->getJson('/api/v1/audit-events?action=visit.started_progress')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
