<?php

namespace Tests\Feature\Modules\Orders;

use App\Modules\Catalog\Models\Examination;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultReview;
use App\Modules\Results\Models\ResultRevision;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Models\SpecimenEvent;
use App\Modules\Visits\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TraceabilityChainTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_chain_is_navigable_in_both_directions(): void
    {
        $staff = User::factory()->create();
        $patient = Patient::factory()->create();
        $visit = Visit::factory()->create([
            'patient_id' => $patient->id,
            'registered_by' => $staff->id,
        ]);
        $order = Order::factory()->create([
            'visit_id' => $visit->id,
            'ordered_by' => $staff->id,
        ]);
        $examination = Examination::factory()->create();
        $item = OrderItem::factory()->create([
            'order_id' => $order->id,
            'examination_id' => $examination->id,
        ]);
        $ordered = OrderedExamination::factory()->create([
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'examination_id' => $examination->id,
        ]);
        $specimen = Specimen::factory()->create([
            'ordered_examination_id' => $ordered->id,
        ]);
        $event = SpecimenEvent::factory()->create([
            'specimen_id' => $specimen->id,
            'actor_id' => $staff->id,
        ]);
        $result = Result::factory()->create([
            'ordered_examination_id' => $ordered->id,
            'entered_by' => $staff->id,
        ]);
        $review = ResultReview::factory()->create([
            'result_id' => $result->id,
            'reviewer_id' => $staff->id,
        ]);
        $revision = ResultRevision::factory()->create([
            'result_id' => $result->id,
            'revised_by' => $staff->id,
        ]);

        // Forward: specimen/result up to patient.
        $this->assertSame($ordered->id, $specimen->orderedExamination->id);
        $this->assertSame($order->id, $ordered->order->id);
        $this->assertSame($visit->id, $order->visit->id);
        $this->assertSame($patient->id, $visit->patient->id);
        $this->assertSame($item->id, $ordered->orderItem->id);
        $this->assertSame($examination->id, $ordered->examination->id);
        $this->assertSame($result->id, $ordered->result->id);

        // Backward: patient down to result history.
        $this->assertTrue($patient->fresh()->visits->contains($visit));
        $this->assertTrue($visit->fresh()->orders->contains($order));
        $this->assertTrue($order->fresh()->orderItems->contains($item));
        $this->assertTrue($order->fresh()->orderedExaminations->contains($ordered));
        $this->assertTrue($item->fresh()->orderedExaminations->contains($ordered));
        $this->assertTrue($ordered->fresh()->specimens->contains($specimen));
        $this->assertTrue($specimen->fresh()->events->contains($event));
        $this->assertTrue($result->fresh()->reviews->contains($review));
        $this->assertTrue($result->fresh()->revisions->contains($revision));
    }
}
