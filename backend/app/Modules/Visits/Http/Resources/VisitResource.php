<?php

namespace App\Modules\Visits\Http\Resources;

use App\Modules\Visits\Enums\VisitStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Visit representation for check-in and visit-summary responses
 * (C1-T2).
 *
 * The patient sub-object is minimized to identity fields only
 * (id, name, date of birth) — contact details and address are never
 * exposed on visit screens. status_history is included only when
 * the relation is loaded (visit-summary view), never on the
 * check-in response.
 */
class VisitResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $visit = $this->resource;
        $patient = $visit->patient;

        return [
            'id' => $visit->id,
            'visit_number' => $visit->visit_number,
            'patient_id' => $visit->patient_id,
            'patient' => $patient === null ? null : [
                'id' => $patient->id,
                'first_name' => $patient->first_name,
                'last_name' => $patient->last_name,
                'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
            ],
            'status' => $visit->status->value,
            'status_label' => $visit->status->label(),
            'checked_in_at' => $visit->checked_in_at?->toISOString(),
            'registered_by' => $visit->registered_by,
            'registered_by_name' => $visit->registeredBy?->name,
            'completed_at' => $visit->completed_at?->toISOString(),
            'cancelled_at' => $visit->cancelled_at?->toISOString(),
            'cancellation_reason' => $visit->cancellation_reason,
            'created_at' => $visit->created_at?->toISOString(),
            'updated_at' => $visit->updated_at?->toISOString(),
            'status_history' => $this->whenLoaded('statusHistories', function () use ($visit) {
                return $visit->statusHistories->map(function ($entry) {
                    $status = VisitStatus::tryFrom((string) $entry->status);

                    return [
                        'id' => $entry->id,
                        'status' => $entry->status,
                        'status_label' => $status?->label() ?? $entry->status,
                        'actor_id' => $entry->actor_id,
                        'occurred_at' => $entry->occurred_at?->toISOString(),
                        'details' => $entry->details,
                    ];
                })->values()->all();
            }),
        ];
    }
}
