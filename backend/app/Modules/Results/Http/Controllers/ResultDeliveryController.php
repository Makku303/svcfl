<?php

namespace App\Modules\Results\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultDeliveryAttempt;
use App\Modules\Results\Services\ManageResultDeliveryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ResultDeliveryController extends Controller
{
    public function __construct(
        protected ManageResultDeliveryService $delivery,
    ) {}

    public function index(Request $request, Result $result): JsonResponse
    {
        $this->authorizeRead($request);

        $attempts = $result->deliveryAttempts()
            ->orderBy('attempted_at')
            ->orderBy('attempt_number')
            ->get();

        return response()->json([
            'deliveries' => $attempts->map(fn (ResultDeliveryAttempt $attempt) => $this->serialize($attempt)),
        ]);
    }

    public function start(Request $request, Result $result): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['sometimes', 'string', 'min:1', 'max:100'],
            'recipient_identity_check_method' => ['sometimes', 'nullable', 'string', 'max:100'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'min:1', 'max:100'],
        ]);

        $attempt = $this->delivery->start(
            $request->user(),
            $result,
            $validated['channel'] ?? 'handover',
            $validated['recipient_identity_check_method'] ?? null,
            $validated['idempotency_key'] ?? null,
        );

        return response()->json([
            'delivery' => $this->serialize($attempt),
        ], 201);
    }

    public function outcome(Request $request, Result $result, ResultDeliveryAttempt $attempt): JsonResponse
    {
        if ($attempt->result_id !== $result->id) {
            abort(404);
        }

        $validated = $request->validate([
            'succeeded' => ['required', 'boolean'],
            'failure_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $updated = $this->delivery->recordOutcome(
            $request->user(),
            $attempt,
            (bool) $validated['succeeded'],
            $validated['failure_reason'] ?? null,
        );

        return response()->json([
            'delivery' => $this->serialize($updated),
        ]);
    }

    public function retry(Request $request, Result $result, ResultDeliveryAttempt $attempt): JsonResponse
    {
        if ($attempt->result_id !== $result->id) {
            abort(404);
        }

        $retry = $this->delivery->retry($request->user(), $attempt);

        return response()->json([
            'delivery' => $this->serialize($retry),
        ], 201);
    }

    protected function authorizeRead(Request $request): void
    {
        $actor = $request->user();
        if (! $actor->hasPermissionTo(PermissionName::DeliverResults)
            && ! $actor->hasPermissionTo(PermissionName::ReleaseResults)
            && ! $actor->hasPermissionTo(PermissionName::ViewAuditEvents)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    protected function serialize(ResultDeliveryAttempt $attempt): array
    {
        return [
            'id' => $attempt->id,
            'result_id' => $attempt->result_id,
            'result_release_id' => $attempt->result_release_id,
            'delivery_reference' => $attempt->delivery_reference,
            'attempt_reference' => $attempt->attempt_reference,
            'attempt_number' => $attempt->attempt_number,
            'channel' => $attempt->channel,
            'status' => $attempt->status->value,
            'actor_id' => $attempt->actor_id,
            'recipient_identity_check_method' => $attempt->recipient_identity_check_method,
            'attempted_at' => $attempt->attempted_at?->toISOString(),
            'completed_at' => $attempt->completed_at?->toISOString(),
            'next_retry_at' => $attempt->next_retry_at?->toISOString(),
            'failure_reason' => $attempt->failure_reason,
        ];
    }
}
