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
        ];
    }
}
