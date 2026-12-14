<?php

namespace App\Modules\Orders\Models;

use Database\Factories\PaymentItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Orders (B2-T1): allocation of a payment to a billable order item.
 *
 * Supports partial payment (A1-D04). unique(payment_id,
 * order_item_id) prevents double-allocation within one transaction.
 */
class PaymentItem extends Model
{
    /** @use HasFactory<PaymentItemFactory> */
    use HasFactory;

    protected $fillable = [
        'payment_id',
        'order_item_id',
        'amount',
    ];

    protected static function newFactory(): PaymentItemFactory
    {
        return PaymentItemFactory::new();
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}
