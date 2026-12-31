<?php

namespace App\Modules\Catalog\Models;

use Database\Factories\ExaminationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catalog (B2-T1): individually saleable examination definition.
 *
 * reference_range and critical_threshold are nullable generic metadata
 * only — no clinical values are seeded or defaulted (A1-D07 gated;
 * C2/E1 store approved values later). unit_price is the current
 * catalog price cache; the effective-dated history lives in
 * examination_price_records (C2-T1) and orders snapshot the resolved
 * price at order time, so later edits never rewrite history.
 */
class Examination extends Model
{
    /** @use HasFactory<ExaminationFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'specimen_type',
        'preparation_instructions',
        'unit_price',
        'unit',
        'reference_range',
        'critical_threshold',
        'is_active',
    ];

    protected static function newFactory(): ExaminationFactory
    {
        return ExaminationFactory::new();
    }

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function packageItems(): HasMany
    {
        return $this->hasMany(PackageItem::class, 'examination_id');
    }

    public function priceRecords(): HasMany
    {
        return $this->hasMany(ExaminationPriceRecord::class, 'examination_id');
    }

    public function clinicalMetadataApprovals(): HasMany
    {
        return $this->hasMany(ExaminationClinicalMetadataApproval::class, 'examination_id');
    }

    /**
     * The approval covering $field's current value at $at (C2-T3,
     * A1-D07): an approval record for the field whose value_hash
     * matches the currently stored value and whose effective window
     * covers $at. Null when the value is unapproved, approved for a
     * different value, or outside every approval window.
     */
    public function approvedClinicalMetadataAt(string $field, \DateTimeInterface $at): ?ExaminationClinicalMetadataApproval
    {
        $value = $this->getAttribute($field);

        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $hash = ExaminationClinicalMetadataApproval::hashValue((string) $value);

        $approvals = $this->relationLoaded('clinicalMetadataApprovals')
            ? $this->clinicalMetadataApprovals
            : $this->clinicalMetadataApprovals()
                ->where('field_name', $field)
                ->where('value_hash', $hash)
                ->get();

        return $approvals
            ->where('field_name', $field)
            ->where('value_hash', $hash)
            ->filter(fn (ExaminationClinicalMetadataApproval $approval) => $approval->covers($at))
            ->sortByDesc('effective_from')
            ->first();
    }

    /**
     * Per-field approval status for the four gated clinical
     * metadata fields (C2-T3, A1-D07), evaluated at $at (default:
     * now):
     *
     * - not_recorded: no value stored for the field.
     * - pending_review: a value is stored but no approval record
     *   covers that exact value — the "grandfather but review"
     *   state for values entered before the gate existed. The
     *   value stays readable; it is never treated as approved.
     * - approved: a covering approval exists for the current value.
     * - approval_expired: an approval exists for the current value
     *   but none covers $at (expired, or not yet effective). The
     *   value stays readable.
     *
     * @return array<string, string>
     */
    public function clinicalMetadataStatus(?\DateTimeInterface $at = null): array
    {
        $at ??= now();

        $statuses = [];

        foreach (ExaminationClinicalMetadataApproval::GATED_FIELDS as $field) {
            $value = $this->getAttribute($field);

            if ($value === null || trim((string) $value) === '') {
                $statuses[$field] = 'not_recorded';

                continue;
            }

            if ($this->approvedClinicalMetadataAt($field, $at) !== null) {
                $statuses[$field] = 'approved';

                continue;
            }

            $hash = ExaminationClinicalMetadataApproval::hashValue((string) $value);

            $hasApprovalForValue = $this->relationLoaded('clinicalMetadataApprovals')
                ? $this->clinicalMetadataApprovals
                    ->where('field_name', $field)
                    ->where('value_hash', $hash)
                    ->isNotEmpty()
                : $this->clinicalMetadataApprovals()
                    ->where('field_name', $field)
                    ->where('value_hash', $hash)
                    ->exists();

            $statuses[$field] = $hasApprovalForValue ? 'approval_expired' : 'pending_review';
        }

        return $statuses;
    }

    /**
     * The price applicable at $at (C2-T1): the latest price record
     * whose effective_from is at or before $at and whose
     * effective_to, when set, is after $at. Falls back to the
     * current-price cache when no record covers $at (e.g.
     * legacy-imported rows with no price history).
     */
    public function priceAt(\DateTimeInterface $at): string
    {
        $record = $this->priceRecords()
            ->where('effective_from', '<=', $at)
            ->where(fn ($query) => $query
                ->whereNull('effective_to')
                ->orWhere('effective_to', '>', $at))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        return $record !== null ? (string) $record->unit_price : (string) $this->unit_price;
    }

    /**
     * Whether this examination can be newly ordered at $at (C2-T1):
     * active, and a covering price record exists when price history
     * has been recorded. Examinations without any price records
     * (legacy imports) fall back to the current-price cache.
     */
    public function isOrderableAt(\DateTimeInterface $at): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if (! $this->relationLoaded('priceRecords') && ! $this->priceRecords()->exists()) {
            return true;
        }

        return $this->priceRecords()
            ->where('effective_from', '<=', $at)
            ->where(fn ($query) => $query
                ->whereNull('effective_to')
                ->orWhere('effective_to', '>', $at))
            ->exists();
    }
}
