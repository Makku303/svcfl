<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\AuditEvent;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName, AccountStatus $status = AccountStatus::Active, string $password = 'password'): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'account_status' => $status,
            'activated_at' => $status === AccountStatus::Active ? now() : null,
            'password' => Hash::make($password),
        ]);
    }

    public function test_active_user_can_log_in_and_access_user_endpoint(): void
    {
        $user = $this->makeUser('cashier');

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', 'cashier')
            ->assertJsonPath('user.account_status', 'active');

        $this->assertAuthenticatedAs($user, 'web');

        $this->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_wrong_password_is_denied_with_generic_message(): void
    {
        $user = $this->makeUser('cashier');

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])
            ->assertUnauthorized()
            ->assertJsonValidationErrors('email');

        $this->assertGuest('web');
    }

    public function test_unknown_email_is_denied_with_same_generic_message(): void
    {
        $this->postJson('/api/v1/login', [
            'email' => 'nobody@example.com',
            'password' => 'password',
        ])
            ->assertUnauthorized()
            ->assertJsonValidationErrors('email');

        $this->assertGuest('web');
    }

    public function test_pending_activation_account_cannot_log_in(): void
    {
        $user = $this->makeUser('cashier', AccountStatus::PendingActivation);

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnauthorized();

        $this->assertGuest('web');
    }

    public function test_suspended_account_cannot_log_in(): void
    {
        $user = $this->makeUser('cashier', AccountStatus::Suspended);

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnauthorized();

        $this->assertGuest('web');
    }

    public function test_deactivated_account_cannot_log_in(): void
    {
        $user = $this->makeUser('cashier', AccountStatus::Deactivated);

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnauthorized();

        $this->assertGuest('web');
    }

    public function test_authenticated_user_can_log_out(): void
    {
        $user = $this->makeUser('cashier');

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/logout')
            ->assertOk();

        $this->assertGuest('web');
    }

    public function test_unauthenticated_logout_is_denied(): void
    {
        $this->postJson('/api/v1/logout')->assertUnauthorized();
    }

    public function test_suspended_session_is_denied_on_protected_endpoint(): void
    {
        $user = $this->makeUser('cashier', AccountStatus::Suspended);

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/user')
            ->assertForbidden();

        $this->assertGuest('web');
    }

    public function test_successful_login_and_logout_are_audited_without_credentials(): void
    {
        $user = $this->makeUser('cashier');

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk();

        $login = AuditEvent::query()
            ->where('action', AuditAction::AuthLoginSucceeded->value)
            ->where('subject_id', $user->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($login);
        $this->assertSame($user->id, $login->actor_id);
        $this->assertSame('success', $login->details['outcome']);
        $this->assertArrayNotHasKey('email', $login->details ?? []);
        $this->assertArrayNotHasKey('password', $login->details ?? []);

        $this->postJson('/api/v1/logout')->assertOk();

        $logout = AuditEvent::query()
            ->where('action', AuditAction::AuthLoggedOut->value)
            ->where('subject_id', $user->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($logout);
        $this->assertSame($user->id, $logout->actor_id);
    }

    public function test_failed_login_for_existing_account_is_audited_without_email(): void
    {
        $user = $this->makeUser('cashier');

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnauthorized();

        $failed = AuditEvent::query()
            ->where('action', AuditAction::AuthLoginFailed->value)
            ->where('subject_id', $user->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($failed);
        $this->assertSame('failed', $failed->details['outcome']);
        $this->assertSame('invalid_credentials', $failed->details['reason']);
        $this->assertArrayNotHasKey('email', $failed->details ?? []);
    }

    public function test_failed_login_for_unknown_email_writes_no_audit_row(): void
    {
        $this->postJson('/api/v1/login', [
            'email' => 'nobody@example.com',
            'password' => 'password',
        ])->assertUnauthorized();

        $this->assertSame(0, AuditEvent::query()
            ->where('action', AuditAction::AuthLoginFailed->value)
            ->count());
    }

    public function test_login_is_rate_limited(): void
    {
        $user = $this->makeUser('cashier');

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }
}
