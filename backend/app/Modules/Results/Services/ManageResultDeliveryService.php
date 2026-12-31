<?php

namespace App\Modules\Results\Services;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Results\Enums\DeliveryStatus;
use App\Modules\Results\Enums\ResultStatus;
use App\Modules\Results\Models\Result;
use App\Modules\Results\Models\ResultDeliveryAttempt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageResultDeliveryService
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    public function start(
        User $actor,
        Result $result,
        string $channel = 'handover',
        ?string $recipientIdentityCheckMethod = null,
        ?string $idempotencyKey = null,
    ): ResultDeliveryAttempt {
        $this->authorizeDelivery($actor);

        $channel = trim($channel);
        $recipientIdentityCheckMethod = $recipientIdentityCheckMethod === null
            ? null
            : trim($recipientIdentityCheckMethod);
        $idempotencyKey = $idempotencyKey === null
            ? null
            : trim($idempotencyKey);

        if ($channel === '') {
            throw ValidationException::withMessages([
                'channel' => ['A delivery channel is required.'],
            ]);
        }
        if ($idempotencyKey !== null && $idempotencyKey === '') {
            throw ValidationException::withMessages([
                'idempotency_key' => ['A supplied idempotency key cannot be empty.'],
            ]);
        }

        if ($idempotencyKey !== null) {
            $existing = ResultDeliveryAttempt::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                if ($existing->result_id !== $result->id) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => ['This idempotency key has already been used for a different result delivery.'],
                    ]);
                }

                return $existing;
            }
        }

        return DB::transaction(function () use (
            $actor,
            $result,
            $channel,
            $recipientIdentityCheckMethod,
            $idempotencyKey,
        ) {
            $locked = Result::query()->whereKey($result->id)->lockForUpdate()->firstOrFail();

            if ($idempotencyKey !== null) {
                $existing = ResultDeliveryAttempt::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    if ($existing->result_id !== $locked->id) {
                        throw ValidationException::withMessages([
                            'idempotency_key' => ['This idempotency key has already been used for a different result delivery.'],
                        ]);
                    }

                    return $existing;
                }
            }

            if ($locked->status !== ResultStatus::Released) {
                throw ValidationException::withMessages([
                    'result' => ['Only a released result can have a delivery attempt.'],
                ]);
            }

            $release = $locked->releases()->orderByDesc('release_number')->first();
            if ($release === null) {
                throw ValidationException::withMessages([
                    'result' => ['The released result has no immutable release record.'],
                ]);
            }

            $attempt = ResultDeliveryAttempt::query()->create([
                'result_id' => $locked->id,
                'result_release_id' => $release->id,
                'delivery_reference' => (string) Str::uuid(),
                'attempt_reference' => (string) Str::uuid(),
                'attempt_number' => 1,
                'channel' => $channel,
                'status' => DeliveryStatus::Pending,
                'actor_id' => $actor->id,
                'recipient_identity_check_method' => $recipientIdentityCheckMethod,
                'idempotency_key' => $idempotencyKey,
                'attempted_at' => now(),
                'completed_at' => null,
                'next_retry_at' => null,
                'failure_reason' => null,
            ]);

            $this->auditRecorder->record(
                $actor,
                AuditAction::ResultDeliveryAttempted,
                $locked,
                [
                    'delivery_reference' => $attempt->delivery_reference,
                    'attempt_reference' => $attempt->attempt_reference,
                    'attempt_number' => 1,
                    'channel' => $attempt->channel,
                    'status' => DeliveryStatus::Pending->value,
                ],
            );

            return $attempt;
        });
    }

    public function recordAttempt(
        User $actor,
        Result $result,
        string $channel = 'handover',
        ?string $recipientIdentityCheckMethod = null,
        ?string $idempotencyKey = null,
    ): ResultDeliveryAttempt {
        return $this->start($actor, $result, $channel, $recipientIdentityCheckMethod, $idempotencyKey);
    }

    public function recordOutcome(
        User $actor,
        ResultDeliveryAttempt $attempt,
        bool $succeeded,
        ?string $failureReason = null,
    ): ResultDeliveryAttempt {
        $this->authorizeDelivery($actor);
        $failureReason = $failureReason === null ? null : trim($failureReason);

        if (! $succeeded && ($failureReason === null || $failureReason === '')) {
            throw ValidationException::withMessages([
                'failure_reason' => ['A failure reason is required for a failed delivery attempt.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $attempt, $succeeded, $failureReason) {
            $locked = ResultDeliveryAttempt::query()
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === DeliveryStatus::Delivered
                || $locked->status === DeliveryStatus::Exhausted) {
                return $locked;
            }
            if ($locked->status !== DeliveryStatus::Pending
                && $locked->status !== DeliveryStatus::Failed) {
                throw ValidationException::withMessages([
                    'status' => ['This delivery attempt cannot accept another outcome.'],
                ]);
            }

            $now = now();
            $result = $locked->result()->firstOrFail();

            if ($succeeded) {
                $locked->forceFill([
                    'status' => DeliveryStatus::Delivered,
                    'completed_at' => $now,
                    'next_retry_at' => null,
                    'failure_reason' => null,
                ])->save();

                $this->auditRecorder->record(
                    $actor,
                    AuditAction::ResultDeliverySucceeded,
                    $result,
                    [
                        'delivery_reference' => $locked->delivery_reference,
                        'attempt_reference' => $locked->attempt_reference,
                        'attempt_number' => $locked->attempt_number,
                        'channel' => $locked->channel,
                        'status' => DeliveryStatus::Delivered->value,
                    ],
                );

                return $locked->fresh();
            }

            $exhausted = $locked->attempt_number >= self::MAX_ATTEMPTS;
            $locked->forceFill([
                'status' => $exhausted ? DeliveryStatus::Exhausted : DeliveryStatus::Failed,
                'completed_at' => $now,
                'next_retry_at' => $exhausted ? null : $now->copy()->addMinutes(5),
                'failure_reason' => $failureReason,
            ])->save();

            $this->auditRecorder->record(
                $actor,
                AuditAction::ResultDeliveryFailed,
                $result,
                [
                    'delivery_reference' => $locked->delivery_reference,
                    'attempt_reference' => $locked->attempt_reference,
                    'attempt_number' => $locked->attempt_number,
                    'channel' => $locked->channel,
                    'status' => $locked->status->value,
                    'reason' => $failureReason,
                ],
            );

            return $locked->fresh();
        });
    }

    public function retry(User $actor, ResultDeliveryAttempt $attempt): ResultDeliveryAttempt
    {
        $this->authorizeDelivery($actor);

        return DB::transaction(function () use ($actor, $attempt) {
            $locked = ResultDeliveryAttempt::query()
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== DeliveryStatus::Failed) {
                throw ValidationException::withMessages([
                    'status' => ['Only a failed delivery attempt can be retried.'],
                ]);
            }
            if ($locked->attempt_number >= self::MAX_ATTEMPTS) {
                throw ValidationException::withMessages([
                    'attempt_number' => ['Delivery retries are exhausted.'],
                ]);
            }
            if ($locked->next_retry_at !== null && now()->lt($locked->next_retry_at)) {
                throw ValidationException::withMessages([
                    'next_retry_at' => ['The delivery retry is not yet eligible.'],
                ]);
            }

            return $this->createRetryLocked($actor, $locked);
        });
    }

    public function scheduleRetry(ResultDeliveryAttempt $attempt): ResultDeliveryAttempt
    {
        return DB::transaction(function () use ($attempt) {
            $locked = ResultDeliveryAttempt::query()
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== DeliveryStatus::Failed) {
                return $locked;
            }
            if ($locked->next_retry_at !== null && now()->lt($locked->next_retry_at)) {
                return $locked;
            }
            if ($locked->attempt_number >= self::MAX_ATTEMPTS) {
                $locked->forceFill([
                    'status' => DeliveryStatus::Exhausted,
                    'next_retry_at' => null,
                ])->save();

                return $locked->fresh();
            }

            $actor = $locked->actor_id === null
                ? null
                : User::query()->find($locked->actor_id);

            return $this->createRetryLocked($actor, $locked);
        });
    }

    protected function createRetryLocked(?User $actor, ResultDeliveryAttempt $failed): ResultDeliveryAttempt
    {
        $retry = ResultDeliveryAttempt::query()->create([
            'result_id' => $failed->result_id,
            'result_release_id' => $failed->result_release_id,
            'delivery_reference' => $failed->delivery_reference,
            'attempt_reference' => (string) Str::uuid(),
            'attempt_number' => $failed->attempt_number + 1,
            'channel' => $failed->channel,
            'status' => DeliveryStatus::Pending,
            'actor_id' => $actor?->id ?? $failed->actor_id,
            'recipient_identity_check_method' => $failed->recipient_identity_check_method,
            'idempotency_key' => null,
            'attempted_at' => now(),
            'completed_at' => null,
            'next_retry_at' => null,
            'failure_reason' => null,
        ]);

        $this->auditRecorder->record(
            $actor,
            AuditAction::ResultDeliveryRetryScheduled,
            $failed->result()->firstOrFail(),
            [
                'delivery_reference' => $failed->delivery_reference,
                'previous_attempt_reference' => $failed->attempt_reference,
                'attempt_reference' => $retry->attempt_reference,
                'attempt_number' => $retry->attempt_number,
                'channel' => $retry->channel,
                'status' => DeliveryStatus::Pending->value,
            ],
        );

        return $retry;
    }

    protected function authorizeDelivery(User $actor): void
    {
        if (! $actor->hasPermissionTo(PermissionName::DeliverResults)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }
}
