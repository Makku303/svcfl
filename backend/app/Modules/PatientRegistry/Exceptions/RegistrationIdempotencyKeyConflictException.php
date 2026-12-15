<?php

namespace App\Modules\PatientRegistry\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Explicit conflict for a reused registration idempotency key.
 *
 * Thrown by ManagePatientRegistryService::register when the supplied
 * key already belongs to a registration by a different actor (or the
 * payload differs). Renders as HTTP 409 so callers can distinguish a
 * conflict from validation (422) and authorization (403) failures;
 * the original patient is never overwritten. Mirrors the Visits
 * IdempotencyKeyConflictException pattern (C1-T2).
 */
class RegistrationIdempotencyKeyConflictException extends Exception
{
    public function __construct()
    {
        parent::__construct('This idempotency key was already used for a different registration. Use a new idempotency key for a new registration.');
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
