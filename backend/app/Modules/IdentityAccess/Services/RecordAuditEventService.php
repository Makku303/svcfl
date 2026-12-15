<?php

namespace App\Modules\IdentityAccess\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Append-only audit-event recorder (B3-T1).
 *
 * The single write path for audit_events, shared by the identity/access
 * listener (B1-T3) and the workflow services (B3-T1). Callers invoke
 * record() inside the transaction that performs the audited change, so
 * a failed audit write rolls the change back instead of leaving an
 * unattributed committed change, and a rolled-back transaction never
 * leaves a completed-change audit row behind.
 *
 * Payloads are privacy-conscious by construction: details may carry
 * only non-sensitive state (statuses, operational identifiers, amounts,
 * and staff-supplied reasons). Credential-shaped keys are rejected
 * outright so a future caller cannot accidentally persist secrets.
 * Patient demographics and clinical result values are never recorded;
 * callers reference records by stable identifiers instead.
 */
class RecordAuditEventService
{
    /**
     * Detail keys that must never be persisted in an audit payload.
     *
     * @var array<int, string>
     */
    protected const FORBIDDEN_DETAIL_KEYS = [
        'password',
        'password_hash',
        'token',
        'remember_token',
        'access_token',
        'secret',
        'authorization',
    ];

    /**
     * @param  array<string, mixed>|null  $details
     */
    public function record(
        ?User $actor,
        AuditAction $action,
        Model $entity,
        ?array $details = null,
        ?User $subject = null,
    ): AuditEvent {
        $this->guardDetails($details);

        return AuditEvent::query()->create([
            'actor_id' => $actor?->id,
            'action' => $action,
            'entity_type' => $entity::class,
            'entity_id' => $entity->getKey(),
            'subject_id' => $subject?->id,
            'details' => $details,
            'ip_address' => $this->requestIp(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    protected function guardDetails(?array $details): void
    {
        if ($details === null) {
            return;
        }

        $forbidden = array_intersect(
            self::FORBIDDEN_DETAIL_KEYS,
            array_keys($details),
        );

        if ($forbidden !== []) {
            throw new InvalidArgumentException(
                'Audit details must not contain credential-shaped keys: '.implode(', ', $forbidden).'.'
            );
        }
    }

    protected function requestIp(): ?string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        return request()->ip();
    }
}
