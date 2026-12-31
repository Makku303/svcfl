<?php

namespace App\Modules\Results\Models;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Results\Enums\DeliveryStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class ResultDeliveryAttempt extends Model
{
    protected $fillable = [
        'result_id',
        'result_release_id',
        'delivery_reference',
        'attempt_reference',
        'attempt_number',
        'channel',
        'status',
        'actor_id',
        'recipient_identity_check_method',
        'idempotency_key',
        'attempted_at',
        'completed_at',
        'next_retry_at',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => DeliveryStatus::class,
            'attempted_at' => 'datetime',
            'completed_at' => 'datetime',
            'next_retry_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (): never {
            throw new RuntimeException('Delivery attempts are append-only operational history.');
        });
    }

    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder
        {
            public function delete(): int
            {
                throw new RuntimeException('Delivery attempts are append-only operational history.');
            }
        };
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class, 'result_id');
    }

    public function release(): BelongsTo
    {
        return $this->belongsTo(ResultRelease::class, 'result_release_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
