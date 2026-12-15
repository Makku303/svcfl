<?php

namespace App\Modules\Visits\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Http\Requests\StoreVisitRequest;
use App\Modules\Visits\Http\Resources\VisitResource;
use App\Modules\Visits\Models\Visit;
use App\Modules\Visits\Services\ManageVisitWorkflowService;
use Illuminate\Http\JsonResponse;

/**
 * HTTP surface for visit check-in and visit summary (C1-T2, A1-D02).
 *
 * Authorization is enforced server-side by VisitPolicy through
 * ManageVisitWorkflowService; this controller only validates input,
 * delegates, and maps results. Check-in returns 201 for a newly
 * created visit and 200 when the idempotency key replays an
 * earlier check-in for the same patient and actor.
 */
class VisitController extends Controller
{
    public function __construct(
        protected ManageVisitWorkflowService $service,
    ) {}

    /**
     * Check a patient in and open a visit.
     */
    public function store(StoreVisitRequest $request): JsonResponse
    {
        $patient = Patient::query()->findOrFail($request->validated()['patient_id']);

        $visit = $this->service->checkIn(
            $request->user(),
            $patient,
            $request->validated()['idempotency_key'],
        );

        $visit->load(['patient', 'registeredBy']);

        return response()->json([
            'visit' => new VisitResource($visit),
        ], $visit->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Visit summary with the append-only status timeline.
     */
    public function show(Visit $visit): JsonResponse
    {
        $visit = $this->service->findForActor(request()->user(), $visit);

        return response()->json([
            'visit' => new VisitResource($visit),
        ]);
    }
}
