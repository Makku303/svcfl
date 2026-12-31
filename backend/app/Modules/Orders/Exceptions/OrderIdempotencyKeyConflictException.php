<?php

namespace App\Modules\Orders\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Explicit conflict for an order idempotency key reused with a
 * different actor or submission payload.
 */
class OrderIdempotencyKeyConflictException extends Exception
{
    public function __construct()
    {
        parent::__construct('This idempotency key was already used for a different order submission. Use a new idempotency key for a new order.');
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
