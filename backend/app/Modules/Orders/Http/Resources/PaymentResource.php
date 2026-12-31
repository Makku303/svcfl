<?php

namespace App\Modules\Orders\Http\Resources;

use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Support\PaymentReferenceRedactor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payment */
class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'transaction_type' => $this->transaction_type->value,
            'related_payment_id' => $this->related_payment_id,
            'reverses_payment_id' => $this->reverses_payment_id,
            'amount' => (string) $this->amount,
            'method' => $this->method,
            'reference' => PaymentReferenceRedactor::display($this->reference),
            'receipt_number' => $this->receipt_number,
            'status' => $this->status->value,
            'received_at' => $this->received_at?->toISOString(),
            'allocations' => $this->whenLoaded('paymentItems', fn () => $this->paymentItems
                ->map(fn ($allocation) => [
                    'order_item_id' => $allocation->order_item_id,
                    'amount' => (string) $allocation->amount,
                ])
                ->values()),
        ];
    }
}
