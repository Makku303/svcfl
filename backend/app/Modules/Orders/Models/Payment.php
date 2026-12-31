<?php

namespace App\Modules\Orders\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\PaymentStatus;
use App\Modules\Orders\Enums\PaymentTransactionType;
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
 * Payment status is independent of laboratory status (A1-D04). Each
 * transaction has an explicit PaymentTransactionType; refunds and
 * adjustments use related_payment_id, while full reversals retain
 * reverses_payment_id. Originals remain traceable and are not deleted.
 * C4 posting code computes reference_fingerprint from the canonical
 * method/reference pair and validates against legacy raw references.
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
        'transaction_type',
        'related_payment_id',
        'idempotency_key',
        'idempotency_payload_hash',
        'reference_fingerprint',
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
            'transaction_type' => PaymentTransactionType::class,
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

    public function relatedPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'related_payment_id');
    }

    public function relatedTransactions(): HasMany
    {
        return $this->hasMany(Payment::class, 'related_payment_id');
    }

    public function reversalTransactions(): HasMany
    {
        return $this->hasMany(Payment::class, 'reverses_payment_id');
    }

    public function paymentItems(): HasMany
    {
        return $this->hasMany(PaymentItem::class, 'payment_id');
    }
}
