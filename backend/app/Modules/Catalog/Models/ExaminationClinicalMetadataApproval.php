<?php

namespace App\Modules\Catalog\Models;

use App\Modules\IdentityAccess\Models\User;
use Database\Factories\ExaminationClinicalMetadataApprovalFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catalog (C2-T3, A1-D07): one append-only approval record for a
 * single gated clinical metadata field on an examination.
 *
 * The approval is bound to the exact approved value by value_hash
 * (sha256 of the trimmed value), so editing the field afterwards
 * invalidates the approval for the new value until it is approved
 * again. Records are never edited or deleted through the catalog
 * service — a re-approval is a new record, so the approval history
 * stays reproducible. The approver is the staff user who recorded
 * the approval under the enable_clinical_metadata permission;
 * approver_role_label captures the delegation under which they
 * acted (Laboratory Lead / Clinical Governance Lead / Medical
 * Director / Designated Product Owner).
 */
class ExaminationClinicalMetadataApproval extends Model
{
    /** @use HasFactory<ExaminationClinicalMetadataApprovalFactory> */
    use HasFactory;

    /**
     * The examination fields gated by C2-T3: those affecting
     * clinical interpretation/reporting. No other fields are gated.
     *
     * @var array<int, string>
     */
    public const GATED_FIELDS = [
        'specimen_type',
        'preparation_instructions',
        'reference_range',
        'critical_threshold',
    ];

    /**
     * The approver roles recognized by the C2-T3 enabler model
     * (A1-D07, owner-confirmed 2026-12-15): Laboratory Lead primary;
     * Clinical Governance Lead, Medical Director, and Designated
     * Product Owner (with documented clinical delegation) interim.
     * Approval records must use one of these labels exactly.
     *
     * @var array<int, string>
     */
    public const APPROVER_ROLE_LABELS = [
        'Laboratory Lead',
        'Clinical Governance Lead',
        'Medical Director',
        'Designated Product Owner',
    ];

    protected $fillable = [
        'examination_id',
        'field_name',
        'value_hash',
        'source',
        'approver_id',
        'approver_role_label',
        'effective_from',
        'effective_to',
    ];

    protected static function newFactory(): ExaminationClinicalMetadataApprovalFactory
    {
        return ExaminationClinicalMetadataApprovalFactory::new();
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'effective_to' => 'datetime',
        ];
    }

    /**
     * The sha256 binding an approval to one exact field value.
     * Values are trimmed before hashing so incidental surrounding
     * whitespace does not change the approved value's identity.
     */
    public static function hashValue(?string $value): string
    {
        return hash('sha256', trim((string) $value));
    }

    public function examination(): BelongsTo
    {
        return $this->belongsTo(Examination::class, 'examination_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /**
     * Whether this approval covers $at: effective_from at or before
     * $at and effective_to, when set, after $at.
     */
    public function covers(\DateTimeInterface $at): bool
    {
        if ($this->effective_from !== null && $this->effective_from > $at) {
            return false;
        }

        return $this->effective_to === null || $this->effective_to > $at;
    }
}
