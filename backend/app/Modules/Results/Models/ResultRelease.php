<?php

namespace App\Modules\Results\Models;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * Immutable release record and report base for one result revision.
 */
class ResultRelease extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'result_id',
        'release_number',
        'release_reference',
        'released_by',
        'released_at',
        'report_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
            'report_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Result releases are immutable and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Result releases are immutable and cannot be deleted.');
        });
    }

    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder
        {
            public function update(array $values): int
            {
                throw new RuntimeException('Result releases are immutable and cannot be updated.');
            }

            public function delete(): int
            {
                throw new RuntimeException('Result releases are immutable and cannot be deleted.');
            }
        };
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class, 'result_id');
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function deliveryAttempts(): HasMany
    {
        return $this->hasMany(ResultDeliveryAttempt::class, 'result_release_id');
    }
}
