<?php

namespace App\Modules\PatientRegistry\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Visits\Models\Visit;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        'registration_idempotency_key',
        'registered_by',
        'merged_into_patient_id',
        'merged_at',
    ];

    protected static function newFactory(): PatientFactory
    {
        return PatientFactory::new();
    }

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'merged_at' => 'datetime',
        ];
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'patient_id');
    }

    /**
     * Staff member who registered this record (registration
     * idempotency, 2026-12-15 standard). Null for factory-created
     * and legacy-imported patients.
     */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    /**
     * Surviving patient this duplicate was merged into (C1-T1, A1-D01).
     * Null while the record is active. The source row and its visits
     * are preserved; this pointer is the resolution path.
     */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'merged_into_patient_id');
    }

    public function mergesAsSource(): HasMany
    {
        return $this->hasMany(PatientMerge::class, 'source_patient_id');
    }

    public function mergesAsTarget(): HasMany
    {
        return $this->hasMany(PatientMerge::class, 'target_patient_id');
    }

    public function isMerged(): bool
    {
        return $this->merged_into_patient_id !== null;
    }
}
