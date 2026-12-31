<?php

namespace App\Modules\Shared\Exceptions;

use BackedEnum;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Explicit conflict for a disallowed workflow transition (B2-T2, A1-D03).
 *
 * Thrown by the workflow services whenever the requested transition is
 * not an allowed edge of the owning state machine, or a precondition
 * (such as a required reason) is unmet. Renders as HTTP 409 so callers
 * can distinguish a conflict from validation (422) and authorization
 * (403) failures; a failed transition is never reported as success.
 */
class InvalidWorkflowTransitionException extends Exception
{
    /**
     * @param  array<int, BackedEnum>  $allowedTargets
     */
    public function __construct(
        string $entityLabel,
        BackedEnum $current,
        BackedEnum $target,
        array $allowedTargets = [],
    ) {
        $allowed = $allowedTargets === []
            ? 'none'
            : implode(', ', array_map(
                static fn (BackedEnum $state): string => (string) $state->value,
                $allowedTargets,
            ));

        parent::__construct(sprintf(
            'Cannot transition %s from "%s" to "%s". Allowed transitions from "%s": %s.',
            $entityLabel,
            (string) $current->value,
            (string) $target->value,
            (string) $current->value,
            $allowed,
        ));
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'status' => 409,
        ], 409);
    }

    public function status(): int
    {
        return 409;
    }
}
