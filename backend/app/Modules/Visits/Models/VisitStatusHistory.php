<?php

namespace App\Modules\Visits\Models;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Visits (C1-T2): append-only visit status history.
 *
 * Mirrors the SpecimenEvent precedent: no updated_at column, and
 * updates or deletes throw, so the encounter timeline (check-in and
 * every later transition) cannot be silently altered. status is a
 * VisitStatus value; details carries only operational identifiers
 * (visit_number, patient_id, previous/new status, cancellation
 * reason) — never patient demographics.
 */
class VisitStatusHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'visit_id',
        'status',
        'actor_id',
        'occurred_at',
        'details',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Visit status history is append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Visit status history is append-only and cannot be deleted.');
        });
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
