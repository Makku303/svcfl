<?php

namespace Tests\Feature\Modules\Specimens;

use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Specimens\Enums\SpecimenRejectionReason;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Models\SpecimenEvent;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class SpecimenModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_specimen_belongs_to_ordered_examination(): void
    {
        $specimen = Specimen::factory()->create();

        $this->assertInstanceOf(OrderedExamination::class, $specimen->orderedExamination);
        $this->assertTrue($specimen->orderedExamination->specimens->contains($specimen));
    }

    public function test_specimen_with_nonexistent_work_item_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        Specimen::factory()->create(['ordered_examination_id' => 999999]);
    }

    public function test_work_item_with_specimens_cannot_be_deleted(): void
    {
        $ordered = OrderedExamination::factory()->create();
        Specimen::factory()->create(['ordered_examination_id' => $ordered->id]);

        $this->expectException(QueryException::class);

        $ordered->delete();
    }

    public function test_duplicate_accession_number_is_rejected(): void
    {
        Specimen::factory()->create(['accession_number' => 'ACC-0001']);

        $this->expectException(QueryException::class);

        Specimen::factory()->create(['accession_number' => 'ACC-0001']);
    }

    public function test_duplicate_barcode_identifier_is_rejected(): void
    {
        Specimen::factory()->create(['barcode_identifier' => 'BC-0001']);

        $this->expectException(QueryException::class);

        Specimen::factory()->create(['barcode_identifier' => 'BC-0001']);
    }

    public function test_recollection_links_to_replaced_specimen(): void
    {
        $rejected = Specimen::factory()->create([
            'status' => 'rejected',
            'rejection_reason_code' => SpecimenRejectionReason::InsufficientQuantity,
        ]);
        $recollection = Specimen::factory()->create([
            'ordered_examination_id' => $rejected->ordered_examination_id,
            'replaces_specimen_id' => $rejected->id,
        ]);

        $this->assertSame($rejected->id, $recollection->replacesSpecimen->id);
        $this->assertTrue($rejected->fresh()->replacements->contains($recollection));
    }

    public function test_specimen_events_are_append_only(): void
    {
        $event = SpecimenEvent::factory()->create();

        try {
            $event->update(['event_type' => 'received']);
            $this->fail('Expected RuntimeException on specimen event update.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        try {
            $event->delete();
            $this->fail('Expected RuntimeException on specimen event delete.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(1, SpecimenEvent::query()->count());
        $this->assertTrue($event->fresh()->specimen->events->contains($event));
    }
}
