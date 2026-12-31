<?php

namespace App\Modules\Results\Models;

use App\Modules\Catalog\Models\Examination;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Results\Enums\ResultStatus;
use Database\Factories\ResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Results (B2-T1): one result per ordered examination.
 *
 * unique(ordered_examination_id) enforces "one test result per
 * ordered test" (ARCHITECTURE section 6); corrections to released
 * results are amendments in result_revisions, never a second row.
 * value is text (no one-column-per-analyte table). flag carries no
 * invented thresholds (A1-D07/D08 gated). status is a ResultStatus
 * enum (B2-T2, A1-D03); transitions are enforced by
 * ManageResultWorkflowService. entry_source is a free string
 * (manual/instrument). Self-authorization prohibition (A1-D06) is a
 * B2-T2/E* service+policy rule, not a schema constraint.
 */
class Result extends Model
{
    /** @use HasFactory<ResultFactory> */
    use HasFactory;

    protected $fillable = [
        'ordered_examination_id',
        'value',
        'unit',
        'reference_range_snapshot',
        'critical_threshold_snapshot',
        'specimen_type_snapshot',
        'preparation_instructions_snapshot',
        'clinical_metadata_snapshot',
        'metadata_snapshot_at',
        'metadata_missing',
        'validation_status',
        'validation_flags',
        'flag',
        'status',
        'entry_source',
        'entered_by',
        'entered_at',
        'authorized_by',
        'authorized_at',
        'reviewed_at',
        'released_at',
        'amended_at',
    ];

    protected static function newFactory(): ResultFactory
    {
        return ResultFactory::new();
    }

    protected function casts(): array
    {
        return [
            'entered_at' => 'datetime',
            'metadata_snapshot_at' => 'datetime',
            'metadata_missing' => 'boolean',
            'pre_contract_release' => 'boolean',
            'clinical_metadata_snapshot' => 'array',
            'validation_flags' => 'array',
            'authorized_at' => 'datetime',
            'status' => ResultStatus::class,
            'reviewed_at' => 'datetime',
            'released_at' => 'datetime',
            'amended_at' => 'datetime',
        ];
    }

    public function orderedExamination(): BelongsTo
    {
        return $this->belongsTo(OrderedExamination::class, 'ordered_examination_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ResultReview::class, 'result_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(ResultRevision::class, 'result_id');
    }

    public function releases(): HasMany
    {
        return $this->hasMany(ResultRelease::class, 'result_id');
    }

    public function deliveryAttempts(): HasMany
    {
        return $this->hasMany(ResultDeliveryAttempt::class, 'result_id');
    }

    /**
     * Snapshot only metadata values that are currently approved for
     * the supplied examination at the supplied entry time. This mutates
     * the model in memory; the caller persists it with the result entry
     * in the same transaction. Pending-review or expired values are never
     * copied from the mutable catalog.
     */
    public function snapshotApprovedClinicalMetadata(Examination $examination, \DateTimeInterface $at): self
    {
        $snapshot = [];

        foreach ([
            'specimen_type',
            'preparation_instructions',
            'reference_range',
            'critical_threshold',
        ] as $field) {
            $approval = $examination->approvedClinicalMetadataAt($field, $at);

            if ($approval === null) {
                continue;
            }

            $snapshot[$field] = [
                'value' => (string) $examination->getAttribute($field),
                'source' => $approval->source,
                'approver_id' => $approval->approver_id,
                'approver_role_label' => $approval->approver_role_label,
                'effective_from' => $approval->effective_from?->toIso8601String(),
                'effective_to' => $approval->effective_to?->toIso8601String(),
            ];
        }

        $this->forceFill([
            'clinical_metadata_snapshot' => $snapshot,
            'reference_range_snapshot' => $snapshot['reference_range']['value'] ?? null,
            'critical_threshold_snapshot' => $snapshot['critical_threshold']['value'] ?? null,
            'specimen_type_snapshot' => $snapshot['specimen_type']['value'] ?? null,
            'preparation_instructions_snapshot' => $snapshot['preparation_instructions']['value'] ?? null,
            'metadata_snapshot_at' => $at,
            'metadata_missing' => $snapshot === [],
        ]);

        return $this;
    }

    public function isCompleteAndValidForRelease(): bool
    {
        return trim((string) $this->value) !== ''
            && $this->validation_status === 'valid'
            && ! $this->metadata_missing
            && ! $this->pre_contract_release;
    }
}
