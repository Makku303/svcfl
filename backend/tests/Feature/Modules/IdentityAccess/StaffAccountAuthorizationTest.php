<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StaffAccountAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'https://api.pwnedpasswords.com/range/*' => Http::response('', 200),
        ]);

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName, AccountStatus $status = AccountStatus::Active): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'account_status' => $status,
            'activated_at' => $status === AccountStatus::Active ? now() : null,
        ]);
    }

    public function test_unauthenticated_requests_to_staff_endpoints_are_denied(): void
    {
        $target = $this->makeUser('cashier');

        $this->getJson('/api/v1/staff-accounts')->assertUnauthorized();
        $this->postJson('/api/v1/staff-accounts', [])->assertUnauthorized();
        $this->getJson("/api/v1/staff-accounts/{$target->id}")->assertUnauthorized();
        $this->postJson("/api/v1/staff-accounts/{$target->id}/activate")->assertUnauthorized();
        $this->postJson("/api/v1/staff-accounts/{$target->id}/deactivate", ['reason' => 'test'])->assertUnauthorized();
        $this->postJson("/api/v1/staff-accounts/{$target->id}/suspend", ['reason' => 'test'])->assertUnauthorized();
        $this->postJson("/api/v1/staff-accounts/{$target->id}/reactivate")->assertUnauthorized();
        $this->putJson("/api/v1/staff-accounts/{$target->id}/role", ['role' => 'bench_staff'])->assertUnauthorized();
        $this->postJson("/api/v1/staff-accounts/{$target->id}/password-recovery")->assertUnauthorized();
    }

    public function test_non_administrator_is_denied_staff_administration(): void
    {
        $cashier = $this->makeUser('cashier');
        $target = $this->makeUser('bench_staff');

        $this->actingAs($cashier, 'web')
            ->getJson('/api/v1/staff-accounts')
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->postJson('/api/v1/staff-accounts', [
                'name' => 'New Staff',
                'email' => 'new-staff@example.com',
                'password' => 'weak',
                'role' => 'cashier',
            ])
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->getJson("/api/v1/staff-accounts/{$target->id}")
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/deactivate", ['reason' => 'test'])
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->putJson("/api/v1/staff-accounts/{$target->id}/role", ['role' => 'cashier'])
            ->assertForbidden();

        $this->actingAs($cashier, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/password-recovery")
            ->assertForbidden();

        $this->assertTrue($target->fresh()->isActive());
        $this->assertDatabaseMissing('users', ['email' => 'new-staff@example.com']);
    }

    public function test_administrator_can_list_and_view_staff_accounts(): void
    {
        $admin = $this->makeUser('administrator');
        $target = $this->makeUser('cashier');

        $this->actingAs($admin, 'web')
            ->getJson('/api/v1/staff-accounts')
            ->assertOk()
            ->assertJsonPath('data.0.id', $admin->id);

        $this->actingAs($admin, 'web')
            ->getJson("/api/v1/staff-accounts/{$target->id}")
            ->assertOk()
            ->assertJsonPath('user.id', $target->id)
            ->assertJsonPath('user.role', 'cashier')
            ->assertJsonMissingPath('user.password');
    }

    public function test_administrator_can_create_account_in_pending_activation(): void
    {
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/staff-accounts', [
                'name' => 'Bench One',
                'email' => 'bench1@example.com',
                'password' => 'Unique!StaffTestPass2026',
                'role' => 'bench_staff',
            ])
            ->assertCreated()
            ->assertJsonPath('user.account_status', 'pending_activation')
            ->assertJsonPath('user.role', 'bench_staff');

        $this->assertDatabaseHas('users', [
            'email' => 'bench1@example.com',
            'account_status' => AccountStatus::PendingActivation->value,
        ]);
    }

    public function test_administrator_can_activate_suspend_reactivate_and_deactivate(): void
    {
        $admin = $this->makeUser('administrator');
        $target = $this->makeUser('collection_staff', AccountStatus::PendingActivation);

        $this->actingAs($admin, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/activate")
            ->assertOk()
            ->assertJsonPath('user.account_status', 'active');

        $this->actingAs($admin, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/suspend", ['reason' => 'investigation'])
            ->assertOk()
            ->assertJsonPath('user.account_status', 'suspended');

        $this->actingAs($admin, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/reactivate")
            ->assertOk()
            ->assertJsonPath('user.account_status', 'active');

        $this->actingAs($admin, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/deactivate", ['reason' => 'left clinic'])
            ->assertOk()
            ->assertJsonPath('user.account_status', 'deactivated');

        $this->assertTrue($target->fresh()->isDeactivated());
    }

    public function test_administrator_can_change_role(): void
    {
        $admin = $this->makeUser('administrator');
        $target = $this->makeUser('cashier');

        $this->actingAs($admin, 'web')
            ->putJson("/api/v1/staff-accounts/{$target->id}/role", ['role' => 'bench_staff'])
            ->assertOk()
            ->assertJsonPath('user.role', 'bench_staff');

        $this->assertTrue($target->fresh()->hasRole('bench_staff'));
    }

    public function test_administrator_cannot_deactivate_own_account_via_http(): void
    {
        $admin = $this->makeUser('administrator');
        $this->makeUser('administrator');

        $this->actingAs($admin, 'web')
            ->postJson("/api/v1/staff-accounts/{$admin->id}/deactivate", ['reason' => 'self'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account');

        $this->assertTrue($admin->fresh()->isActive());
    }

    public function test_deactivate_and_suspend_require_reason_via_http(): void
    {
        $admin = $this->makeUser('administrator');
        $target = $this->makeUser('cashier');

        $this->actingAs($admin, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/deactivate", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->actingAs($admin, 'web')
            ->postJson("/api/v1/staff-accounts/{$target->id}/suspend", ['reason' => '  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertTrue($target->fresh()->isActive());
    }

    public function test_weak_password_is_rejected_on_staff_creation(): void
    {
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/staff-accounts', [
                'name' => 'Weak Pass',
                'email' => 'weak@example.com',
                'password' => 'weak',
                'role' => 'cashier',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseMissing('users', ['email' => 'weak@example.com']);
    }

    public function test_invalid_role_is_rejected_on_staff_creation(): void
    {
        $admin = $this->makeUser('administrator');

        $this->actingAs($admin, 'web')
            ->postJson('/api/v1/staff-accounts', [
                'name' => 'Bad Role',
                'email' => 'badrole@example.com',
                'password' => 'Unique!StaffTestPass2026',
                'role' => 'superuser',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'badrole@example.com']);
    }
}
