<?php

namespace App\Modules\PatientRegistry\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Minimized patient candidate for search/duplicate review (C1-T1).
 *
 * Exposes only the minimum necessary details approved in A1-D01:
 * name, date of birth, and contact last-4. Full phone, email, and
 * address are never included in candidate lists.
 */
class PatientCandidateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $patient = $this->resource;
        $phone = (string) ($patient->contact_phone ?? '');

        return [
            'id' => $patient->id,
            'first_name' => $patient->first_name,
            'last_name' => $patient->last_name,
            'date_of_birth' => $patient->date_of_birth?->format('Y-m-d'),
            'contact_phone_last4' => $phone === '' ? null : substr($phone, -4),
        ];
    }
}
