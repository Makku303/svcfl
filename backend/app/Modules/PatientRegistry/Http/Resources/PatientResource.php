<?php

namespace App\Modules\PatientRegistry\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PatientResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * Full patient representation for an authorized registration
     * response (C1-T1). Search/candidate lists use
     * PatientCandidateResource instead, which exposes only the
     * minimum necessary fields (A1-D01).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $patient = $this->resource;

        return [
            'id' => $patient->id,
            'first_name' => $patient->first_name,
            'last_name' => $patient->last_name,
            'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
            'sex' => $patient->sex,
            'contact_phone' => $patient->contact_phone,
            'email' => $patient->email,
            'address' => $patient->address,
            'merged_into_patient_id' => $patient->merged_into_patient_id,
            'merged_at' => $patient->merged_at?->toISOString(),
            'created_at' => $patient->created_at?->toISOString(),
            'updated_at' => $patient->updated_at?->toISOString(),
        ];
    }
}
