<?php

namespace App\Modules\Specimens\Models;

use App\Modules\IdentityAccess\Models\User;
use Database\Factories\SpecimenEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Specimens (B2-T1): append-only specimen history.
 *
 * Mirrors the AuditEvent precedent: no updated_at column, and updates
 * or deletes throw, so collection/receipt/rejection history cannot be
 * silently altered. event_type is a provisional free string
 * (collected/received/rejected/recollection_required/routed); final
 * values are B2-T2/D1-D3.
 */
class SpecimenEvent extends Model
{
    /** @use HasFactory<SpecimenEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'specimen_id',
        'event_type',
        'actor_id',
        'occurred_at',
        'details',
    ];

    protected static function newFactory(): SpecimenEventFactory
    {
        return SpecimenEventFactory::new();
    }

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Specimen events are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Specimen events are append-only and cannot be deleted.');
        });
    }

    public function specimen(): BelongsTo
    {
        return $this->belongsTo(Specimen::class, 'specimen_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
