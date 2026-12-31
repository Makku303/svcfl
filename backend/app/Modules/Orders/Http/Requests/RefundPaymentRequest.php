<?php

namespace App\Modules\Orders\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RefundPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:255'],
            'method' => ['required', 'string', 'in:cash,card'],
            'reference' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:255'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*' => ['required', 'array:order_item_id,amount'],
            'allocations.*.order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'allocations.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
        ];
    }
}
