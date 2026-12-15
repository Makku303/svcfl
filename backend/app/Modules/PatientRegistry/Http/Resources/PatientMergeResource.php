<?php

namespace App\Modules\PatientRegistry\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Authorized merge record (C1-T1, A1-D01).
 *
 * Carries identifiers and the staff-supplied reason only — never
 * patient demographics.
 */
class PatientMergeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $merge = $this->resource;

        return [
            'id' => $merge->id,
            'source_patient_id' => $merge->source_patient_id,
            'target_patient_id' => $merge->target_patient_id,
            'merged_by' => $merge->merged_by,
            'reason' => $merge->reason,
            'created_at' => $merge->created_at?->toISOString(),
        ];
    }
}
