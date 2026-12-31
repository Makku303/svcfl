<?php

namespace Tests\Feature\Modules\Results;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationClinicalMetadataApproval;
use App\Modules\IdentityAccess\Models\User;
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

    public function test_approved_clinical_metadata_is_snapshotted_at_entry_time(): void
    {
        $examination = Examination::factory()->create([
            'reference_range' => '4.0-10.0',
            'critical_threshold' => null,
        ]);
        $approver = User::factory()->create();
        ExaminationClinicalMetadataApproval::factory()->create([
            'examination_id' => $examination->id,
            'field_name' => 'reference_range',
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue('4.0-10.0'),
            'source' => 'Approved LIS protocol',
            'approver_id' => $approver->id,
            'effective_from' => now()->subDay(),
            'effective_to' => null,
        ]);

        $result = Result::factory()->create();
        $result->snapshotApprovedClinicalMetadata($examination, now())->save();
        $fresh = $result->fresh();

        $this->assertFalse($fresh->metadata_missing);
        $this->assertSame('4.0-10.0', $fresh->reference_range_snapshot);
        $this->assertSame('Approved LIS protocol', $fresh->clinical_metadata_snapshot['reference_range']['source']);
        $this->assertSame($approver->id, $fresh->clinical_metadata_snapshot['reference_range']['approver_id']);
        $this->assertNotNull($fresh->metadata_snapshot_at);
    }

    public function test_unapproved_clinical_metadata_is_never_snapshotted(): void
    {
        $examination = Examination::factory()->create([
            'reference_range' => 'pending clinic value',
        ]);
        $result = Result::factory()->create();

        $result->snapshotApprovedClinicalMetadata($examination, now())->save();
        $fresh = $result->fresh();

        $this->assertTrue($fresh->metadata_missing);
        $this->assertNull($fresh->reference_range_snapshot);
        $this->assertSame([], $fresh->clinical_metadata_snapshot);
    }

    public function test_invalid_incomplete_or_missing_metadata_result_cannot_be_released(): void
    {
        foreach ([
            ['value' => null, 'validation_status' => 'incomplete', 'metadata_missing' => false],
            ['value' => 'bad', 'validation_status' => 'invalid', 'metadata_missing' => false],
            ['value' => '5.4', 'validation_status' => 'valid', 'metadata_missing' => true],
        ] as $attributes) {
            try {
                Result::factory()->create(array_merge($attributes, [
                    'status' => 'released',
                    'released_at' => now(),
                ]));
                $this->fail('Expected invalid released result to be rejected.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_pre_contract_release_is_not_valid_for_new_release(): void
    {
        $result = Result::factory()->make([
            'status' => 'released',
            'metadata_missing' => true,
            'validation_status' => 'incomplete',
        ]);
        $result->forceFill(['pre_contract_release' => true])->save();

        $this->assertFalse($result->fresh()->isCompleteAndValidForRelease());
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
