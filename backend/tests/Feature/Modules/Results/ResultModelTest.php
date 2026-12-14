<?php

namespace Tests\Feature\Modules\Results;

use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultReview;
use App\Modules\Results\Models\ResultRevision;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ResultModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_result_belongs_to_ordered_examination(): void
    {
        $result = Result::factory()->create();

        $this->assertInstanceOf(OrderedExamination::class, $result->orderedExamination);
        $this->assertSame($result->id, $result->orderedExamination->result->id);
        $this->assertNotNull($result->enteredBy);
    }

    public function test_result_with_nonexistent_work_item_is_rejected(): void
    {
        $this->expectException(QueryException::class);

        Result::factory()->create(['ordered_examination_id' => 999999]);
    }

    public function test_work_item_with_result_cannot_be_deleted(): void
    {
        $ordered = OrderedExamination::factory()->create();
        Result::factory()->create(['ordered_examination_id' => $ordered->id]);

        $this->expectException(QueryException::class);

        $ordered->delete();
    }

    public function test_second_result_for_same_work_item_is_rejected(): void
    {
        $result = Result::factory()->create();

        $this->expectException(QueryException::class);

        Result::factory()->create(['ordered_examination_id' => $result->ordered_examination_id]);
    }

    public function test_result_reviews_are_append_only(): void
    {
        $review = ResultReview::factory()->create();

        $this->assertTrue($review->result->reviews->contains($review));
        $this->assertNotNull($review->reviewer);

        try {
            $review->update(['decision' => 'rejected']);
            $this->fail('Expected RuntimeException on result review update.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        try {
            $review->delete();
            $this->fail('Expected RuntimeException on result review delete.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(1, ResultReview::query()->count());
    }

    public function test_result_revisions_are_append_only_and_require_reason(): void
    {
        $revision = ResultRevision::factory()->create();

        $this->assertTrue($revision->result->revisions->contains($revision));
        $this->assertNotNull($revision->revisedBy);
        $this->assertNotEmpty($revision->reason);

        try {
            $revision->update(['replacement_value' => '0']);
            $this->fail('Expected RuntimeException on result revision update.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        try {
            $revision->delete();
            $this->fail('Expected RuntimeException on result revision delete.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(1, ResultRevision::query()->count());
    }
}
