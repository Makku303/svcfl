<?php

namespace App\Modules\PatientRegistry\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Patient search input (C1-T1, A1-D01).
 *
 * Only the approved identifiers are accepted: patient_id, visit_number,
 * or exact first_name + last_name + date_of_birth. Any other field
 * (phone, email, partial name) is ignored by the service and never
 * becomes a search predicate. Authorization is enforced server-side
 * by PatientPolicy via ManagePatientRegistryService.
 */
class SearchPatientsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'patient_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'visit_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'first_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'date_of_birth' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
