<?php

namespace App\Modules\Orders\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\PaymentStatus;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Orders (B2-T1): payment transaction against an order (schema only;
 * posting rules are C4 per A1-D04).
 *
 * receipt_number is unique when set (system-generated per transaction;
 * generation is C4). method is a free string (cash/card at launch).
 * Payment status is independent of laboratory status (A1-D04) and is a
 * PaymentStatus enum (B2-T2); reversals are enforced by
 * ManagePaymentWorkflowService. Reversals/refunds are new transactions
 * linked via reverses_payment_id, never edits or deletions.
 */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected $fillable = [
        'order_id',
        'amount',
        'method',
        'reference',
        'receipt_number',
        'received_by',
        'received_at',
        'status',
        'reversed_at',
        'reversal_reason',
        'reverses_payment_id',
    ];

    protected static function newFactory(): PaymentFactory
    {
        return PaymentFactory::new();
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'received_at' => 'datetime',
            'status' => PaymentStatus::class,
            'reversed_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function reversesPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'reverses_payment_id');
    }

    public function paymentItems(): HasMany
    {
        return $this->hasMany(PaymentItem::class, 'payment_id');
    }
}
