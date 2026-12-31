<?php

namespace App\Modules\Results\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Http\Requests\StoreResultRequest;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultReview;
use App\Modules\Results\Services\ManageResultWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ResultController extends Controller
{
    public function __construct(
        protected ManageResultWorkflowService $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! $actor->hasPermissionTo(PermissionName::ReviewResults)
            && ! $actor->hasPermissionTo(PermissionName::AuthorizeResults)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $results = Result::query()
            ->with([
                'orderedExamination.examination',
                'enteredBy',
                'authorizedBy',
                'reviews.reviewer',
            ])
            ->whereIn('status', ['entered', 'needs_review'])
            ->orderByRaw("CASE WHEN status = 'entered' THEN 0 ELSE 1 END")
            ->orderBy('entered_at')
            ->get();

        return response()->json([
            'results' => $results->map(fn (Result $result) => $this->serialize($result)),
        ]);
    }

    public function show(Request $request, Result $result): JsonResponse
    {
        $actor = $request->user();
        if (! $actor->hasPermissionTo(PermissionName::ReviewResults)
            && ! $actor->hasPermissionTo(PermissionName::AuthorizeResults)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return response()->json([
            'result' => $this->serialize($result),
        ]);
    }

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

    public function submitForReview(Request $request, Result $result): JsonResponse
    {
        $submitted = $this->workflow->submitForReview($request->user(), $result);

        return response()->json([
            'result' => $this->serialize($submitted),
        ]);
    }

    public function requestChanges(Request $request, Result $result): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:1', 'max:255'],
        ]);

        $updated = $this->workflow->requestChanges(
            $request->user(),
            $result,
            trim($validated['reason']),
        );

        return response()->json([
            'result' => $this->serialize($updated),
        ]);
    }

    public function authorize(Request $request, Result $result): JsonResponse
    {
        $authorized = $this->workflow->authorize($request->user(), $result);

        return response()->json([
            'result' => $this->serialize($authorized),
        ]);
    }

    public function reviews(Request $request, Result $result): JsonResponse
    {
        $actor = $request->user();
        if (! $actor->hasPermissionTo(PermissionName::ReviewResults)
            && ! $actor->hasPermissionTo(PermissionName::AuthorizeResults)
            && ! $actor->hasPermissionTo(PermissionName::ReleaseResults)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $reviews = $result->reviews()
            ->with('reviewer')
            ->orderBy('reviewed_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'reviews' => $reviews->map(fn (ResultReview $review) => [
                'id' => $review->id,
                'reviewer_id' => $review->reviewer_id,
                'reviewer_name' => $review->reviewer?->name,
                'decision' => $review->decision,
                'reason' => $review->reason,
                'reviewed_at' => $review->reviewed_at?->toISOString(),
            ]),
        ]);
    }

    protected function serialize(Result $result): array
    {
        $result->loadMissing(['orderedExamination.examination', 'enteredBy', 'authorizedBy', 'reviews.reviewer']);

        return [
            'id' => $result->id,
            'ordered_examination_id' => $result->ordered_examination_id,
            'ordered_examination' => $result->orderedExamination === null ? null : [
                'id' => $result->orderedExamination->id,
                'description_snapshot' => $result->orderedExamination->description_snapshot,
                'examination' => $result->orderedExamination->examination === null ? null : [
                    'id' => $result->orderedExamination->examination->id,
                    'code' => $result->orderedExamination->examination->code,
                    'name' => $result->orderedExamination->examination->name,
                ],
            ],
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
            'authorized_by' => $result->authorized_by,
            'authorized_at' => $result->authorized_at?->toISOString(),
            'reviewed_at' => $result->reviewed_at?->toISOString(),
            'reviews' => $result->reviews
                ->sortBy([['reviewed_at', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn (ResultReview $review) => [
                    'id' => $review->id,
                    'reviewer_id' => $review->reviewer_id,
                    'reviewer_name' => $review->reviewer?->name,
                    'decision' => $review->decision,
                    'reason' => $review->reason,
                    'reviewed_at' => $review->reviewed_at?->toISOString(),
                ]),
        ];
    }
}
