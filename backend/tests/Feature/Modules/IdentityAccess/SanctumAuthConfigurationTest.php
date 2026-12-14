<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SanctumAuthConfigurationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_api_guard_uses_sanctum_driver(): void
    {
        $this->assertSame('sanctum', config('auth.guards.api.driver'));
    }

    public function test_auth_provider_model_is_identity_access_user(): void
    {
        $this->assertSame(User::class, config('auth.providers.users.model'));
    }

    public function test_session_lifetime_is_thirty_minutes(): void
    {
        $this->assertSame(30, (int) config('session.lifetime'));
    }

    public function test_sanctum_token_expiration_is_thirty_minutes(): void
    {
        $this->assertSame(30, (int) config('sanctum.expiration'));
    }

    public function test_authenticated_session_can_access_user_endpoint(): void
    {
        $role = Role::query()->where('name', 'cashier')->firstOrFail();
        $user = User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
        ]);

        $response = $this->actingAs($user, 'web')
            ->getJson('/api/v1/user');

        $response->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonPath('user.role', 'cashier')
            ->assertJsonMissingPath('user.password');
    }

    public function test_unauthenticated_request_to_user_endpoint_is_denied(): void
    {
        $this->getJson('/api/v1/user')->assertUnauthorized();
    }
}
