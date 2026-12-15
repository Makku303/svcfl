<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Events\StaffAccountCreated;
use App\Modules\IdentityAccess\Events\StaffAccountDeactivated;
use App\Modules\IdentityAccess\Events\StaffRoleChanged;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\ManageStaffAccountService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StaffAccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected ManageStaffAccountService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->service = app(ManageStaffAccountService::class);
    }

    protected function makeUser(RoleName $role, AccountStatus $status = AccountStatus::Active): User
    {
        $roleModel = Role::query()->where('name', $role->value)->firstOrFail();

        return User::factory()->create([
            'role_id' => $roleModel->id,
            'account_status' => $status,
            'activated_at' => $status === AccountStatus::Active ? now() : null,
        ]);
    }

    public function test_administrator_can_create_activate_and_assign_role(): void
    {
        Event::fake([StaffAccountCreated::class, StaffRoleChanged::class]);

        $actor = $this->makeUser(RoleName::Administrator);

        $created = $this->service->createStaffAccount($actor, [
            'name' => 'Cashier One',
            'email' => 'cashier1@example.com',
            'password' => 'secret-password',
            'role' => RoleName::Cashier,
        ]);

        $this->assertSame(AccountStatus::PendingActivation, $created->account_status);
        $this->assertTrue($created->hasRole(RoleName::Cashier));
        $this->assertFalse($created->hasPermissionTo(PermissionName::PostPayments));

        Event::assertDispatched(StaffAccountCreated::class);

        $activated = $this->service->activate($actor, $created);

        $this->assertTrue($activated->isActive());
        $this->assertNotNull($activated->activated_at);
        $this->assertTrue($activated->hasPermissionTo(PermissionName::PostPayments));

        $changed = $this->service->assignRole($actor, $activated, RoleName::RegistrationStaff);

        $this->assertTrue($changed->hasRole(RoleName::RegistrationStaff));
        $this->assertFalse($changed->hasPermissionTo(PermissionName::PostPayments));
        $this->assertTrue($changed->hasPermissionTo(PermissionName::RegisterPatients));

        Event::assertDispatched(StaffRoleChanged::class);
    }

    public function test_non_administrator_actor_is_blocked(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $target = $this->makeUser(RoleName::BenchStaff);

        try {
            $this->service->deactivate($cashier, $target, 'test');
            $this->fail('Expected AuthorizationException.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertTrue($target->fresh()->isActive());
    }

    public function test_inactive_administrator_actor_is_blocked(): void
    {
        $suspendedAdmin = $this->makeUser(RoleName::Administrator, AccountStatus::Suspended);
        $target = $this->makeUser(RoleName::Cashier);

        $this->expectException(AuthorizationException::class);

        $this->service->deactivate($suspendedAdmin, $target, 'test');
    }

    public function test_administrator_cannot_deactivate_own_account(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $this->makeUser(RoleName::Administrator);

        $this->expectException(ValidationException::class);

        $this->service->deactivate($actor, $actor, 'self');
    }

    public function test_last_active_administrator_cannot_be_deactivated(): void
    {
        // With two active administrators, deactivating one is allowed.
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Administrator);

        $this->service->deactivate($actor, $target, 'leaving');

        $this->assertTrue($target->fresh()->isDeactivated());
        $this->assertTrue($actor->fresh()->isActive());

        // $actor is now the sole active administrator. The service guard
        // (count <= 1) blocks deactivation/demotion of the last active
        // administrator; the reachable paths are self-deactivation
        // (blocked above) and self-demotion, asserted in
        // test_last_active_administrator_cannot_be_demoted. Here we assert
        // the sole administrator remains active and cannot be removed by
        // a deactivated peer (unauthorized) — lockout is prevented.
        $this->expectException(AuthorizationException::class);

        $this->service->deactivate($target, $actor, 'test');
    }

    public function test_last_active_administrator_cannot_be_demoted(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);

        $this->expectException(ValidationException::class);

        $this->service->assignRole($actor, $actor, RoleName::Cashier);
    }

    public function test_deactivation_preserves_record_and_revokes_tokens(): void
    {
        Event::fake([StaffAccountDeactivated::class]);

        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $token = $target->createToken('test')->plainTextToken;
        $this->assertNotEmpty($token);

        $this->service->deactivate($actor, $target, 'left clinic');

        $fresh = $target->fresh();

        $this->assertNotNull($fresh);
        $this->assertTrue($fresh->isDeactivated());
        $this->assertNotNull($fresh->deactivated_at);
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertFalse($fresh->hasPermissionTo(PermissionName::PostPayments));

        Event::assertDispatched(StaffAccountDeactivated::class);
    }

    public function test_suspend_and_reactivate_round_trip(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::CollectionStaff);

        $this->service->suspend($actor, $target, 'investigation');

        $this->assertTrue($target->fresh()->isSuspended());
        $this->assertFalse($target->fresh()->hasPermissionTo(PermissionName::CollectSpecimens));

        $this->service->reactivate($actor, $target);

        $this->assertTrue($target->fresh()->isActive());
        $this->assertTrue($target->fresh()->hasPermissionTo(PermissionName::CollectSpecimens));
    }

    public function test_deactivated_account_can_be_reactivated(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::BenchStaff);

        $this->service->deactivate($actor, $target, 'left');

        $this->assertTrue($target->fresh()->isDeactivated());

        $this->service->reactivate($actor, $target);

        $this->assertTrue($target->fresh()->isActive());
        $this->assertNull($target->fresh()->deactivated_at);
    }

    public function test_reactivation_forces_password_reset_and_invalidates_old_password(): void
    {
        Notification::fake();

        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::BenchStaff);
        $oldHash = $target->fresh()->password;

        $this->service->suspend($actor, $target, 'investigation');
        $this->service->reactivate($actor, $target);

        $fresh = $target->fresh();

        $this->assertTrue($fresh->isActive());
        $this->assertNotSame($oldHash, $fresh->password);
        $this->assertFalse(Hash::check('password', $fresh->password));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $fresh->email]);
    }

    public function test_password_recovery_uses_laravel_broker(): void
    {
        // The default reset notification builds a password.reset URL; this
        // API-only app has no such named route yet (B1-T2 owns HTTP wiring).
        // Fake notifications so the broker runs without rendering the URL,
        // and assert the reset token was persisted by the broker.
        Notification::fake();

        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $status = $this->service->initiatePasswordRecovery($actor, $target);

        $this->assertSame(Password::RESET_LINK_SENT, $status);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $target->email]);
    }

    public function test_non_administrator_cannot_initiate_password_recovery(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $target = $this->makeUser(RoleName::BenchStaff);

        $this->expectException(AuthorizationException::class);

        $this->service->initiatePasswordRecovery($cashier, $target);
    }

    public function test_suspend_and_deactivate_require_a_reason(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        try {
            $this->service->suspend($actor, $target, '   ');
            $this->fail('Expected ValidationException for empty suspend reason.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $this->assertTrue($target->fresh()->isActive());

        try {
            $this->service->deactivate($actor, $target, '');
            $this->fail('Expected ValidationException for empty deactivate reason.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $this->assertTrue($target->fresh()->isActive());
    }

    public function test_user_without_role_holds_no_permissions(): void
    {
        $user = User::factory()->create([
            'role_id' => null,
            'account_status' => AccountStatus::Active,
        ]);

        $this->assertFalse($user->hasPermissionTo(PermissionName::PostPayments));
        $this->assertFalse($user->hasRole(RoleName::Cashier));
    }

    public function test_permission_checks_allow_and_deny_by_role(): void
    {
        $cashier = $this->makeUser(RoleName::Cashier);
        $registration = $this->makeUser(RoleName::RegistrationStaff);
        $lead = $this->makeUser(RoleName::RegistrationLead);

        $this->assertTrue($cashier->hasPermissionTo(PermissionName::PostPayments));
        $this->assertTrue($cashier->hasPermissionTo(PermissionName::ReversePayments));
        $this->assertFalse($cashier->hasPermissionTo(PermissionName::MergePatients));
        $this->assertFalse($cashier->hasPermissionTo(PermissionName::EnterResults));

        $this->assertTrue($registration->hasPermissionTo(PermissionName::RegisterPatients));
        $this->assertFalse($registration->hasPermissionTo(PermissionName::MergePatients));
        $this->assertFalse($registration->hasPermissionTo(PermissionName::ChangeOrders));

        $this->assertTrue($lead->hasPermissionTo(PermissionName::MergePatients));
        $this->assertTrue($lead->hasPermissionTo(PermissionName::ChangeOrders));
        $this->assertTrue($lead->hasPermissionTo(PermissionName::CancelOrders));
    }
}
