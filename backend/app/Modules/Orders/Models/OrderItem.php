<?php

namespace App\Modules\Orders\Models;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Orders (B2-T1): selected billable line (standalone examination or
 * package) with order-time snapshots.
 *
 * Exactly one of examination_id / package_id is set, matching
 * line_type ('examination'|'package') — enforced by a database CHECK
 * (SQLite triggers / MySQL constraint; see the migration). Snapshot
 * columns freeze description/price at order time so later catalog
 * edits never rewrite historical orders (ARCHITECTURE section 6).
 */
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    protected $fillable = [
        'order_id',
        'line_type',
        'examination_id',
        'package_id',
        'description_snapshot',
        'unit_price_snapshot',
        'quantity',
        'line_total_snapshot',
    ];

    protected static function newFactory(): OrderItemFactory
    {
        return OrderItemFactory::new();
    }

    protected function casts(): array
    {
        return [
            'unit_price_snapshot' => 'decimal:2',
            'quantity' => 'integer',
            'line_total_snapshot' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class, 'examination_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function orderedExaminations(): HasMany
    {
        return $this->hasMany(OrderedExamination::class, 'order_item_id');
    }

    public function paymentItems(): HasMany
    {
        return $this->hasMany(PaymentItem::class, 'order_item_id');
    }
}
