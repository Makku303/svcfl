<?php

namespace App\Modules\IdentityAccess\Models;

use App\Modules\IdentityAccess\Enums\AuditAction;
use Database\Factories\AuditEventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RuntimeException;

/**
 * Append-only audit record (B1-T3 identity/access; B3-T1 workflow changes).
 *
 * Immutability is enforced at the model boundary: updates and deletes
 * throw, so no application code path can silently alter history. The
 * table has no updated_at column. Database-level privileges for the
 * application role are a deployment control (see the B1-T3 document);
 * this model guard is the application-level enforcement.
 *
 * Details payloads are privacy-conscious by construction: writers
 * record only non-sensitive before/after state (statuses, operational
 * identifiers, amounts, and staff-supplied reasons). Passwords, hashes,
 * tokens, reset links, patient demographics, and clinical result
 * values are never written here; RecordAuditEventService rejects
 * credential-shaped detail keys outright.
 */
class AuditEvent extends Model
{
    /** @use HasFactory<AuditEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'actor_id',
        'action',
        'entity_type',
        'entity_id',
        'subject_id',
        'details',
        'ip_address',
    ];

    protected static function newFactory(): AuditEventFactory
    {
        return AuditEventFactory::new();
    }

    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Audit events are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Audit events are append-only and cannot be deleted.');
        });
    }

    /**
     * Mass updates bypass model events, so block them at the query
     * builder boundary as well: AuditEvent::query()->update(...) and
     * ->delete() must fail loudly instead of silently rewriting history.
     * Reads and inserts are unaffected.
     */
    public function newEloquentBuilder($query): Builder
    {
        return new class($query) extends Builder
        {
            public function update(array $values): int
            {
                throw new RuntimeException('Audit events are append-only and cannot be updated.');
            }

            public function delete(): int
            {
                throw new RuntimeException('Audit events are append-only and cannot be deleted.');
            }
        };
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id');
    }

    public function entity(): MorphTo
    {
        return $this->morphTo();
    }
}
