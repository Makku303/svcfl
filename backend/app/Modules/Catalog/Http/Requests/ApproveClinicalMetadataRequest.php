<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Models\ExaminationClinicalMetadataApproval;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ApproveClinicalMetadataRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Authorization is enforced server-side by ExaminationPolicy
     * via ManageCatalogService::approveClinicalMetadata (C2-T3).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Approves the examination's current value for one gated field
     * (A1-D07): the approval record captures the source, the
     * approver role label (delegation), and the effective window.
     * No clinical value is supplied or defaulted here.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'field' => ['required', 'string', 'in:'.implode(',', ExaminationClinicalMetadataApproval::GATED_FIELDS)],
            'source' => ['required', 'string', 'max:255'],
            'approver_role_label' => ['required', 'string', 'max:255'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after:effective_from'],
        ];
    }
}
