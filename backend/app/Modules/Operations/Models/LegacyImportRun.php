<?php

namespace App\Modules\Operations\Models;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Operations (B3-T2): one legacy:import execution.
 *
 * Written for every run, including dry runs, so import attempts are
 * attributable. Counts are per-source read/imported/skipped/exceptions
 * plus the legacy users/results inventory counts (reported, never
 * imported — see docs/B3-T2-LEGACY-RECORD-MAPPING-AND-IMPORT.md).
 * Status vocabulary (running/completed/failed) is owned by
 * ImportLegacyRecordsService.
 */
class LegacyImportRun extends Model
{
    protected $fillable = [
        'actor_id',
        'dry_run',
        'status',
        'packages_read',
        'packages_imported',
        'packages_skipped',
        'packages_exceptions',
        'examinations_read',
        'examinations_imported',
        'examinations_skipped',
        'examinations_exceptions',
        'diagnostics_read',
        'diagnostics_imported',
        'diagnostics_skipped',
        'diagnostics_exceptions',
        'legacy_users_count',
        'legacy_results_count',
        'started_at',
        'finished_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(LegacyImportRecord::class, 'import_run_id');
    }
}
