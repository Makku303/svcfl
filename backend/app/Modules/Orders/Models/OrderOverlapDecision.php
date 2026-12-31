<?php

namespace App\Modules\Orders\Models;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderOverlapDecision extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'standalone_order_item_id',
        'package_order_item_id',
        'examination_id',
        'package_id',
        'package_version_id',
        'decision',
        'reason',
        'decided_by',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'decided_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function standaloneOrderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'standalone_order_item_id');
    }

    public function packageOrderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'package_order_item_id');
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class, 'examination_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function packageVersion(): BelongsTo
    {
        return $this->belongsTo(PackageVersion::class, 'package_version_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
