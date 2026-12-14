<?php

namespace App\Modules\Results\Models;

use App\Modules\IdentityAccess\Models\User;
use Database\Factories\ResultRevisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Results (B2-T1): append-only amendment history.
 *
 * Mirrors the AuditEvent precedent: no updated_at column, and updates
 * or deletes throw. Released results are immutable; corrections
 * create a revision row with prior/replacement values and a required
 * reason (A1-D03/D06).
 */
class ResultRevision extends Model
{
    /** @use HasFactory<ResultRevisionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'result_id',
        'prior_value',
        'replacement_value',
        'reason',
        'revised_by',
        'revised_at',
    ];

    protected static function newFactory(): ResultRevisionFactory
    {
        return ResultRevisionFactory::new();
    }

    protected function casts(): array
    {
        return [
            'revised_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Result revisions are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Result revisions are append-only and cannot be deleted.');
        });
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class, 'result_id');
    }

    public function revisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revised_by');
    }
}
