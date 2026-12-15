<?php

namespace App\Modules\Catalog\Models;

use App\Modules\IdentityAccess\Models\User;
use Database\Factories\PackagePriceRecordFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catalog (C2-T1): one effective-dated price for a package.
 *
 * Append-only price history, mirroring ExaminationPriceRecord: the
 * price applicable at a given time is the latest record whose
 * effective_from is at or before that time (and whose effective_to,
 * when set, is after it). packages.unit_price is the current-price
 * cache kept in sync by ManageCatalogService; orders snapshot the
 * resolved price at order time (C3).
 */
class PackagePriceRecord extends Model
{
    /** @use HasFactory<PackagePriceRecordFactory> */
    use HasFactory;

    protected $fillable = [
        'package_id',
        'unit_price',
        'effective_from',
        'effective_to',
        'recorded_by',
    ];

    protected static function newFactory(): PackagePriceRecordFactory
    {
        return PackagePriceRecordFactory::new();
    }

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
        ];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
