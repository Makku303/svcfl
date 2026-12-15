<?php

namespace App\Modules\Catalog\Models;

use Database\Factories\PackageItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catalog (B2-T1): one component examination of a package.
 *
 * unique(package_id, examination_id) prevents listing the same
 * component twice in one package. Both keys restrict deletion.
 * package_version_id (C2-T1) ties the component to the composition
 * version it belongs to; NULL keeps the legacy unversioned
 * composition working unchanged.
 */
class PackageItem extends Model
{
    /** @use HasFactory<PackageItemFactory> */
    use HasFactory;

    protected $fillable = [
        'package_id',
        'package_version_id',
        'examination_id',
        'quantity',
    ];

    protected static function newFactory(): PackageItemFactory
    {
        return PackageItemFactory::new();
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
        ];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class, 'examination_id');
    }

    public function packageVersion(): BelongsTo
    {
        return $this->belongsTo(PackageVersion::class, 'package_version_id');
    }
}
