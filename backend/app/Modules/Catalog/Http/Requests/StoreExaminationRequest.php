<?php

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreExaminationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Authorization is enforced server-side by ExaminationPolicy via
     * ManageCatalogService::createExamination (C2-T1).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * reference_range and critical_threshold are nullable generic
     * metadata only: no clinical values are defaulted here (A1-D07
     * gate; approved values are a C2-T3 concern).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'specimen_type' => ['sometimes', 'nullable', 'string', 'max:255'],
            'preparation_instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reference_range' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'critical_threshold' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            // C2-T3 gate (A1-D07): approval details required for each
            // gated clinical field being entered; enforced in
            // ManageCatalogService (permission + presence).
            'clinical_metadata_approvals' => ['sometimes', 'nullable', 'array'],
            'clinical_metadata_approvals.specimen_type' => ['sometimes', 'array'],
            'clinical_metadata_approvals.specimen_type.source' => ['required_with:clinical_metadata_approvals.specimen_type', 'string', 'max:255'],
            'clinical_metadata_approvals.specimen_type.approver_role_label' => ['required_with:clinical_metadata_approvals.specimen_type', 'string', 'max:255'],
            'clinical_metadata_approvals.specimen_type.effective_from' => ['required_with:clinical_metadata_approvals.specimen_type', 'date'],
            'clinical_metadata_approvals.specimen_type.effective_to' => ['nullable', 'date', 'after:clinical_metadata_approvals.specimen_type.effective_from'],
            'clinical_metadata_approvals.preparation_instructions' => ['sometimes', 'array'],
            'clinical_metadata_approvals.preparation_instructions.source' => ['required_with:clinical_metadata_approvals.preparation_instructions', 'string', 'max:255'],
            'clinical_metadata_approvals.preparation_instructions.approver_role_label' => ['required_with:clinical_metadata_approvals.preparation_instructions', 'string', 'max:255'],
            'clinical_metadata_approvals.preparation_instructions.effective_from' => ['required_with:clinical_metadata_approvals.preparation_instructions', 'date'],
            'clinical_metadata_approvals.preparation_instructions.effective_to' => ['nullable', 'date', 'after:clinical_metadata_approvals.preparation_instructions.effective_from'],
            'clinical_metadata_approvals.reference_range' => ['sometimes', 'array'],
            'clinical_metadata_approvals.reference_range.source' => ['required_with:clinical_metadata_approvals.reference_range', 'string', 'max:255'],
            'clinical_metadata_approvals.reference_range.approver_role_label' => ['required_with:clinical_metadata_approvals.reference_range', 'string', 'max:255'],
            'clinical_metadata_approvals.reference_range.effective_from' => ['required_with:clinical_metadata_approvals.reference_range', 'date'],
            'clinical_metadata_approvals.reference_range.effective_to' => ['nullable', 'date', 'after:clinical_metadata_approvals.reference_range.effective_from'],
            'clinical_metadata_approvals.critical_threshold' => ['sometimes', 'array'],
            'clinical_metadata_approvals.critical_threshold.source' => ['required_with:clinical_metadata_approvals.critical_threshold', 'string', 'max:255'],
            'clinical_metadata_approvals.critical_threshold.approver_role_label' => ['required_with:clinical_metadata_approvals.critical_threshold', 'string', 'max:255'],
            'clinical_metadata_approvals.critical_threshold.effective_from' => ['required_with:clinical_metadata_approvals.critical_threshold', 'date'],
            'clinical_metadata_approvals.critical_threshold.effective_to' => ['nullable', 'date', 'after:clinical_metadata_approvals.critical_threshold.effective_from'],
        ];
    }
}
