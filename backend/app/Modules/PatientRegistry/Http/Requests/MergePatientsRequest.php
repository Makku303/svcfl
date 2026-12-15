<?php

namespace App\Modules\PatientRegistry\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Duplicate-merge input (C1-T1, A1-D01).
 *
 * target_patient_id names the surviving record; reason is required
 * so every merge is attributable. Authorization (registration lead
 * only) is enforced server-side by PatientPolicy via
 * ManagePatientRegistryService::merge.
 */
class MergePatientsRequest extends FormRequest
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
            'target_patient_id' => ['required', 'integer', 'min:1', 'exists:patients,id'],
            'reason' => ['required', 'string', 'max:1000'],
        ];
    }
}
