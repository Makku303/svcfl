<?php

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePackageRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Authorization is enforced server-side by PackagePolicy via
     * ManageCatalogService::createPackage (C2-T1).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * components is the first composition version: each entry names
     * an examination and a positive quantity. Composition rules
     * (non-empty, no duplicates, active examinations only) are
     * enforced by ManageCatalogService with field-level errors.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date'],
            'version_effective_from' => ['sometimes', 'nullable', 'date'],
            'version_effective_to' => ['sometimes', 'nullable', 'date'],
            'components' => ['required', 'array', 'min:1'],
            'components.*.examination_id' => ['required', 'integer', 'min:1'],
            'components.*.quantity' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
