<?php

namespace App\Modules\Orders\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Visits\Models\Visit;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Orders (B2-T1): an order placed during a visit.
 *
 * order_number is unique and assigned only when an order is created
 * (A1-D02; generation is C3). source is a free string (e.g. walk_in).
 * status is an OrderStatus enum (B2-T2, A1-D03); transitions are enforced
 * by ManageOrderWorkflowService, never by direct status edits.
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $fillable = [
        'visit_id',
        'order_number',
        'idempotency_key',
        'idempotency_payload_hash',
        'ordered_by',
        'source',
        'status',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected static function newFactory(): OrderFactory
    {
        return OrderFactory::new();
    }

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function orderedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ordered_by');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function orderedExaminations(): HasMany
    {
        return $this->hasMany(OrderedExamination::class, 'order_id');
    }

    public function overlapDecisions(): HasMany
    {
        return $this->hasMany(OrderOverlapDecision::class, 'order_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'order_id');
    }
}
