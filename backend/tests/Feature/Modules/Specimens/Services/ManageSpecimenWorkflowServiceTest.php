<?php

namespace Tests\Feature\Modules\Specimens\Services;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Shared\Exceptions\InvalidWorkflowTransitionException;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Services\ManageSpecimenWorkflowService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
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

    public function test_rejection_requires_a_reason_and_records_it_with_the_event(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Collected]);

        try {
            $this->service->reject($actor, $specimen, '');
            $this->fail('Expected ValidationException for missing reason.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->service->reject($actor, $specimen, 'Haemolysed sample');

        $fresh = $specimen->fresh();
        $this->assertSame(SpecimenStatus::Rejected, $fresh->status);
        $this->assertSame('Haemolysed sample', $fresh->rejection_reason);
        $this->assertNotNull($fresh->rejected_at);

        $event = $fresh->events()->where('event_type', 'rejected')->first();
        $this->assertNotNull($event);
        $this->assertSame('Haemolysed sample', $event->details['reason']);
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
        $rejected = Specimen::factory()->create(['status' => SpecimenStatus::Rejected]);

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

    public function test_recollection_required_records_reason_and_timestamp(): void
    {
        $actor = $this->makeUser(RoleName::CollectionStaff);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::Received]);

        $this->service->requireRecollection($actor, $specimen, 'Insufficient volume');

        $fresh = $specimen->fresh();
        $this->assertSame(SpecimenStatus::RecollectionRequired, $fresh->status);
        $this->assertSame('Insufficient volume', $fresh->rejection_reason);
        $this->assertNotNull($fresh->recollection_required_at);
    }

    public function test_unauthorized_actor_cannot_collect_a_specimen(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $specimen = Specimen::factory()->create(['status' => SpecimenStatus::AwaitingCollection]);

        $this->expectException(AuthorizationException::class);

        $this->service->collect($cashier, $specimen);
    }
}
