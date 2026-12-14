<?php

namespace App\Modules\IdentityAccess\Listeners;

use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Events\PasswordRecoveryInitiated;
use App\Modules\IdentityAccess\Events\StaffAccountActivated;
use App\Modules\IdentityAccess\Events\StaffAccountCreated;
use App\Modules\IdentityAccess\Events\StaffAccountDeactivated;
use App\Modules\IdentityAccess\Events\StaffAccountReactivated;
use App\Modules\IdentityAccess\Events\StaffAccountSuspended;
use App\Modules\IdentityAccess\Events\StaffRoleChanged;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Auth\Events\PasswordReset;

/**
 * Persists append-only audit events for identity/access changes (B1-T3).
 *
 * Listens to the domain events ManageStaffAccountService dispatches
 * after each successful lifecycle operation, plus Laravel's
 * PasswordReset event for self-service resets. The listener runs
 * synchronously inside the service transaction, so a failed audit
 * write rolls the account change back instead of leaving an
 * unattributed change behind.
 *
 * Payloads are privacy-conscious: only actor/subject identifiers,
 * account status, role names, and the administrator-supplied reason
 * are recorded. Passwords, hashes, tokens, and reset links are never
 * written to the audit log.
 */
class RecordIdentityAccessAuditEvent
{
    public function handleStaffAccountCreated(StaffAccountCreated $event): void
    {
        $this->record($event->actor, $event->subject, AuditAction::StaffAccountCreated, [
            'account_status' => $event->subject->account_status->value,
            'role' => $event->subject->role?->name->value,
        ]);
    }

    public function handleStaffAccountActivated(StaffAccountActivated $event): void
    {
        $this->record($event->actor, $event->subject, AuditAction::StaffAccountActivated, [
            'account_status' => $event->subject->account_status->value,
        ]);
    }

    public function handleStaffAccountDeactivated(StaffAccountDeactivated $event): void
    {
        $this->record($event->actor, $event->subject, AuditAction::StaffAccountDeactivated, [
            'account_status' => $event->subject->account_status->value,
            'reason' => $event->reason,
        ]);
    }

    public function handleStaffAccountSuspended(StaffAccountSuspended $event): void
    {
        $this->record($event->actor, $event->subject, AuditAction::StaffAccountSuspended, [
            'account_status' => $event->subject->account_status->value,
            'reason' => $event->reason,
        ]);
    }

    public function handleStaffAccountReactivated(StaffAccountReactivated $event): void
    {
        $this->record($event->actor, $event->subject, AuditAction::StaffAccountReactivated, [
            'account_status' => $event->subject->account_status->value,
        ]);
    }

    public function handleStaffRoleChanged(StaffRoleChanged $event): void
    {
        $this->record($event->actor, $event->subject, AuditAction::StaffRoleChanged, [
            'previous_role' => $event->previousRole?->value,
            'new_role' => $event->newRole->value,
        ]);
    }

    public function handlePasswordRecoveryInitiated(PasswordRecoveryInitiated $event): void
    {
        $this->record($event->actor, $event->subject, AuditAction::PasswordRecoveryInitiated);
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $subject = $event->user instanceof User ? $event->user : null;

        if ($subject === null) {
            return;
        }

        // Self-service reset: the subject is the actor. No reset token,
        // password, or hash is recorded.
        $this->record($subject, $subject, AuditAction::PasswordReset);
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    protected function record(?User $actor, User $subject, AuditAction $action, ?array $details = null): void
    {
        AuditEvent::query()->create([
            'actor_id' => $actor?->id,
            'action' => $action,
            'entity_type' => User::class,
            'entity_id' => $subject->id,
            'subject_id' => $subject->id,
            'details' => $details,
            // Resolved at record time, not injected at construction: this
            // subscriber is built once at boot, so an injected Request
            // would be the boot-time (or a stale test) request and the
            // recorded IP would be wrong or null. request() always
            // reflects the current request; outside HTTP context
            // (CLI/queue) it is the synthetic console request, whose IP
            // is meaningless, so only record when a real HTTP request is
            // being served. runningUnitTests() is excluded because
            // PHPUnit also runs in console while serving test requests.
            'ip_address' => $this->requestIp(),
        ]);
    }

    protected function requestIp(): ?string
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        return request()->ip();
    }

    /**
     * The event-to-listener map for this subscriber.
     *
     * @return array<class-string, string>
     */
    public function subscribe($events): array
    {
        return [
            StaffAccountCreated::class => 'handleStaffAccountCreated',
            StaffAccountActivated::class => 'handleStaffAccountActivated',
            StaffAccountDeactivated::class => 'handleStaffAccountDeactivated',
            StaffAccountSuspended::class => 'handleStaffAccountSuspended',
            StaffAccountReactivated::class => 'handleStaffAccountReactivated',
            StaffRoleChanged::class => 'handleStaffRoleChanged',
            PasswordRecoveryInitiated::class => 'handlePasswordRecoveryInitiated',
            PasswordReset::class => 'handlePasswordReset',
        ];
    }
}
