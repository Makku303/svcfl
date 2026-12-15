<?php

namespace App\Modules\IdentityAccess\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Http\Resources\AuditEventResource;
use App\Modules\IdentityAccess\Models\AuditEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Read-only audit-event endpoint (B1-T3; entity filters added in B3-T1).
 *
 * Gated server-side by the view_audit_events permission (auditor role
 * per the B1-T1 matrix). There is deliberately no create/update/delete
 * surface: audit rows are written only by RecordAuditEventService
 * (via the identity/access listener and the workflow services) and
 * are append-only.
 */
class AuditEventController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->user()->can(PermissionName::ViewAuditEvents->value)
            || abort(403);

        $validated = $request->validate([
            'action' => ['sometimes', Rule::enum(AuditAction::class)],
            'actor_id' => ['sometimes', 'integer'],
            'subject_id' => ['sometimes', 'integer'],
            'entity_type' => ['sometimes', 'string', 'max:255'],
            'entity_id' => ['sometimes', 'integer'],
        ]);

        $events = AuditEvent::query()
            ->when(isset($validated['action']), fn ($query) => $query->where('action', $validated['action']))
            ->when(isset($validated['actor_id']), fn ($query) => $query->where('actor_id', $validated['actor_id']))
            ->when(isset($validated['subject_id']), fn ($query) => $query->where('subject_id', $validated['subject_id']))
            ->when(isset($validated['entity_type']), fn ($query) => $query->where('entity_type', $validated['entity_type']))
            ->when(isset($validated['entity_id']), fn ($query) => $query->where('entity_id', $validated['entity_id']))
            ->latest('id')
            ->paginate(50);

        return AuditEventResource::collection($events);
    }
}
