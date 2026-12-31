<?php

namespace App\Modules\Orders\Http\Requests;

use App\Modules\IdentityAccess\Enums\PermissionName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PlaceOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermissionTo(PermissionName::PlaceOrders) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'visit_id' => ['required', 'integer', 'min:1', 'exists:visits,id'],
            // Generate once per submission and reuse for network retries.
            'idempotency_key' => ['required', 'string', 'max:255'],
            'source' => ['sometimes', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['required', 'array:line_type,examination_id,package_id,quantity'],
            'items.*.line_type' => ['required', 'string', 'in:examination,package'],
            'items.*.examination_id' => [
                'required_if:items.*.line_type,examination',
                'prohibited_unless:items.*.line_type,examination',
                'integer',
                'min:1',
                'exists:examinations,id',
            ],
            'items.*.package_id' => [
                'required_if:items.*.line_type,package',
                'prohibited_unless:items.*.line_type,package',
                'integer',
                'min:1',
                'exists:packages,id',
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'overlap_decisions' => ['sometimes', 'array'],
            'overlap_decisions.*' => ['required', 'array:examination_id,package_id,decision,reason'],
            'overlap_decisions.*.examination_id' => ['required', 'integer', 'min:1', 'exists:examinations,id'],
            'overlap_decisions.*.package_id' => ['required', 'integer', 'min:1', 'exists:packages,id'],
            'overlap_decisions.*.decision' => ['required', 'string', 'in:deduplicate,keep_separate'],
            'overlap_decisions.*.reason' => ['required', 'string', 'max:255'],
        ];
    }
}
