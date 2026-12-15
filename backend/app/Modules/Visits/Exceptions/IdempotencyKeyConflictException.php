<?php

namespace App\Modules\Visits\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Explicit conflict for a reused check-in idempotency key (C1-T2).
 *
 * Thrown by ManageVisitWorkflowService::checkIn when the supplied
 * idempotency key already belongs to a check-in for a different
 * patient or a different actor. Renders as HTTP 409 so callers can
 * distinguish a conflict from validation (422) and authorization
 * (403) failures; the original visit is never overwritten.
 *
 * render() returns a JsonResponse carrying the 409 status because
 * Laravel wraps an array render result as HTTP 200
 * (Router::toResponse); status() mirrors the house
 * InvalidWorkflowTransitionException pattern for service-level
 * callers and tests.
 */
class IdempotencyKeyConflictException extends Exception
{
    public function __construct()
    {
        parent::__construct('This idempotency key was already used for a different check-in. Use a new idempotency key for a new check-in.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
        ], 409);
    }

    public function status(): int
    {
        return 409;
    }
}
