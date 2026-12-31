<?php

namespace App\Modules\Results\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreResultRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ordered_examination_id' => ['sometimes', 'required', 'integer', 'exists:ordered_examinations,id'],
            'value' => ['nullable', 'string', 'max:65535'],
            'unit' => ['nullable', 'string', 'max:255'],
            'flag' => ['nullable', 'string', 'max:255'],
        ];
    }
}
