<?php

namespace App\Modules\Results\Models;

use App\Modules\IdentityAccess\Models\User;
use Database\Factories\ResultReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Results (B2-T1): append-only review/authorization history.
 *
 * Mirrors the AuditEvent precedent: no updated_at column, and updates
 * or deletes throw, preserving review history (A1-D06/E2-T1).
 * Decisions are append-only and preserve reviewer, decision, reason,
 * and timestamp attribution.
 */
class ResultReview extends Model
{
    /** @use HasFactory<ResultReviewFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'result_id',
        'reviewer_id',
        'decision',
        'reason',
        'reviewed_at',
    ];

    protected static function newFactory(): ResultReviewFactory
    {
        return ResultReviewFactory::new();
    }

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Result reviews are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Result reviews are append-only and cannot be deleted.');
        });
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class, 'result_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
