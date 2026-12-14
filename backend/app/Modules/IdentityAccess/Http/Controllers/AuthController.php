<?php

namespace App\Modules\IdentityAccess\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\IdentityAccess\Http\Requests\ForgotPasswordRequest;
use App\Modules\IdentityAccess\Http\Requests\LoginRequest;
use App\Modules\IdentityAccess\Http\Requests\ResetPasswordRequest;
use App\Modules\IdentityAccess\Http\Resources\UserResource;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stateful (cookie/session) authentication endpoints (B1-T2).
 *
 * Transport: Sanctum stateful mode — the session cookie authenticates
 * the request and CSRF protection applies to state-changing calls.
 * Only active accounts may sign in; failures return a generic 401 so
 * account existence and account status are not disclosed.
 */
class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated();

        $user = User::query()->where('email', $credentials['email'])->first();

        if ($user === null
            || ! Hash::check($credentials['password'], $user->password)
            || ! $user->isActive()) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ])->status(401);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        $user->load('role.permissions');

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    public function logout(): JsonResponse
    {
        $request = request();

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out.']);
    }

    public function user(): JsonResponse
    {
        $user = request()->user()->load('role.permissions');

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    /**
     * Self-service password recovery initiation (B1-T2, resolves U15).
     *
     * Always returns the same generic success response so account
     * existence is not disclosed. Rate-limited at the route level.
     */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        Password::broker()->sendResetLink($request->validated());

        return response()->json([
            'message' => 'If an account exists for that email, a password reset link has been sent.',
        ]);
    }

    /**
     * Complete a password reset. The user is deliberately NOT logged in
     * automatically; they sign in fresh with the new password. All
     * existing personal access tokens are revoked as defense in depth.
     */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        // Transactional (B1-T3): the password change, token revocation,
        // and the audit row written by the PasswordReset listener commit
        // or roll back together, so a completed reset is never left
        // unattributed. The broker deletes the reset token after the
        // callback, inside this same transaction.
        $status = DB::transaction(fn () => Password::broker()->reset(
            $request->validated(),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();

                event(new PasswordReset($user));
            }
        ));

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return response()->json(['message' => 'Password reset successfully.']);
    }
}
