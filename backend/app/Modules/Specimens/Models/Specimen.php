<?php

namespace App\Modules\Specimens\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Specimens\Enums\SpecimenRejectionReason;
use App\Modules\Specimens\Enums\SpecimenStatus;
use Database\Factories\SpecimenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Specimens (B2-T1): accessioned specimen attached to a work item.
 *
 * ordered_examination_id is the single traceability link; the chain
 * specimen -> work item -> order -> visit -> patient is always
 * derivable. accession_number and barcode_identifier are unique;
 * the barcode is opaque and encodes no demographics (A1-D05).
 * replaces_specimen_id links a recollection to the rejected or
 * replaced specimen (A1-D05). Rejection reasons use the approved
 * coded list; only "other" carries free-text detail. Status transitions
 * are enforced by ManageSpecimenWorkflowService, never direct edits.
 */
class Specimen extends Model
{
    /** @use HasFactory<SpecimenFactory> */
    use HasFactory;

    protected $fillable = [
        'ordered_examination_id',
        'accession_number',
        'barcode_identifier',
        'specimen_type',
        'status',
        'collected_by',
        'collected_at',
        'received_by',
        'received_at',
        'rejected_at',
        'recollection_required_at',
        'replaces_specimen_id',
        'rejection_reason_code',
        'rejection_reason_detail',
    ];

    protected static function newFactory(): SpecimenFactory
    {
        return SpecimenFactory::new();
    }

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime',
            'received_at' => 'datetime',
            'status' => SpecimenStatus::class,
            'rejection_reason_code' => SpecimenRejectionReason::class,
            'rejected_at' => 'datetime',
            'recollection_required_at' => 'datetime',
        ];
    }

    public function orderedExamination(): BelongsTo
    {
        return $this->belongsTo(OrderedExamination::class, 'ordered_examination_id');
    }

    public function collectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function replacesSpecimen(): BelongsTo
    {
        return $this->belongsTo(Specimen::class, 'replaces_specimen_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SpecimenEvent::class, 'specimen_id');
    }

    public function replacements(): HasMany
    {
        return $this->hasMany(Specimen::class, 'replaces_specimen_id');
    }
}
