<?php

namespace App\Modules\Orders\Models;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Specimens\Models\Specimen;
use Database\Factories\OrderedExaminationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Orders (B2-T1): resolved examination work item.
 *
 * A standalone order line creates one work item; a package line
 * creates one per component. package_id/package_item_id record
 * provenance when generated from a package. unique(order_item_id,
 * examination_id) prevents accidental duplicate work items per line.
 * Specimens and the (single) result attach here. status is an
 * OrderedExaminationStatus enum (B2-T2, A1-D03); transitions are enforced
 * by the workflow services, never by direct status edits.
 */
class OrderedExamination extends Model
{
    /** @use HasFactory<OrderedExaminationFactory> */
    use HasFactory;

    protected $fillable = [
        'order_id',
        'order_item_id',
        'examination_id',
        'package_id',
        'package_version_id',
        'package_item_id',
        'description_snapshot',
        'specimen_type_snapshot',
        'status',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected static function newFactory(): OrderedExaminationFactory
    {
        return OrderedExaminationFactory::new();
    }

    protected function casts(): array
    {
        return [
            'status' => OrderedExaminationStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class, 'examination_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function packageItem(): BelongsTo
    {
        return $this->belongsTo(PackageItem::class, 'package_item_id');
    }

    public function packageVersion(): BelongsTo
    {
        return $this->belongsTo(PackageVersion::class, 'package_version_id');
    }

    public function specimens(): HasMany
    {
        return $this->hasMany(Specimen::class, 'ordered_examination_id');
    }

    public function result(): HasOne
    {
        return $this->hasOne(Result::class, 'ordered_examination_id');
    }
}
