<?php

namespace App\Modules\Catalog\Models;

use Database\Factories\PackageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catalog (B2-T1): saleable examination bundle.
 *
 * effective_from/effective_to are the package-level saleable window.
 * Composition versioning (package_versions, C2-T1) and the
 * effective-dated price history (package_price_records) sit inside
 * that window; unit_price is the current-price cache. A package is
 * not itself a result or specimen; orders resolve it into
 * examination work items (ARCHITECTURE section 6).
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

    public function versions(): HasMany
    {
        return $this->hasMany(PackageVersion::class, 'package_id');
    }

    public function priceRecords(): HasMany
    {
        return $this->hasMany(PackagePriceRecord::class, 'package_id');
    }

    /**
     * The price applicable at $at (C2-T1): the latest price record
     * whose effective_from is at or before $at and whose
     * effective_to, when set, is after $at. Falls back to the
     * current-price cache when no record covers $at (e.g.
     * legacy-imported rows with no price history).
     */
    public function priceAt(\DateTimeInterface $at): string
    {
        $record = $this->priceRecords()
            ->where('effective_from', '<=', $at)
            ->where(fn ($query) => $query
                ->whereNull('effective_to')
                ->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        return $record !== null ? (string) $record->unit_price : (string) $this->unit_price;
    }

    /**
     * Whether the package-level saleable window covers $at. A NULL
     * bound is open-ended on that side.
     */
    public function isWithinSaleableWindowAt(\DateTimeInterface $at): bool
    {
        if ($this->effective_from !== null && $at < $this->effective_from) {
            return false;
        }

        if ($this->effective_to !== null && $at >= $this->effective_to) {
            return false;
        }

        return true;
    }

    /**
     * The composition version effective at $at (C2-T1): the latest
     * version whose window covers $at. Returns null when the package
     * has no versions (legacy unversioned composition) or no version
     * covers $at.
     */
    public function currentVersionAt(\DateTimeInterface $at): ?PackageVersion
    {
        return $this->versions()
            ->where(fn ($query) => $query
                ->whereNull('effective_from')
                ->orWhere('effective_from', '<=', $at))
            ->where(fn ($query) => $query
                ->whereNull('effective_to')
                ->orWhere('effective_to', '>', $at))
            ->orderByDesc('version_number')
            ->first();
    }

    /**
     * Whether this package can be newly ordered at $at (C2-T1):
     * active, inside its saleable window, a covering price record
     * exists when price history has been recorded, and — when
     * versions exist — a version covers $at with at least one
     * component. Unversioned legacy packages fall back to their
     * package_items composition.
     */
    public function isOrderableAt(\DateTimeInterface $at): bool
    {
        if (! $this->is_active || ! $this->isWithinSaleableWindowAt($at)) {
            return false;
        }

        if ($this->priceRecords()->exists()
            && ! $this->priceRecords()
                ->where('effective_from', '<=', $at)
                ->where(fn ($query) => $query
                    ->whereNull('effective_to')
                    ->orWhere('effective_to', '>', $at))
                ->exists()) {
            return false;
        }

        if ($this->versions()->exists()) {
            $version = $this->currentVersionAt($at);

            return $version !== null && $version->packageItems()->exists();
        }

        return $this->packageItems()->exists();
    }
}
