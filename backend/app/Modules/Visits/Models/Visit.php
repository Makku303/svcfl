<?php

namespace App\Modules\Visits\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Enums\VisitStatus;
use Database\Factories\VisitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Visits (B2-T1): one walk-in encounter.
 *
 * visit_number is unique (A1-D02 YYYYMMDD-####; generation is C1).
 * status is a VisitStatus enum (B2-T2, A1-D03); transitions are enforced
 * by ManageVisitWorkflowService, never by direct status edits.
 */
class Visit extends Model
{
    /** @use HasFactory<VisitFactory> */
    use HasFactory;

    protected $fillable = [
        'patient_id',
        'visit_number',
        'idempotency_key',
        'checked_in_at',
        'registered_by',
        'status',
        'completed_at',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected static function newFactory(): VisitFactory
    {
        return VisitFactory::new();
    }

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'status' => VisitStatus::class,
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    /**
     * Append-only status timeline (C1-T2), oldest first.
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(VisitStatusHistory::class, 'visit_id')
            ->orderBy('occurred_at')
            ->orderBy('id');
    }
}
