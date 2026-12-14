<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\ManageStaffAccountService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Tests\TestCase;

class IdentityAccessAuditTest extends TestCase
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

    protected function auditFor(User $subject, AuditAction $action): ?AuditEvent
    {
        return AuditEvent::query()
            ->where('subject_id', $subject->id)
            ->where('action', $action->value)
            ->latest('id')
            ->first();
    }

    public function test_account_creation_is_audited_with_actor_action_entity_and_time(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);

        $created = $this->service->createStaffAccount($actor, [
            'name' => 'Cashier One',
            'email' => 'cashier1@example.com',
            'password' => 'secret-password',
            'role' => RoleName::Cashier,
        ]);

        $event = $this->auditFor($created, AuditAction::StaffAccountCreated);

        $this->assertNotNull($event);
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertSame(User::class, $event->entity_type);
        $this->assertSame($created->id, $event->entity_id);
        $this->assertSame($created->id, $event->subject_id);
        $this->assertNotNull($event->created_at);
        $this->assertSame('pending_activation', $event->details['account_status']);
        $this->assertSame('cashier', $event->details['role']);
    }

    public function test_lifecycle_operations_are_audited_with_reason_and_role_changes(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::CollectionStaff, AccountStatus::PendingActivation);

        $this->service->activate($actor, $target);
        $activated = $this->auditFor($target, AuditAction::StaffAccountActivated);
        $this->assertNotNull($activated);
        $this->assertSame($actor->id, $activated->actor_id);
        $this->assertSame('active', $activated->details['account_status']);

        $this->service->suspend($actor, $target, 'investigation');
        $suspended = $this->auditFor($target, AuditAction::StaffAccountSuspended);
        $this->assertNotNull($suspended);
        $this->assertSame('suspended', $suspended->details['account_status']);
        $this->assertSame('investigation', $suspended->details['reason']);

        $this->service->reactivate($actor, $target);
        $this->assertNotNull($this->auditFor($target, AuditAction::StaffAccountReactivated));

        $this->service->assignRole($actor, $target, RoleName::BenchStaff);
        $roleChanged = $this->auditFor($target, AuditAction::StaffRoleChanged);
        $this->assertNotNull($roleChanged);
        $this->assertSame('collection_staff', $roleChanged->details['previous_role']);
        $this->assertSame('bench_staff', $roleChanged->details['new_role']);

        $this->service->deactivate($actor, $target, 'left clinic');
        $deactivated = $this->auditFor($target, AuditAction::StaffAccountDeactivated);
        $this->assertNotNull($deactivated);
        $this->assertSame('deactivated', $deactivated->details['account_status']);
        $this->assertSame('left clinic', $deactivated->details['reason']);
    }

    public function test_password_recovery_initiation_is_audited_without_secrets(): void
    {
        Notification::fake();

        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $this->service->initiatePasswordRecovery($actor, $target);

        $event = $this->auditFor($target, AuditAction::PasswordRecoveryInitiated);

        $this->assertNotNull($event);
        $this->assertSame($actor->id, $event->actor_id);
        $this->assertNull($event->details);
    }

    public function test_self_service_password_reset_is_audited_without_secrets(): void
    {
        Notification::fake();

        $user = $this->makeUser(RoleName::Cashier);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'N3w!Str0ngPass',
            'password_confirmation' => 'N3w!Str0ngPass',
        ])->assertOk();

        $event = $this->auditFor($user, AuditAction::PasswordReset);

        $this->assertNotNull($event);
        $this->assertSame($user->id, $event->actor_id);
        $this->assertSame($user->id, $event->subject_id);
        $this->assertNull($event->details);
    }

    public function test_audit_payloads_never_contain_passwords_hashes_or_tokens(): void
    {
        Notification::fake();

        $actor = $this->makeUser(RoleName::Administrator);

        $created = $this->service->createStaffAccount($actor, [
            'name' => 'Cashier One',
            'email' => 'cashier1@example.com',
            'password' => 'secret-password',
            'role' => RoleName::Cashier,
        ]);

        $this->service->initiatePasswordRecovery($actor, $created);

        $token = Password::broker()->createToken($created);
        $this->postJson('/api/v1/reset-password', [
            'token' => $token,
            'email' => $created->email,
            'password' => 'N3w!Str0ngPass',
            'password_confirmation' => 'N3w!Str0ngPass',
        ])->assertOk();

        $payload = json_encode(AuditEvent::query()->get()->toArray());

        $this->assertStringNotContainsString('secret-password', $payload);
        $this->assertStringNotContainsString('N3w!Str0ngPass', $payload);
        $this->assertStringNotContainsString($created->fresh()->password, $payload);
        $this->assertStringNotContainsString($token, $payload);
        // No credential-shaped keys in any details payload (action names
        // legitimately contain the word "password").
        foreach (AuditEvent::query()->get() as $event) {
            $this->assertEmpty(array_intersect(
                ['password', 'password_hash', 'token', 'remember_token'],
                array_keys($event->details ?? []),
            ));
        }
    }

    public function test_failed_operations_produce_no_audit_event(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $cashier = $this->makeUser(RoleName::Cashier);
        $target = $this->makeUser(RoleName::BenchStaff);

        try {
            $this->service->deactivate($cashier, $target, 'test');
            $this->fail('Expected AuthorizationException.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame(0, AuditEvent::query()->count());
        $this->assertTrue($target->fresh()->isActive());
    }

    public function test_audit_write_failure_rolls_back_the_account_change(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        AuditEvent::creating(function (): never {
            throw new RuntimeException('audit store unavailable');
        });

        try {
            $this->service->deactivate($actor, $target, 'left clinic');
            $this->fail('Expected RuntimeException from the audit listener.');
        } catch (RuntimeException $e) {
            $this->assertSame('audit store unavailable', $e->getMessage());
        }

        $this->assertTrue($target->fresh()->isActive());
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_audit_events_cannot_be_updated_or_deleted(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $this->service->deactivate($actor, $target, 'left clinic');

        $event = AuditEvent::query()->firstOrFail();

        try {
            $event->update(['action' => AuditAction::StaffAccountSuspended]);
            $this->fail('Expected RuntimeException on audit update.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        try {
            $event->delete();
            $this->fail('Expected RuntimeException on audit delete.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(AuditAction::StaffAccountDeactivated, $event->fresh()->action);
        $this->assertSame(1, AuditEvent::query()->count());
    }

    public function test_audit_history_survives_subject_deactivation(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $this->service->deactivate($actor, $target, 'left clinic');

        $this->assertTrue($target->fresh()->isDeactivated());
        $this->assertNotNull($this->auditFor($target, AuditAction::StaffAccountDeactivated));
    }

    public function test_auditor_can_read_audit_events_and_filter_by_action(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $auditor = $this->makeUser(RoleName::Auditor);
        $target = $this->makeUser(RoleName::Cashier);

        $this->service->deactivate($actor, $target, 'left clinic');

        $this->actingAs($auditor, 'web')
            ->getJson('/api/v1/audit-events')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'staff_account.deactivated')
            ->assertJsonPath('data.0.actor_id', $actor->id)
            ->assertJsonPath('data.0.subject_id', $target->id);

        $this->actingAs($auditor, 'web')
            ->getJson('/api/v1/audit-events?action=staff_account.suspended')
            ->assertOk()
            ->assertJsonPath('data', []);

        $this->actingAs($auditor, 'web')
            ->getJson('/api/v1/audit-events?action=not-a-real-action')
            ->assertUnprocessable();
    }

    public function test_non_auditor_roles_cannot_read_audit_events(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $cashier = $this->makeUser(RoleName::Cashier);
        $target = $this->makeUser(RoleName::BenchStaff);

        $this->service->deactivate($actor, $target, 'left clinic');

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/audit-events')
            ->assertForbidden();

        // Administrator holds no view_audit_events permission (B1-T1 matrix:
        // account administration only, no implicit superuser).
        $this->actingAs($actor, 'web')
            ->getJson('/api/v1/audit-events')
            ->assertForbidden();

        auth()->forgetGuards();

        $this->getJson('/api/v1/audit-events')->assertUnauthorized();
    }

    public function test_mass_update_and_delete_cannot_alter_audit_history(): void
    {
        $actor = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $this->service->deactivate($actor, $target, 'left clinic');

        // Mass operations bypass model events; the builder guard must
        // still refuse them loudly instead of rewriting history.
        try {
            AuditEvent::query()->update(['action' => AuditAction::StaffAccountSuspended->value]);
            $this->fail('Expected RuntimeException on mass audit update.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        try {
            AuditEvent::query()->delete();
            $this->fail('Expected RuntimeException on mass audit delete.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        $this->assertSame(AuditAction::StaffAccountDeactivated, AuditEvent::query()->firstOrFail()->action);
        $this->assertSame(1, AuditEvent::query()->count());
    }

    public function test_http_account_changes_record_request_ip(): void
    {
        $admin = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $this->actingAs($admin, 'web')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->putJson("/api/v1/staff-accounts/{$target->id}/role", ['role' => 'bench_staff'])
            ->assertOk();

        $event = $this->auditFor($target, AuditAction::StaffRoleChanged);

        $this->assertNotNull($event);
        $this->assertSame('203.0.113.7', $event->ip_address);
    }

    public function test_password_reset_rolls_back_when_audit_write_fails(): void
    {
        Notification::fake();

        $user = $this->makeUser(RoleName::Cashier);
        $originalHash = $user->password;
        $token = Password::broker()->createToken($user);

        AuditEvent::creating(function (): never {
            throw new RuntimeException('audit store unavailable');
        });

        // The HTTP kernel converts the listener exception into a 500
        // response; the transaction must still have rolled back.
        $this->postJson('/api/v1/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'N3w!Str0ngPass',
            'password_confirmation' => 'N3w!Str0ngPass',
        ])->assertStatus(500);

        // The reset is transactional with its audit row: the password is
        // unchanged and no audit row exists.
        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertSame(0, AuditEvent::query()->count());
    }

    public function test_http_account_changes_are_audited(): void
    {
        $admin = $this->makeUser(RoleName::Administrator);
        $target = $this->makeUser(RoleName::Cashier);

        $this->actingAs($admin, 'web')
            ->putJson("/api/v1/staff-accounts/{$target->id}/role", ['role' => 'bench_staff'])
            ->assertOk();

        $event = $this->auditFor($target, AuditAction::StaffRoleChanged);

        $this->assertNotNull($event);
        $this->assertSame($admin->id, $event->actor_id);
        $this->assertSame('cashier', $event->details['previous_role']);
        $this->assertSame('bench_staff', $event->details['new_role']);
    }
}
