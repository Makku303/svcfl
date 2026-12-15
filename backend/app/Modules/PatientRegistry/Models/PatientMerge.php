<?php

namespace App\Modules\PatientRegistry\Models;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * PatientRegistry (C1-T1, A1-D01): one authorized duplicate merge.
 *
 * Append-only history: a merge row is never updated or deleted by
 * application code, mirroring the audit_events guard. The source
 * patient row is preserved (see Patient::$mergedInto) — this record
 * is the durable evidence of who merged which duplicate into which
 * surviving patient, when, and why.
 */
class PatientMerge extends Model
{
    protected $fillable = [
        'source_patient_id',
        'target_patient_id',
        'merged_by',
        'reason',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Patient merge history is append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Patient merge history is append-only and cannot be deleted.');
        });
    }

    public function sourcePatient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'source_patient_id');
    }

    public function targetPatient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'target_patient_id');
    }

    public function mergedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merged_by');
    }
}
