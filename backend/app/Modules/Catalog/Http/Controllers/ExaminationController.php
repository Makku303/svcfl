<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Http\Requests\ApproveClinicalMetadataRequest;
use App\Modules\Catalog\Http\Requests\RecordExaminationPriceRequest;
use App\Modules\Catalog\Http\Requests\StoreExaminationRequest;
use App\Modules\Catalog\Http\Requests\UpdateExaminationRequest;
use App\Modules\Catalog\Http\Resources\ExaminationResource;
use App\Modules\Catalog\Http\Resources\PriceRecordResource;
use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Services\ManageCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * HTTP surface for examination catalog administration (C2-T1).
 *
 * Authorization is enforced server-side by ExaminationPolicy through
 * ManageCatalogService; this controller only validates input,
 * delegates, and maps results. There is no delete endpoint:
 * examinations are deactivated instead, preserving history.
 */
class ExaminationController extends Controller
{
    public function __construct(
        protected ManageCatalogService $service,
    ) {}

    /**
     * List examinations with their price history.
     */
    public function index(): AnonymousResourceCollection
    {
        return ExaminationResource::collection($this->service->listExaminations(request()->user()));
    }

    /**
     * Create an examination with its initial price record.
     */
    public function store(StoreExaminationRequest $request): JsonResponse
    {
        $examination = $this->service->createExamination($request->user(), $request->validated());

        return response()->json([
            'examination' => new ExaminationResource($examination),
        ], 201);
    }

    /**
     * Show one examination with its price history.
     */
    public function show(Examination $examination): JsonResponse
    {
        $examination = $this->service->findExamination(request()->user(), $examination);

        return response()->json([
            'examination' => new ExaminationResource($examination),
        ]);
    }

    /**
     * Update examination definition fields. A unit_price here is
     * recorded as a new effective-dated price record.
     */
    public function update(UpdateExaminationRequest $request, Examination $examination): JsonResponse
    {
        $examination = $this->service->updateExamination($request->user(), $examination, $request->validated());

        return response()->json([
            'examination' => new ExaminationResource($examination),
        ]);
    }

    /**
     * Record a new effective-dated price for the examination.
     */
    public function recordPrice(RecordExaminationPriceRequest $request, Examination $examination): JsonResponse
    {
        $validated = $request->validated();

        $record = $this->service->recordExaminationPrice(
            $request->user(),
            $examination,
            $validated['unit_price'],
            $validated['effective_from'] ?? null,
            $validated['effective_to'] ?? null,
        );

        return response()->json([
            'price_record' => new PriceRecordResource($record),
        ], 201);
    }

    /**
     * Approve the examination's current value for one gated
     * clinical metadata field (C2-T3, A1-D07). Returns the updated
     * examination with its approval history.
     */
    public function approveClinicalMetadata(ApproveClinicalMetadataRequest $request, Examination $examination): JsonResponse
    {
        $validated = $request->validated();

        $this->service->approveClinicalMetadata(
            $request->user(),
            $examination,
            $validated['field'],
            [
                'source' => $validated['source'],
                'approver_role_label' => $validated['approver_role_label'],
                'effective_from' => $validated['effective_from'],
                'effective_to' => $validated['effective_to'] ?? null,
            ],
        );

        $examination = $this->service->findExamination($request->user(), $examination);

        return response()->json([
            'examination' => new ExaminationResource($examination),
        ], 201);
    }

    /**
     * Deactivate the examination so it cannot be newly ordered.
     */
    public function deactivate(Examination $examination): JsonResponse
    {
        $examination = $this->service->deactivateExamination(request()->user(), $examination);

        return response()->json([
            'examination' => new ExaminationResource($examination),
        ]);
    }

    /**
     * Reactivate a deactivated examination.
     */
    public function reactivate(Examination $examination): JsonResponse
    {
        $examination = $this->service->reactivateExamination(request()->user(), $examination);

        return response()->json([
            'examination' => new ExaminationResource($examination),
        ]);
    }
}
