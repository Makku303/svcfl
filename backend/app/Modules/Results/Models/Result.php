<?php

namespace App\Modules\Results\Models;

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
}
