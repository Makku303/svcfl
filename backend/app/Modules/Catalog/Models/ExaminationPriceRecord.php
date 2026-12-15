<?php

namespace App\Modules\Catalog\Models;

use App\Modules\IdentityAccess\Models\User;
use Database\Factories\ExaminationPriceRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catalog (C2-T1): one effective-dated price for an examination.
 *
 * Append-only price history: the price applicable at a given time is
 * the latest record whose effective_from is at or before that time
 * (and whose effective_to, when set, is after it). Records are never
 * edited or deleted through the catalog service — a price change is
 * a new record, so historical resolution stays reproducible.
 * examinations.unit_price is the current-price cache kept in sync by
 * ManageCatalogService; orders snapshot the resolved price at order
 * time (C3).
 */
class ExaminationPriceRecord extends Model
{
    /** @use HasFactory<ExaminationPriceRecordFactory> */
    use HasFactory;

    protected $fillable = [
        'examination_id',
        'unit_price',
        'effective_from',
        'effective_to',
        'recorded_by',
    ];

    protected static function newFactory(): ExaminationPriceRecordFactory
    {
        return ExaminationPriceRecordFactory::new();
    }

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
        ];
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class, 'examination_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
