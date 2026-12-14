<?php

namespace App\Modules\PatientRegistry\Models;

use App\Modules\Visits\Models\Visit;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PatientRegistry (B2-T1): patient demographics.
 *
 * The bigint id is the stable internal identifier (A1-D01). Name, date
 * of birth, and contact details support the approved exact name + DOB
 * candidate search; they are deliberately not unique — possible
 * duplicates are reviewed by staff and never auto-merged (A1-D01).
 * first_name/last_name are structured parts (not a single full_name)
 * so candidate matching can use them independently.
 */
class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use HasFactory;

    protected $fillable = [
        'first_name',
        'last_name',
        'date_of_birth',
        'sex',
        'contact_phone',
        'email',
        'address',
    ];

    protected static function newFactory(): PatientFactory
    {
        return PatientFactory::new();
    }

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
        ];
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'patient_id');
    }
}
