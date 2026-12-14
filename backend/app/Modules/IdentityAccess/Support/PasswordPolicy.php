<?php

namespace App\Modules\IdentityAccess\Support;

use Illuminate\Validation\Rules\Password;

/**
 * Single source of truth for the staff password policy (B1-T2).
 *
 * User-approved 2026-12-14 (resolves B1-T1 U5): maximum-security rules.
 * `uncompromised()` checks the password against a known-breached corpus
 * via an external API at validation time; that runtime dependency is
 * accepted by the approval and documented in the B1-T2 record.
 */
class PasswordPolicy
{
    public static function rule(): Password
    {
        return Password::min(12)
            ->mixedCase()
            ->letters()
            ->numbers()
            ->symbols()
            ->uncompromised();
    }
}
