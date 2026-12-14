<?php

namespace App\Modules\IdentityAccess\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deny authenticated requests from accounts that are no longer active
 * (B1-T2). Login already rejects inactive accounts and
 * User::hasPermissionTo() fails closed, but a session established while
 * active would otherwise survive suspension/deactivation until it
 * expires. This middleware closes that gap for protected API routes:
 * the session is invalidated and the request is denied with 403.
 */
class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->isActive()) {
            Auth::guard('web')->logout();
            $request->session()?->invalidate();
            $request->session()?->regenerateToken();

            abort(403, 'This account is not active.');
        }

        return $next($request);
    }
}
