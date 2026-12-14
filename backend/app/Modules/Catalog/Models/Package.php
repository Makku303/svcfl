<?php

namespace App\Modules\Catalog\Models;

use Database\Factories\PackageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catalog (B2-T1): saleable examination bundle.
 *
 * effective_from/effective_to support versioning (full versioning is
 * C2). A package is not itself a result or specimen; orders resolve
 * it into examination work items (ARCHITECTURE section 6).
 */
class Package extends Model
{
    /** @use HasFactory<PackageFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'unit_price',
        'is_active',
        'effective_from',
        'effective_to',
    ];

    protected static function newFactory(): PackageFactory
    {
        return PackageFactory::new();
    }

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'is_active' => 'boolean',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
        ];
    }

    public function packageItems(): HasMany
    {
        return $this->hasMany(PackageItem::class, 'package_id');
    }
}
