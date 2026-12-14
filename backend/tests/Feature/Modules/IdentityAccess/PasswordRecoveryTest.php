<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Models\Role;
use App\Modules\IdentityAccess\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    protected function makeUser(string $roleName = 'cashier'): User
    {
        $role = Role::query()->where('name', $roleName)->firstOrFail();

        return User::factory()->create([
            'role_id' => $role->id,
            'account_status' => AccountStatus::Active,
            'activated_at' => now(),
            'password' => Hash::make('password'),
        ]);
    }

    public function test_forgot_password_returns_generic_response_for_existing_account(): void
    {
        Notification::fake();

        $user = $this->makeUser();

        $this->postJson('/api/v1/forgot-password', ['email' => $user->email])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for that email, a password reset link has been sent.');

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_forgot_password_returns_same_generic_response_for_unknown_account(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/forgot-password', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for that email, a password reset link has been sent.');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'nobody@example.com']);
    }

    public function test_reset_password_changes_password_and_revokes_tokens(): void
    {
        Notification::fake();

        $user = $this->makeUser();
        $user->createToken('test')->plainTextToken;
        $this->assertSame(1, $user->tokens()->count());

        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'N3w!Str0ngPass',
            'password_confirmation' => 'N3w!Str0ngPass',
        ])->assertOk();

        $this->assertTrue(Hash::check('N3w!Str0ngPass', $user->fresh()->password));
        $this->assertSame(0, $user->fresh()->tokens()->count());
        $this->assertGuest('web');
    }

    public function test_reset_password_rejects_weak_password(): void
    {
        Notification::fake();

        $user = $this->makeUser();
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_reset_password_rejects_invalid_token(): void
    {
        $user = $this->makeUser();

        $this->postJson('/api/v1/reset-password', [
            'token' => 'invalid-token-value',
            'email' => $user->email,
            'password' => 'N3w!Str0ngPass',
            'password_confirmation' => 'N3w!Str0ngPass',
        ])->assertUnprocessable();

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        Notification::fake();

        $user = $this->makeUser();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->postJson('/api/v1/forgot-password', ['email' => $user->email])
                ->assertOk();
        }

        $this->postJson('/api/v1/forgot-password', ['email' => $user->email])
            ->assertTooManyRequests();
    }
}
