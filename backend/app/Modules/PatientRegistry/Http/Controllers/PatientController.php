<?php

namespace App\Modules\PatientRegistry\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PatientRegistry\Http\Requests\MergePatientsRequest;
use App\Modules\PatientRegistry\Http\Requests\SearchPatientsRequest;
use App\Modules\PatientRegistry\Http\Requests\StorePatientRequest;
use App\Modules\PatientRegistry\Http\Resources\PatientCandidateResource;
use App\Modules\PatientRegistry\Http\Resources\PatientMergeResource;
use App\Modules\PatientRegistry\Http\Resources\PatientResource;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\PatientRegistry\Services\ManagePatientRegistryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * HTTP surface for patient search, registration, and duplicate
 * merge (C1-T1, A1-D01).
 *
 * Authorization is enforced server-side by PatientPolicy through
 * ManagePatientRegistryService; this controller only validates
 * input, delegates, and maps results. Search results are minimized
 * candidate representations; registration returns the new patient
 * plus any exact name + DOB candidates for staff review (never
 * auto-merged).
 */
class PatientController extends Controller
{
    public function __construct(
        protected ManagePatientRegistryService $service,
    ) {}

    /**
     * Search by approved identifiers only (A1-D01): patient ID,
     * visit number, or exact name + date of birth.
     */
    public function search(SearchPatientsRequest $request): AnonymousResourceCollection
    {
        $results = $this->service->search($request->user(), $request->validated());

        return PatientCandidateResource::collection($results);
    }

    /**
     * Register a new patient. Exact name + DOB candidates are
     * returned for review; they are never silently merged.
     */
    public function store(StorePatientRequest $request): JsonResponse
    {
        $result = $this->service->register($request->user(), $request->validated());

        return response()->json([
            'patient' => new PatientResource($result['patient']),
            'candidates' => PatientCandidateResource::collection($result['candidates']),
        ], 201);
    }

    /**
     * Merge a duplicate patient into the surviving record.
     * Registration-lead only, auditable, history-preserving.
     */
    public function merge(MergePatientsRequest $request, Patient $patient): JsonResponse
    {
        $target = Patient::query()->findOrFail($request->validated()['target_patient_id']);

        $merge = $this->service->merge(
            $request->user(),
            $patient,
            $target,
            $request->validated()['reason'],
        );

        return response()->json([
            'merge' => new PatientMergeResource($merge),
            'source' => new PatientResource($patient->refresh()),
            'target' => new PatientResource($target->refresh()),
        ]);
    }
}
