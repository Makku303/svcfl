<?php

namespace Tests\Feature\Modules\Specimens\Services;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use App\Modules\Specimens\Enums\SpecimenRejectionReason;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Services\ManageSpecimenWorkflowService;
use App\Modules\Visits\Models\Visit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class ManageSpecimenWorkflowServiceTest extends TestCase
{
    use RefreshDatabase;

    protected ManageSpecimenWorkflowService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManageSpecimenWorkflowService::class);
    }

    protected function makeUser(RoleName $role): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create(['role_id' => $roleModel->id]);
    }

    public function test_collection_records_actor_time_event_and_advances_the_work_item(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $workItem = OrderedExamination::factory()->create(['status' => OrderedExaminationStatus::Pending]);
        $specimen = Specimen::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'status' => SpecimenStatus::AwaitingCollection,
        ]);

        $this->service->collect($collector, $specimen);

        $fresh = $specimen->fresh();
        $this->assertSame(SpecimenStatus::Collected, $fresh->status);
        $this->assertSame($collector->id, $fresh->collected_by);
        $this->assertNotNull($fresh->collected_at);

        $event = $fresh->events()->where('event_type', 'collected')->first();
        $this->assertNotNull($event);
        $this->assertSame($collector->id, $event->actor_id);
        $this->assertNotNull($event->occurred_at);

        $this->assertSame(OrderedExaminationStatus::InProgress, $workItem->fresh()->status);
    }

    public function test_receipt_is_a_separate_attributable_event(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $receiver = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::AwaitingCollection]);

        $this->service->collect($collector, $specimen);
        $this->service->receive($receiver, $specimen);

        $fresh = $specimen->fresh();
        $this->assertSame(SpecimenStatus::Received, $fresh->status);
        $this->assertSame($collector->id, $fresh->collected_by);
        $this->assertSame($receiver->id, $fresh->received_by);
        $this->assertNotNull($fresh->received_at);
        $this->assertSame(2, $fresh->events()->count());
    }

    public function test_specimen_can_move_received_to_in_process_to_completed(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Received]);

        $this->service->startProcessing($actor, $specimen);
        $this->assertSame(SpecimenStatus::InProcess, $specimen->fresh()->status);

        $this->service->complete($actor, $specimen);
        $this->assertSame(SpecimenStatus::Completed, $specimen->fresh()->status);
    }

    public function test_rejection_requires_a_coded_reason_and_records_actor_time_and_reason(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);

        try {
            $this->service->reject($actor, $specimen, SpecimenRejectionReason::Other);
            $this->fail('Expected ValidationException for missing other-reason detail.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->service->reject($actor, $specimen, SpecimenRejectionReason::Hemolyzed);

        $fresh = $specimen->fresh();
        $this->assertSame(SpecimenStatus::Rejected, $fresh->status);
        $this->assertSame(SpecimenRejectionReason::Hemolyzed, $fresh->rejection_reason_code);
        $this->assertNull($fresh->rejection_reason_detail);
        $this->assertNotNull($fresh->rejected_at);

        $event = $fresh->events()->where('event_type', 'rejected')->first();
        $this->assertNotNull($event);
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertNotNull($event->occurred_at);
        $this->assertSame('hemolyzed', $event->details['reason_code']);
        $this->assertNull($event->details['reason_detail']);
    }

    public function test_other_rejection_reason_requires_and_preserves_detail(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);

        $this->service->reject(
            $actor,
            $specimen,
            SpecimenRejectionReason::Other,
            'Leaking container',
        );

        $fresh = $specimen->fresh();
        $this->assertSame(SpecimenRejectionReason::Other, $fresh->rejection_reason_code);
        $this->assertSame('Leaking container', $fresh->rejection_reason_detail);
        $event = $fresh->events()->where('event_type', 'rejected')->firstOrFail();
        $this->assertSame('other', $event->details['reason_code']);
        $this->assertSame('Leaking container', $event->details['reason_detail']);
    }

    public function test_rejected_specimen_is_terminal_and_cannot_be_collected(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Rejected]);

        $this->expectException(InvalidWorkflowTransitionException::class);

        $this->service->collect($actor, $specimen);
    }

    public function test_recollection_creates_a_linked_replacement_specimen(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $rejected = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);
        $this->service->reject($actor, $rejected, SpecimenRejectionReason::InsufficientQuantity);

        $recollection = $this->service->recollect($actor, $rejected, [
            'accession_number' => 'ACC-RECOLLECT-0001',
            'barcode_identifier' => 'BC-RECOLLECT-0001',
        ]);

        $this->assertSame($rejected->id, $recollection->replaces_specimen_id);
        $this->assertSame($rejected->ordered_examination_id, $recollection->ordered_examination_id);
        $this->assertSame(SpecimenStatus::AwaitingCollection, $recollection->status);
        $this->assertTrue($rejected->fresh()->replacements->contains($recollection));

        $event = $recollection->events()->where('event_type', 'recollection_created')->first();
        $this->assertNotNull($event);
        $this->assertSame($rejected->id, $event->details['replaces_specimen_id']);
        $this->assertSame($rejected->ordered_examination_id, $recollection->ordered_examination_id);
        $this->assertSame(SpecimenStatus::Rejected, $rejected->fresh()->status);
        $this->assertSame(1, $rejected->fresh()->events()->where('event_type', 'rejected')->count());
    }

    public function test_recollection_cannot_create_more_than_one_replacement_for_a_specimen(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $rejected = Specimen::factory()->create(['status' => SpecimenStatus::Rejected]);

        $this->service->recollect($actor, $rejected, [
            'accession_number' => 'ACC-RECOLLECT-UNIQUE-0001',
            'barcode_identifier' => 'BC-RECOLLECT-UNIQUE-0001',
        ]);

        $this->expectException(ConflictHttpException::class);
        $this->service->recollect($actor, $rejected, [
            'accession_number' => 'ACC-RECOLLECT-UNIQUE-0002',
            'barcode_identifier' => 'BC-RECOLLECT-UNIQUE-0002',
        ]);
    }

    public function test_recollection_requires_a_rejected_or_flagged_specimen(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);

        $this->expectException(InvalidWorkflowTransitionException::class);

        $this->service->recollect($actor, $specimen, [
            'accession_number' => 'ACC-RECOLLECT-0002',
            'barcode_identifier' => 'BC-RECOLLECT-0002',
        ]);
    }

    public function test_stale_transition_is_rejected_with_the_current_status_visible(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $stale = Specimen::factory()->create([
            'status' => SpecimenStatus::AwaitingCollection,
        ]);

        $this->service->collect($actor, $stale);

        try {
            $this->service->receive(
                $actor,
                $stale,
                SpecimenStatus::AwaitingCollection->value,
                $stale->updated_at?->toISOString(),
            );
            $this->fail('Expected a stale-update conflict.');
        } catch (ConflictHttpException $exception) {
            $this->assertStringContainsString('collected', $exception->getMessage());
            $this->assertStringContainsString('changed concurrently', $exception->getMessage());
        }

        $this->assertSame(SpecimenStatus::Collected, $stale->fresh()->status);
        $this->assertSame(0, $stale->fresh()->events()->where('event_type', 'received')->count());
    }

    public function test_recollection_required_records_reason_and_timestamp(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Received]);

        $this->service->requireRecollection(
            $actor,
            $specimen,
            SpecimenRejectionReason::InsufficientQuantity,
        );

        $fresh = $specimen->fresh();
        $this->assertSame(SpecimenStatus::RecollectionRequired, $fresh->status);
        $this->assertSame(SpecimenRejectionReason::InsufficientQuantity, $fresh->rejection_reason_code);
        $this->assertNull($fresh->rejection_reason_detail);
        $this->assertNotNull($fresh->recollection_required_at);
    }

    public function test_unauthorized_actor_cannot_collect_a_specimen(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::AwaitingCollection]);

        $this->expectException(AuthorizationException::class);

        $this->service->collect($cashier, $specimen);
    }

    public function test_unauthorized_actor_cannot_reject_a_specimen(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);

        $this->expectException(AuthorizationException::class);
        $this->service->reject(
            $cashier,
            $specimen,
            SpecimenRejectionReason::Hemolyzed,
        );
    }

    public function test_unauthorized_actor_cannot_create_a_recollection(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Rejected]);

        $this->expectException(AuthorizationException::class);
        $this->service->recollect($cashier, $specimen, []);
    }

    public function test_creation_records_a_traceable_awaiting_collection_specimen(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $workItem = OrderedExamination::factory()->create();

        $specimen = $this->service->createSpecimen($collector, $workItem, [
            'accession_number' => 'ACC-D1-T1-0001',
            'barcode_identifier' => 'BC-D1-T1-0001',
            'specimen_type' => 'blood',
        ]);

        $this->assertSame($workItem->id, $specimen->ordered_examination_id);
        $this->assertSame(SpecimenStatus::AwaitingCollection, $specimen->status);
        $this->assertSame('blood', $specimen->specimen_type);
        $this->assertSame('created', $specimen->events()->firstOrFail()->event_type);
    }

    public function test_creation_generates_unique_opaque_identifiers_when_not_supplied(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $workItem = OrderedExamination::factory()->create();

        $first = $this->service->createSpecimen($collector, $workItem, [
            'specimen_type' => 'blood',
        ]);
        $second = $this->service->createSpecimen($collector, $workItem, [
            'specimen_type' => 'serum',
        ]);

        $this->assertMatchesRegularExpression('/^ACC-[a-f0-9]{24}$/', $first->accession_number);
        $this->assertMatchesRegularExpression('/^BC-[a-f0-9]{24}$/', $first->barcode_identifier);
        $this->assertNotSame($first->accession_number, $second->accession_number);
        $this->assertNotSame($first->barcode_identifier, $second->barcode_identifier);
    }

    public function test_printable_label_and_explicit_print_failure_are_available_to_collection_staff(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create([
            'specimen_type' => 'blood',
            'barcode_identifier' => 'BC-D1T2-0001',
        ]);

        $this->actingAs($collector, 'web')
            ->get('/api/v1/specimens/'.$specimen->id.'/label')
            ->assertOk()
            ->assertSee('BC-D1T2-0001')
            ->assertSee('Specimen label');

        $this->actingAs($collector, 'web')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/label/print-outcome', [
                'outcome' => 'failed',
                'reason' => 'Printer offline',
            ])
            ->assertAccepted();

        $event = $specimen->fresh()->events()->where('event_type', 'label_print_failed')->firstOrFail();
        $this->assertSame('Printer offline', $event->details['reason']);
    }

    public function test_routing_records_an_attributable_event_after_receipt(): void
    {
        $receiver = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Received]);

        $this->service->route($receiver, $specimen, 'haematology');

        $event = $specimen->fresh()->events()->where('event_type', 'routed')->firstOrFail();
        $this->assertSame($receiver->id, $event->actor_id);
        $this->assertSame('haematology', $event->details['destination']);
        $this->assertNotNull($event->occurred_at);
    }

    public function test_routing_requires_a_destination_and_a_received_or_processing_specimen(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $awaiting = Specimen::factory()->create(['status' => SpecimenStatus::AwaitingCollection]);

        try {
            $this->service->route($actor, $awaiting, 'haematology');
            $this->fail('Expected InvalidWorkflowTransitionException.');
        } catch (InvalidWorkflowTransitionException) {
            $this->assertTrue(true);
        }

        $received = Specimen::factory()->create(['status' => SpecimenStatus::Received]);
        try {
            $this->service->route($actor, $received, ' ');
            $this->fail('Expected ValidationException.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_collection_worklist_and_identity_confirmed_collection_api(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $patient = Patient::factory()->create([
            'first_name' => 'Avery',
            'last_name' => 'Sample',
            'date_of_birth' => '1990-05-12',
        ]);
        $visit = Visit::factory()->create([
            'patient_id' => $patient->id,
            'visit_number' => '20261231-0001',
        ]);
        $order = Order::factory()->create(['visit_id' => $visit->id]);
        $workItem = OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'status' => OrderedExaminationStatus::Pending,
        ]);
        $specimen = Specimen::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'barcode_identifier' => 'BC-D1T3-0001',
            'status' => SpecimenStatus::AwaitingCollection,
        ]);

        $this->actingAs($collector, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=awaiting_collection')
            ->assertOk()
            ->assertJsonFragment(['barcode_identifier' => 'BC-D1T3-0001'])
            ->assertJsonFragment(['visit_number' => '20261231-0001']);

        $this->actingAs($collector, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/collect', [
                'barcode_identifier' => 'BC-D1T3-0001',
                'patient_id' => $patient->id,
                'visit_number' => '20261231-0001',
                'first_name' => 'Avery',
                'last_name' => 'Sample',
                'date_of_birth' => '1990-05-12',
            ])
            ->assertOk()
            ->assertJsonPath('specimen.status', 'collected');

        $this->assertSame(SpecimenStatus::Collected, $specimen->fresh()->status);
    }

    public function test_mismatched_identity_and_duplicate_collection_are_not_successful(): void
    {
        $collector = $this->makeUser(RoleName::CollectionStaff);
        $patient = Patient::factory()->create([
            'first_name' => 'Avery',
            'last_name' => 'Sample',
            'date_of_birth' => '1990-05-12',
        ]);
        $visit = Visit::factory()->create([
            'patient_id' => $patient->id,
            'visit_number' => '20261231-0002',
        ]);
        $order = Order::factory()->create(['visit_id' => $visit->id]);
        $workItem = OrderedExamination::factory()->create(['order_id' => $order->id]);
        $specimen = Specimen::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'barcode_identifier' => 'BC-D1T3-0002',
            'status' => SpecimenStatus::AwaitingCollection,
        ]);

        $identity = [
            'barcode_identifier' => 'BC-D1T3-WRONG',
            'patient_id' => $patient->id,
            'visit_number' => '20261231-0002',
            'first_name' => 'Avery',
            'last_name' => 'Sample',
            'date_of_birth' => '1990-05-12',
        ];

        $this->actingAs($collector, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/collect', $identity)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('barcode_identifier');

        $this->assertSame(SpecimenStatus::AwaitingCollection, $specimen->fresh()->status);

        $validIdentity = $identity;
        $validIdentity['barcode_identifier'] = 'BC-D1T3-0002';

        $this->actingAs($collector, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/collect', $validIdentity)
            ->assertOk();

        $this->actingAs($collector, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/collect', $validIdentity)
            ->assertStatus(409);

        $this->assertSame(1, $specimen->fresh()->events()->where('event_type', 'collected')->count());
    }

    public function test_identity_confirmed_receipt_is_separate_and_missing_identity_is_blocked(): void
    {
        $receiver = $this->makeUser(RoleName::CollectionStaff);
        $patient = Patient::factory()->create([
            'first_name' => 'Morgan',
            'last_name' => 'Sample',
            'date_of_birth' => '1988-03-14',
        ]);
        $visit = Visit::factory()->create([
            'patient_id' => $patient->id,
            'visit_number' => '20261231-0003',
        ]);
        $order = Order::factory()->create(['visit_id' => $visit->id]);
        $workItem = OrderedExamination::factory()->create(['order_id' => $order->id]);
        $specimen = Specimen::factory()->create([
            'ordered_examination_id' => $workItem->id,
            'barcode_identifier' => 'BC-D1T3-0003',
            'status' => SpecimenStatus::Collected,
        ]);

        $this->actingAs($receiver, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/receive', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['barcode_identifier', 'patient_id', 'visit_number']);

        $this->actingAs($receiver, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/receive', [
                'barcode_identifier' => 'BC-D1T3-0003',
                'patient_id' => $patient->id,
                'visit_number' => '20261231-0003',
                'first_name' => 'Morgan',
                'last_name' => 'Sample',
                'date_of_birth' => '1988-03-14',
            ])
            ->assertOk()
            ->assertJsonPath('specimen.status', 'received');

        $this->assertSame(SpecimenStatus::Received, $specimen->fresh()->status);
    }

    public function test_rejection_api_enforces_coded_reasons_and_exposes_attributable_history(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/reject', [
                'reason_code' => 'free-text-is-not-a-code',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason_code');

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/reject', [
                'reason_code' => SpecimenRejectionReason::Other->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason_detail');

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/specimens/'.$specimen->id.'/reject', [
                'reason_code' => SpecimenRejectionReason::Hemolyzed->value,
            ])
            ->assertOk()
            ->assertJsonPath('specimen.rejection_reason_code', 'hemolyzed')
            ->assertJsonPath('specimen.events.0.actor_id', $actor->id)
            ->assertJsonPath('specimen.events.0.event_type', 'rejected');

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=rejected')
            ->assertOk()
            ->assertJsonPath('specimens.0.events.0.actor_id', $actor->id)
            ->assertJsonPath('specimens.0.rejection_reason_code', 'hemolyzed');
    }

    public function test_recollection_api_links_original_history_and_blocks_duplicate_replacements(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $rejected = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);
        $this->service->reject($actor, $rejected, SpecimenRejectionReason::Hemolyzed);

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/specimens/'.$rejected->id.'/recollect', [])
            ->assertCreated()
            ->assertJsonPath('specimen.replaces_specimen_id', $rejected->id)
            ->assertJsonPath('specimen.replaces_specimen.id', $rejected->id)
            ->assertJsonPath('specimen.replaces_specimen.events.0.actor_id', $actor->id)
            ->assertJsonPath('specimen.replaces_specimen.events.0.event_type', 'rejected');

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/v1/specimens/'.$rejected->id.'/recollect', [])
            ->assertStatus(409);

        $this->assertSame(1, $rejected->fresh()->replacements()->count());
    }

    public function test_recollection_worklist_surfaces_flagged_work_and_is_permission_gated(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $cashier = $this->makeUser(RoleName::Cashier);
        $specimen = Specimen::factory()->create([
            'status' => SpecimenStatus::RecollectionRequired,
            'recollection_required_at' => now(),
            'rejection_reason_code' => SpecimenRejectionReason::InsufficientQuantity,
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=recollection_required')
            ->assertForbidden();

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/v1/specimens/worklist?status=recollection_required')
            ->assertOk()
            ->assertJsonPath('specimens.0.id', $specimen->id)
            ->assertJsonPath('specimens.0.status', 'recollection_required')
            ->assertJsonPath('specimens.0.rejection_reason_code', 'insufficient_quantity');
    }
}
