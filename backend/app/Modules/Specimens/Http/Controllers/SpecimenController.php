<?php

namespace App\Modules\Specimens\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\Specimens\Enums\SpecimenRejectionReason;
use App\Modules\Specimens\Enums\SpecimenStatus;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Specimens\Services\ManageSpecimenWorkflowService;
use App\Modules\Specimens\Services\QuerySpecimenWorklistService;
use App\Modules\Specimens\Services\SpecimenLabelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpecimenController extends Controller
{
    public function __construct(
        protected SpecimenLabelService $labelService,
        protected ManageSpecimenWorkflowService $workflow,
        protected QuerySpecimenWorklistService $worklistQuery,
    ) {}

    public function worklist(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless(
            $actor->hasPermissionTo(PermissionName::CollectSpecimens)
                || $actor->hasPermissionTo(PermissionName::ReceiveSpecimens)
                || $actor->hasPermissionTo(PermissionName::RejectSpecimens)
                || $actor->hasPermissionTo(PermissionName::RecollectSpecimens)
                || $actor->hasPermissionTo(PermissionName::EnterResults),
            403,
            'You are not authorized to view specimen worklists.',
        );

        $status = $request->string('status')->trim()->toString();
        $statusFilter = $status === '' ? null : SpecimenStatus::tryFrom($status);
        if ($status !== '' && $statusFilter === null) {
            throw ValidationException::withMessages([
                'status' => ['The requested specimen status is invalid.'],
            ]);
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $specimens = $this->worklistQuery->query($statusFilter, $validated['search'] ?? null);

        return response()->json([
            'specimens' => $specimens->map(fn (Specimen $specimen) => $this->worklistItem($specimen)),
        ]);
    }

    public function collect(Request $request, Specimen $specimen): JsonResponse
    {
        $identity = $this->validateIdentity($request, $specimen);

        $collected = $this->workflow->collect(
            $request->user(),
            $specimen,
            $identity['expected_status'] ?? null,
            $identity['expected_updated_at'] ?? null,
        );

        return response()->json([
            'specimen' => $this->worklistItem($collected->fresh([
                'orderedExamination.order.visit.patient',
                'orderedExamination.examination',
                'collectedBy',
                'receivedBy',
            ])),
        ], 200);
    }

    public function receive(Request $request, Specimen $specimen): JsonResponse
    {
        $identity = $this->validateIdentity($request, $specimen);

        $received = $this->workflow->receive(
            $request->user(),
            $specimen,
            $identity['expected_status'] ?? null,
            $identity['expected_updated_at'] ?? null,
        );

        return response()->json([
            'specimen' => $this->worklistItem($received->fresh([
                'orderedExamination.order.visit.patient',
                'orderedExamination.examination',
                'collectedBy',
                'receivedBy',
            ])),
        ], 200);
    }

    public function reject(Request $request, Specimen $specimen): JsonResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', Rule::enum(SpecimenRejectionReason::class)],
            'reason_detail' => ['nullable', 'string', 'max:255'],
            'expected_status' => ['sometimes', 'nullable', Rule::enum(SpecimenStatus::class)],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $rejected = $this->workflow->reject(
            $request->user(),
            $specimen,
            SpecimenRejectionReason::from($validated['reason_code']),
            $validated['reason_detail'] ?? null,
            $validated['expected_status'] ?? null,
            $validated['expected_updated_at'] ?? null,
        );

        return response()->json([
            'specimen' => $this->worklistItem($rejected->load([
                'orderedExamination.order.visit.patient',
                'orderedExamination.examination',
                'events',
                'replacesSpecimen.events',
                'replacements.events',
            ])),
        ]);
    }

    public function requireRecollection(Request $request, Specimen $specimen): JsonResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', Rule::enum(SpecimenRejectionReason::class)],
            'reason_detail' => ['nullable', 'string', 'max:255'],
            'expected_status' => ['sometimes', 'nullable', Rule::enum(SpecimenStatus::class)],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $updated = $this->workflow->requireRecollection(
            $request->user(),
            $specimen,
            SpecimenRejectionReason::from($validated['reason_code']),
            $validated['reason_detail'] ?? null,
            $validated['expected_status'] ?? null,
            $validated['expected_updated_at'] ?? null,
        );

        return response()->json([
            'specimen' => $this->worklistItem($updated->load([
                'orderedExamination.order.visit.patient',
                'orderedExamination.examination',
                'events',
                'replacesSpecimen.events',
                'replacements.events',
            ])),
        ]);
    }

    public function recollect(Request $request, Specimen $specimen): JsonResponse
    {
        $validated = $request->validate([
            'accession_number' => ['nullable', 'string', 'max:255'],
            'barcode_identifier' => ['nullable', 'string', 'max:255'],
            'specimen_type' => ['nullable', 'string', 'max:255'],
            'expected_status' => ['sometimes', 'nullable', Rule::enum(SpecimenStatus::class)],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $replacement = $this->workflow->recollect(
            $request->user(),
            $specimen,
            $validated,
            $validated['expected_status'] ?? null,
            $validated['expected_updated_at'] ?? null,
        );

        return response()->json([
            'specimen' => $this->worklistItem($replacement->load([
                'orderedExamination.order.visit.patient',
                'orderedExamination.examination',
                'events',
                'replacesSpecimen.events',
                'replacements.events',
            ])),
        ], 201);
    }

    public function label(Request $request, Specimen $specimen): Response
    {
        $label = $this->labelService->labelData($request->user(), $specimen);

        return response()->view('specimens.label', $label);
    }

    public function recordPrintOutcome(Request $request, Specimen $specimen): JsonResponse
    {
        $validated = $request->validate([
            'outcome' => ['required', 'string', 'in:succeeded,failed'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->labelService->recordPrintOutcome(
            $request->user(),
            $specimen,
            $validated['outcome'] === 'succeeded',
            $validated['reason'] ?? null,
        );

        return response()->json([
            'outcome' => $validated['outcome'],
        ], 202);
    }

    protected function validateIdentity(Request $request, Specimen $specimen): array
    {
        $validated = $request->validate([
            'barcode_identifier' => ['required', 'string', 'max:255'],
            'patient_id' => ['required', 'integer', 'min:1'],
            'visit_number' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date'],
            'expected_status' => ['sometimes', 'nullable', Rule::enum(SpecimenStatus::class)],
            'expected_updated_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $workItem = $specimen->orderedExamination()->with('order.visit.patient')->firstOrFail();
        $visit = $workItem->order->visit;
        $patient = $visit->patient;

        $errors = [];
        if (! hash_equals($specimen->barcode_identifier, $validated['barcode_identifier'])) {
            $errors['barcode_identifier'] = ['The scanned barcode does not match this specimen.'];
        }
        if ((int) $patient->id !== (int) $validated['patient_id']) {
            $errors['patient_id'] = ['The confirmed patient does not match this specimen.'];
        }
        if ($visit->visit_number !== trim($validated['visit_number'])) {
            $errors['visit_number'] = ['The confirmed visit does not match this specimen.'];
        }
        if (! empty($validated['first_name']) && strcasecmp(trim($patient->first_name ?? ''), trim($validated['first_name'])) !== 0) {
            $errors['first_name'] = ['The confirmed patient name does not match.'];
        }
        if (! empty($validated['last_name']) && strcasecmp(trim($patient->last_name ?? ''), trim($validated['last_name'])) !== 0) {
            $errors['last_name'] = ['The confirmed patient name does not match.'];
        }
        if (! empty($validated['date_of_birth'])) {
            $confirmedDob = $validated['date_of_birth'];
            $actualDob = $patient->date_of_birth?->format('Y-m-d');
            if ($actualDob !== $confirmedDob) {
                $errors['date_of_birth'] = ['The confirmed date of birth does not match.'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $validated;
    }

    protected function worklistItem(Specimen $specimen): array
    {
        $workItem = $specimen->orderedExamination;
        $order = $workItem?->order;
        $visit = $order?->visit;
        $patient = $visit?->patient;

        return [
            'id' => $specimen->id,
            'accession_number' => $specimen->accession_number,
            'barcode_identifier' => $specimen->barcode_identifier,
            'specimen_type' => $specimen->specimen_type,
            'status' => $specimen->status->value,
            'status_label' => $specimen->status->label(),
            'collected_at' => $specimen->collected_at?->toISOString(),
            'received_at' => $specimen->received_at?->toISOString(),
            'rejected_at' => $specimen->rejected_at?->toISOString(),
            'recollection_required_at' => $specimen->recollection_required_at?->toISOString(),
            'rejection_reason_code' => $specimen->rejection_reason_code?->value,
            'rejection_reason_detail' => $specimen->rejection_reason_detail,
            'updated_at' => $specimen->updated_at?->toISOString(),
            'replaces_specimen_id' => $specimen->replaces_specimen_id,
            'replaces_specimen' => $specimen->replacesSpecimen ? [
                'id' => $specimen->replacesSpecimen->id,
                'accession_number' => $specimen->replacesSpecimen->accession_number,
                'status' => $specimen->replacesSpecimen->status->value,
                'events' => $this->eventHistory($specimen->replacesSpecimen),
            ] : null,
            'replacements' => $specimen->replacements->map(fn (Specimen $replacement) => [
                'id' => $replacement->id,
                'accession_number' => $replacement->accession_number,
                'barcode_identifier' => $replacement->barcode_identifier,
                'status' => $replacement->status->value,
                'events' => $this->eventHistory($replacement),
            ])->values(),
            'events' => $this->eventHistory($specimen),
            'patient' => $patient ? [
                'id' => $patient->id,
                'first_name' => $patient->first_name,
                'last_name' => $patient->last_name,
                'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
            ] : null,
            'visit' => $visit ? [
                'id' => $visit->id,
                'visit_number' => $visit->visit_number,
            ] : null,
            'examination' => $workItem ? [
                'id' => $workItem->id,
                'description' => $workItem->description_snapshot,
                'specimen_type' => $workItem->specimen_type_snapshot,
            ] : null,
        ];
    }

    protected function eventHistory(Specimen $specimen): array
    {
        return $specimen->events->map(fn ($event) => [
            'id' => $event->id,
            'event_type' => $event->event_type,
            'actor_id' => $event->actor_id,
            'occurred_at' => $event->occurred_at?->toISOString(),
            'details' => $event->details,
        ])->all();
    }
}
