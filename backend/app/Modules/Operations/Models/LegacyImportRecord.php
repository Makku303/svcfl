<?php

namespace App\Modules\Operations\Models;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Orders\Models\Order;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Models\Visit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Operations (B3-T2): per-source-record import outcome.
 *
 * One row per (source_table, source_key); the unique constraint makes
 * reruns idempotent (A1-D13). Nullable FKs reference the target records
 * created from this source row. `exceptions` is a JSON list of
 * {code, message, field} entries; `source_snapshot` preserves the raw
 * legacy row, including fields with no target column (age,
 * reqphysician), for B3-T3 reconciliation. Status vocabulary
 * (pending/imported/imported_with_exceptions/failed) is owned by
 * ImportLegacyRecordsService.
 */
class LegacyImportRecord extends Model
{
    protected $fillable = [
        'source_table',
        'source_key',
        'source_id',
        'status',
        'patient_id',
        'visit_id',
        'order_id',
        'examination_id',
        'package_id',
        'import_run_id',
        'exceptions',
        'source_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'exceptions' => 'array',
            'source_snapshot' => 'array',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'patient_id');
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class, 'visit_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class, 'examination_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    public function importRun(): BelongsTo
    {
        return $this->belongsTo(LegacyImportRun::class, 'import_run_id');
    }
}
