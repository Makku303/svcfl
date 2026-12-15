<?php

namespace App\Modules\IdentityAccess\Services;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Events\PasswordRecoveryInitiated;
use App\Modules\IdentityAccess\Events\StaffAccountActivated;
use App\Modules\IdentityAccess\Events\StaffAccountCreated;
use App\Modules\IdentityAccess\Events\StaffAccountDeactivated;
use App\Modules\IdentityAccess\Events\StaffAccountReactivated;
use App\Modules\IdentityAccess\Events\StaffAccountSuspended;
use App\Modules\IdentityAccess\Events\StaffRoleChanged;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Policies\UserPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Staff account lifecycle operations (B1-T1).
 *
 * Authorization: every operation requires an active administrator-permissioned
 * actor, checked through UserPolicy. Business guards (self-deactivation,
 * last-active-administrator lockout) throw ValidationException so B1-T2 can
 * surface them as explicit conflicts, never silent overwrites.
 *
 * Audit (B1-T3): each successful operation dispatches exactly one domain
 * event carrying actor + subject, and RecordIdentityAccessAuditEvent
 * persists an append-only audit row for it. Dispatch happens inside the
 * operation transaction, so a failed audit write rolls the account
 * change back rather than leaving an unattributed change.
 */
class ManageStaffAccountService
{
    public function __construct(
        protected UserPolicy $policy,
    ) {}

    /**
     * Create a staff account in pending_activation state with a primary role.
     *
     * @param  array{name: string, email: string, password: string, role: RoleName|string}  $attributes
     */
    public function createStaffAccount(User $actor, array $attributes): User
    {
        $this->authorize($actor, 'create');

        $roleName = $attributes['role'] instanceof RoleName
            ? $attributes['role']
            : RoleName::from($attributes['role']);

        $role = Role::query()->where('name', $roleName->value)->firstOrFail();

        $user = DB::transaction(function () use ($actor, $attributes, $role) {
            $created = User::query()->create([
                'name' => $attributes['name'],
                'email' => $attributes['email'],
                'password' => Hash::make($attributes['password']),
                'role_id' => $role->id,
                'account_status' => AccountStatus::PendingActivation,
            ]);

            StaffAccountCreated::dispatch($actor, $created);

            return $created;
        });

        return $user;
    }

    public function activate(User $actor, User $subject): User
    {
        $this->authorize($actor, 'activate', $subject);

        if ($subject->account_status !== AccountStatus::PendingActivation) {
            throw ValidationException::withMessages([
                'account_status' => ['Only a pending-activation account can be activated.'],
            ]);
        }

        DB::transaction(function () use ($actor, $subject) {
            $subject->forceFill([
                'account_status' => AccountStatus::Active,
                'activated_at' => now(),
                'deactivated_at' => null,
            ])->save();

            StaffAccountActivated::dispatch($actor, $subject);
        });

        return $subject;
    }

    public function deactivate(User $actor, User $subject, string $reason): User
    {
        $this->guardReasonProvided($reason);
        $this->authorize($actor, 'deactivate', $subject);
        $this->guardNotSelf($actor, $subject, 'deactivate');
        $this->guardNotLastActiveAdministrator($subject, 'deactivate');

        if ($subject->account_status === AccountStatus::Deactivated) {
            throw ValidationException::withMessages([
                'account_status' => ['Account is already deactivated.'],
            ]);
        }

        DB::transaction(function () use ($actor, $subject, $reason) {
            $subject->forceFill([
                'account_status' => AccountStatus::Deactivated,
                'deactivated_at' => now(),
            ])->save();

            $subject->tokens()->delete();

            StaffAccountDeactivated::dispatch($actor, $subject, $reason);
        });

        return $subject;
    }

    public function suspend(User $actor, User $subject, string $reason): User
    {
        $this->guardReasonProvided($reason);
        $this->authorize($actor, 'suspend', $subject);
        $this->guardNotSelf($actor, $subject, 'suspend');
        $this->guardNotLastActiveAdministrator($subject, 'suspend');

        if ($subject->account_status !== AccountStatus::Active) {
            throw ValidationException::withMessages([
                'account_status' => ['Only an active account can be suspended.'],
            ]);
        }

        DB::transaction(function () use ($actor, $subject, $reason) {
            $subject->forceFill([
                'account_status' => AccountStatus::Suspended,
            ])->save();

            $subject->tokens()->delete();

            StaffAccountSuspended::dispatch($actor, $subject, $reason);
        });

        return $subject;
    }

