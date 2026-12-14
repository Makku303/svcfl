<?php

namespace App\Modules\Visits\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\PatientRegistry\Models\Patient;
use Database\Factories\VisitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Visits (B2-T1): one walk-in encounter.
 *
 * visit_number is unique (A1-D02 YYYYMMDD-####; generation is C1).
 * status is a plain string with provisional baseline values
 * (checked_in, ...); the final state machine is B2-T2 (A1-D03).
 */
class Visit extends Model
{
    /** @use HasFactory<VisitFactory> */
    use HasFactory;

    protected $fillable = [
        'patient_id',
        'visit_number',
        'checked_in_at',
        'registered_by',
        'status',
    ];

    protected static function newFactory(): VisitFactory
    {
        return VisitFactory::new();
    }

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'visit_id');
    }
}
