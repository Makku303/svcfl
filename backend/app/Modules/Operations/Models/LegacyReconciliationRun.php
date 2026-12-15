<?php

namespace App\Modules\Operations\Models;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Operations (B3-T3): one legacy:reconcile execution.
 *
 * Written for every run, including dry runs, so reconciliation
 * attempts are attributable. The report JSON carries per-source
 * source/target counts, differences, exception references, and
 * duplicate-candidate groups — counts and operational identifiers
 * only, never patient demographics or clinical values. Verdict and
 * sign-off vocabulary is owned by ReconcileLegacyImportService.
 */
class LegacyReconciliationRun extends Model
{
    protected $fillable = [
        'actor_id',
        'dry_run',
        'status',
        'verdict',
        'source_diagnostics_count',
        'target_diagnostics_count',
        'source_packages_count',
        'target_packages_count',
        'source_examinations_count',
        'target_examinations_count',
        'legacy_users_count',
        'legacy_results_count',
        'exception_count',
        'duplicate_candidate_groups',
        'report',
        'signed_off_by',
        'signed_off_at',
        'second_signed_off_by',
        'second_signed_off_at',
        'sign_off_notes',
        'started_at',
        'finished_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'report' => 'array',
            'signed_off_at' => 'datetime',
            'second_signed_off_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function signedOffBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_off_by');
    }

    public function secondSignedOffBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'second_signed_off_by');
    }

    /**
     * Whether dual sign-off is complete (2026-12-15 standard):
     * two distinct accountable staff members have signed off.
     */
    public function hasDualSignOff(): bool
    {
        return $this->signed_off_by !== null
            && $this->second_signed_off_by !== null
            && (int) $this->signed_off_by !== (int) $this->second_signed_off_by;
    }
}
