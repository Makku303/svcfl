<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;
use Tests\TestCase;

class SanctumAuthConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_guard_uses_sanctum_driver(): void
    {
        $this->assertSame('sanctum', config('auth.guards.api.driver'));
    }

    public function test_auth_provider_model_is_identity_access_user(): void
    {
        $this->assertSame(User::class, config('auth.providers.users.model'));
    }

    public function test_user_does_not_implement_jwt_subject(): void
    {
        $this->assertFalse(
            is_subclass_of(User::class, JWTSubject::class),
            'User must not implement JWTSubject after the Sanctum switch.',
        );
    }

    public function test_user_can_issue_sanctum_token_and_authenticate(): void
    {
        $user = User::factory()->create();

        $token = $user->createToken('test')->plainTextToken;

        $this->assertNotEmpty($token);

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/user');

        $response->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('email', $user->email);
    }

    public function test_unauthenticated_request_to_user_endpoint_is_denied(): void
    {
        $this->getJson('/api/v1/user')->assertUnauthorized();
    }
}
