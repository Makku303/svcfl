<?php

namespace App\Modules\IdentityAccess\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Audit-event representation for the auditor read endpoint (B1-T3).
 *
 * Exposes attribution (actor, action, entity, subject, time) and the
 * privacy-conscious details payload. Never exposes credentials,
 * tokens, or password material — none is stored in audit rows.
 */
class AuditEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'actor_id' => $this->actor_id,
            'action' => $this->action->value,
            'entity_type' => $this->entity_type,
            'entity_id' => $this->entity_id,
            'subject_id' => $this->subject_id,
            'details' => $this->details,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