    public function reactivate(User $actor, User $subject): User
    {
        $this->authorize($actor, 'reactivate', $subject);

        if (! in_array($subject->account_status, [AccountStatus::Suspended, AccountStatus::Deactivated], true)) {
            throw ValidationException::withMessages([
                'account_status' => ['Only a suspended or deactivated account can be reactivated.'],
            ]);
        }

        // 2026-12-15 standard (U5 addendum): reactivation forces a
        // password reset. The previous credential is replaced with a
        // random unusable hash and a broker reset link is sent, so the
        // account cannot be used with the old password; the staff
        // member sets a fresh password through the normal reset flow.
        // The reset-link send happens inside the transaction so a
        // failure rolls the reactivation back rather than leaving an
        // active account with a dead credential and no recovery path.
        DB::transaction(function () use ($actor, $subject) {
            $subject->forceFill([
                'account_status' => AccountStatus::Active,
                'activated_at' => $subject->activated_at ?? now(),
                'deactivated_at' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => Str::random(60),
            ])->save();

            $subject->tokens()->delete();

            if ($subject instanceof CanResetPasswordContract) {
                Password::broker()->sendResetLink(['email' => $subject->email]);
            }

            StaffAccountReactivated::dispatch($actor, $subject);
        });

        return $subject;
    }

    public function assignRole(User $actor, User $subject, RoleName|string $role): User
    {
        $this->authorize($actor, 'changeRole', $subject);

        $roleName = $role instanceof RoleName ? $role : RoleName::from($role);
        $newRole = Role::query()->where('name', $roleName->value)->firstOrFail();

        $previousRole = $subject->role?->name;

        $isDemotingAdministrator = $subject->hasRole(RoleName::Administrator)
            && $roleName !== RoleName::Administrator;

        if ($isDemotingAdministrator) {
            $this->guardNotLastActiveAdministrator($subject, 'demote');
        }

        DB::transaction(function () use ($actor, $subject, $newRole, $previousRole, $roleName) {
            $subject->forceFill(['role_id' => $newRole->id])->save();
            $subject->setRelation('role', $newRole);

            StaffRoleChanged::dispatch($actor, $subject, $previousRole, $roleName);
        });

        return $subject;
    }

    /**
     * Initiate password recovery via Laravel's password broker.
     *
     * Returns the broker status string (e.g. Password::RESET_LINK_SENT).
     * No custom token system is introduced.
     */
    public function initiatePasswordRecovery(User $actor, User $subject): string
    {
        $this->authorize($actor, 'initiatePasswordRecovery', $subject);

        if (! $subject instanceof CanResetPasswordContract) {
            throw ValidationException::withMessages([
                'email' => ['Password recovery is not available for this account.'],
            ]);
        }

        $status = Password::broker()->sendResetLink(['email' => $subject->email]);

        if ($status === Password::RESET_LINK_SENT) {
            PasswordRecoveryInitiated::dispatch($actor, $subject);
        }

        return $status;
    }

    protected function guardReasonProvided(string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reason is required for this account change.'],
            ]);
        }
    }

    protected function authorize(User $actor, string $method, ?User $subject = null): void
    {
        $allowed = $subject === null
            ? $this->policy->{$method}($actor)
            : $this->policy->{$method}($actor, $subject);

        if (! $allowed) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    protected function guardNotSelf(User $actor, User $subject, string $action): void
    {
        if ($actor->is($subject)) {
            throw ValidationException::withMessages([
                'account' => ["You cannot {$action} your own account."],
            ]);
        }
    }

    protected function guardNotLastActiveAdministrator(User $subject, string $action): void
    {
        if (! $subject->isActive() || ! $subject->hasRole(RoleName::Administrator)) {
            return;
        }

        $activeAdministrators = User::query()
            ->where('account_status', AccountStatus::Active->value)
            ->whereHas('role', fn ($query) => $query->where('name', RoleName::Administrator->value))
            ->count();

        if ($activeAdministrators <= 1) {
            throw ValidationException::withMessages([
                'account' => ["The last active administrator cannot be {$action}d."],
            ]);
        }
    }
}
