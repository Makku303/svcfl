<?php

namespace App\Modules\Results\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Http\Requests\StoreResultRequest;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Services\ManageResultWorkflowService;
use Illuminate\Http\JsonResponse;

class ResultController extends Controller
{
    public function __construct(
        protected ManageResultWorkflowService $workflow,
    ) {}

    public function store(StoreResultRequest $request, ?OrderedExamination $orderedExamination = null): JsonResponse
    {
        $validated = $request->validated();

        if ($orderedExamination === null) {
            $orderedExamination = OrderedExamination::query()
                ->findOrFail($validated['ordered_examination_id']);
        }

        $result = $this->workflow->enter(
            $request->user(),
            $orderedExamination,
            $validated,
        );

        return response()->json([
            'result' => $this->serialize($result),
        ], 201);
    }

    protected function serialize(Result $result): array
    {
        $result->loadMissing(['orderedExamination.examination', 'enteredBy']);

        return [
            'id' => $result->id,
            'ordered_examination_id' => $result->ordered_examination_id,
            'value' => $result->value,
            'unit' => $result->unit,
            'flag' => $result->flag,
            'validation_status' => $result->validation_status,
            'validation_flags' => $result->validation_flags,
            'metadata_missing' => $result->metadata_missing,
            'clinical_metadata_snapshot' => $result->clinical_metadata_snapshot,
            'metadata_snapshot_at' => $result->metadata_snapshot_at?->toISOString(),
            'status' => $result->status->value,
            'entry_source' => $result->entry_source,
            'entered_by' => $result->entered_by,
            'entered_at' => $result->entered_at?->toISOString(),
        ];
    }
}
