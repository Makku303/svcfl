<?php

namespace App\Modules\Catalog\Models;

use Database\Factories\ExaminationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catalog (B2-T1): individually saleable examination definition.
 *
 * reference_range and critical_threshold are nullable generic metadata
 * only — no clinical values are seeded or defaulted (A1-D07 gated;
 * C2/E1 store approved values later). unit_price is the current
 * catalog price; orders snapshot it at order time.
 */
class Examination extends Model
{
    /** @use HasFactory<ExaminationFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'specimen_type',
        'preparation_instructions',
        'unit_price',
        'unit',
        'reference_range',
        'critical_threshold',
        'is_active',
    ];

    protected static function newFactory(): ExaminationFactory
    {
        return ExaminationFactory::new();
    }

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function packageItems(): HasMany
    {
        return $this->hasMany(PackageItem::class, 'examination_id');
    }
}
