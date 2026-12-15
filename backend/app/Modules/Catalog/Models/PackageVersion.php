<?php

namespace App\Modules\Catalog\Models;

use App\Modules\IdentityAccess\Models\User;
use Database\Factories\PackageVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catalog (C2-T1): one versioned composition of a package.
 *
 * A version carries the package_items rows that belong to it
 * (package_items.package_version_id) and an effective window that
 * must sit inside the package's own saleable window. Orders record
 * the version they resolved (C3), so later composition edits create
 * a new version instead of rewriting what a historical order
 * contained. Legacy package_items rows keep a NULL version and
 * belong to the package's unversioned composition.
 */
class PackageVersion extends Model
{
    /** @use HasFactory<PackageVersionFactory> */
    use HasFactory;

    protected $fillable = [
        'package_id',
        'version_number',
        'effective_from',
        'effective_to',
        'created_by',
    ];

    protected static function newFactory(): PackageVersionFactory
    {
        return PackageVersionFactory::new();
    }

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
        ];
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function packageItems(): HasMany
    {
        return $this->hasMany(PackageItem::class, 'package_version_id');
    }

    /**
     * Whether this version's effective window covers $at. A NULL
     * bound is open-ended on that side.
     */
    public function isEffectiveAt(\DateTimeInterface $at): bool
    {
        if ($this->effective_from !== null && $at < $this->effective_from) {
            return false;
        }

        if ($this->effective_to !== null && $at >= $this->effective_to) {
            return false;
        }

        return true;
    }
}
