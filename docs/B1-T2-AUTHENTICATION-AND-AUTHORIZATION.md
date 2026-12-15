# B1-T2 — Authentication and Authorization Enforcement

## Status and use

This document is the canonical record for work package **B1-T2: Enforce authentication and authorization** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B1). It records the HTTP enforcement surface built on the B1-T1 role/permission matrix ([B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md)): Sanctum stateful (cookie/session) authentication endpoints, staff-account administration endpoints wired to `ManageStaffAccountService`/`UserPolicy`, `PatientPolicy` rules, and the session/CSRF/password/rate-limit configuration.

Accountable roles for this package: **Security / authorization agent** (implementation) and **QA / test agent** (authorization tests). Delegation to separate subagents was attempted and failed (model quota error); the orchestrator followed the same role boundaries directly and states that no separate delegation occurred.

**User-approved decisions (2026-12-14):**

1. **Sanctum stateful mode replaces Bearer tokens.** This supersedes the B1-T1 §6 decision (Sanctum personal-access tokens over JWT). Authentication now rides on the session cookie with CSRF protection; the `php-open-source-saver/jwt-auth` package (deferred in B1-T1) was removed in this package since nothing references it.
2. **30-minute lifetime** for sessions (and, as defense in depth, Sanctum token expiration).
3. **Maximum-security password policy** (see §4).
4. **Self-service password recovery** in addition to administrator-initiated recovery (resolves B1-T1 U15).
5. **Endpoint scope:** login/logout/me + staff-account admin endpoints + `PatientPolicy` rules. Patient CRUD endpoints remain C1 scope.

Scope boundary: no patient CRUD (C1), no audit persistence (B1-T3 — domain events already dispatch from the service layer), no frontend login UI (later frontend story; the API client was made stateful-ready only).

## 1. Authentication transport

- `bootstrap/app.php` registers Sanctum's stateful API middleware (`statefulApi()` + `EnsureFrontendRequestsAreStateful`) and adds `StartSession` and `ValidateCsrfToken` to the `api` group, so SPA requests from stateful domains authenticate via the session cookie and state-changing requests are CSRF-validated. CSRF protection is not disabled anywhere.
- `config/sanctum.php`: `guard => ['web']`, stateful domains from `SANCTUM_STATEFUL_DOMAINS` (defaults cover localhost dev ports; `.env.example` lists the Vite dev origin `localhost:5173`).
- `config/auth.php`: default guard remains `api` (sanctum driver); the `web` session guard performs login/logout.
- Unauthenticated API requests receive `401` JSON (no redirect to a non-existent login page).
- Frontend `frontend/src/api/client.ts` now uses `withCredentials: true` and `withXSRFToken: true`; the Bearer-token interceptor was removed. There is no login UI yet, so no user-visible flow changes in this package.

## 2. Endpoint inventory

All routes are under `/api/v1`. "Auth" = `auth:sanctum` + `active_account` middleware (see §3).

| Method | Path | Auth | Authorization | Notes |
|---|---|---|---|---|
| GET | `/health` | public | — | Liveness only; no patient data. |
| POST | `/login` | public | active account + valid credentials | Rate-limited (`login`, 5/min per email+IP). Generic 401 for wrong password, unknown email, and inactive accounts (no enumeration). Regenerates the session ID on success. |
| POST | `/logout` | auth | any active authenticated user | Invalidates session, regenerates CSRF token. |
| GET | `/user` | auth | any active authenticated user | Returns `{user}` with role + permission names. |
| POST | `/forgot-password` | public | — | Self-service recovery initiation. Always returns the same generic success message (no account enumeration). Rate-limited (`password-reset`, 3/min per email+IP). |
| POST | `/reset-password` | public | valid broker token | Enforces the password policy (§4). Does **not** auto-login; revokes all personal access tokens. Rate-limited (`password-reset`). |
| GET | `/staff-accounts` | auth | `manage_staff_accounts` (`UserPolicy::viewAny`) | Paginated list (50/page), no password hashes. |
| POST | `/staff-accounts` | auth | `manage_staff_accounts` (`UserPolicy::create`, via service) | Creates account in `pending_activation`. Password policy enforced. 201 on success. |
| GET | `/staff-accounts/{user}` | auth | `manage_staff_accounts` (`UserPolicy::view`) | Single account with role + permissions. |
| POST | `/staff-accounts/{user}/activate` | auth | `manage_staff_accounts` (`UserPolicy::activate`) | Service rejects invalid transitions with 422. |
| POST | `/staff-accounts/{user}/deactivate` | auth | `manage_staff_accounts` (`UserPolicy::deactivate`) | Requires `reason`. Self-deactivation and last-administrator guards enforced by the service (422). |
| POST | `/staff-accounts/{user}/suspend` | auth | `manage_staff_accounts` (`UserPolicy::suspend`) | Requires `reason`. |
| POST | `/staff-accounts/{user}/reactivate` | auth | `manage_staff_accounts` (`UserPolicy::reactivate`) | |
| PUT | `/staff-accounts/{user}/role` | auth | `manage_staff_accounts` (`UserPolicy::changeRole`) | Body `role` must be a valid `RoleName`. Last-administrator demotion guard enforced by the service. |
| POST | `/staff-accounts/{user}/password-recovery` | auth | `initiate_password_recovery` (`UserPolicy::initiatePasswordRecovery`) | Administrator-initiated recovery via the existing service/broker. |

Error mapping: `AuthorizationException` → 403, `ValidationException` → 422, unauthenticated → 401, rate-limited → 429 (Laravel defaults, verified by tests).

## 3. Inactive-account enforcement

Three layers, all fail-closed:

1. **Login** rejects `pending_activation`, `suspended`, and `deactivated` accounts with the same generic 401 as wrong credentials.
2. **`User::hasPermissionTo()`** (B1-T1) returns false for inactive or role-less accounts, so every policy check denies them.
3. **`EnsureActiveAccount` middleware** (`active_account` alias, applied to all authenticated API routes) denies requests from sessions whose account is no longer active with 403 and invalidates the session — closing the gap where a session established while active would otherwise survive suspension/deactivation until expiry.

## 4. Session, CSRF, password, and rate-limit configuration

- **Session lifetime:** 30 minutes (`SESSION_LIFETIME`, config default and `.env.example`; pinned in `phpunit.xml` for deterministic tests). `http_only=true`, `same_site=lax`. `SESSION_SECURE_COOKIE` is env-driven (default false for local HTTP); **production behind HTTPS must set it to `true`** — recorded here as a deployment requirement, not defaulted silently.
- **Sanctum token expiration:** 30 minutes (`SANCTUM_TOKEN_EXPIRATION`) as defense in depth; tokens are no longer the transport.
- **CSRF:** `ValidateCsrfToken` runs in the `api` group (stateful mode); the SPA sends the `XSRF-TOKEN` cookie value via `withXSRFToken`. Session ID is regenerated on login; session and CSRF token are regenerated on logout.
- **Password policy** (`App\Modules\IdentityAccess\Support\PasswordPolicy`, single source of truth): minimum 12 characters, mixed case, letters, numbers, symbols, and `uncompromised()` (known-breached corpus check). Applied in staff-account creation and password reset. `uncompromised()` calls an external API at validation time — an accepted runtime dependency of the user-approved maximum-security policy; deployments without outbound internet will fail closed on password set/reset and must be aware of this.
- **Rate limiters** (defined in `AppServiceProvider`, keyed by email+IP): `login` 5/min, `password-reset` 3/min (forgot + reset). These are technical controls against credential stuffing and reset abuse, **not clinic-approved policy values**; they are tunable operational settings.
- **Password-reset URLs** point at the SPA: `ResetPassword::createUrlUsing` builds `{FRONTEND_URL}/reset-password?token=…&email=…` (`config/app.php` `frontend_url`, env `FRONTEND_URL`). The SPA reset page itself is later frontend work.

## 5. PatientPolicy rules

`App\Modules\PatientRegistry\Policies\PatientPolicy` (registered in `AppServiceProvider`) implements the B1-T1 §2 mapping (A1-D01): `viewAny`/`view` → `search_patients`, `create` → `register_patients`, `update` → `update_patient_demographics`. `delete`/`restore`/`forceDelete` always return false — no delete permission exists in the matrix and patient history must be preserved. Only `registration_lead` and `registration_staff` hold patient permissions; administrator, cashier, collection, bench, review, authorization, release, catalog, and auditor roles are all denied. Patient CRUD endpoints are C1 scope; the policy is testable now.

## 6. Unresolved decisions carried forward

Resolved by the 2026-12-14 user decisions: **U5** (password policy — maximum-security rules above; reactivation still restores the previous password unchanged, no forced reset — flagged for the privacy owner if a forced-reset-on-reactivation rule is wanted), **U6** (30-minute lifetime), **U15** (self-service recovery added alongside administrator-initiated).

**Resolved 2026-12-15 by recommended standards** (owner direction; see [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) and [B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md) §7): **U1** amendment eligibility (`result_authorizer`; fail-closed until E4 matrix edit), **U2** authorizer eligibility (permission holder, non-entrant, no sub-scoping), **U3** quarterly access review, **U4** registration_staff change/cancel before collection only, **U7** resolved for C1 (2026-12-15), **U8** separate per-role accounts for multi-duty staff, **U9** review criteria checklist (A1-D06 standard), **U10** `reverse_payments` covers refunds/adjustments, **U11** resolved in C2-T3 (2026-12-15), **U12** joiner approval (operations requests, privacy approves), **U13** dormancy (30-day pending / 90-day inactive), **U14** break-glass (sealed credential, two-person rule), **U16** minimum-necessary read visibility per role, **U17** critical follow-up recorded by `result_release_staff`. Addendum to U5: reactivation forces a password reset — **implemented 2026-12-15** (`ManageStaffAccountService::reactivate()` rotates the credential, revokes tokens, and sends a broker reset link inside the transaction; old password no longer works). Authentication-event auditing also **implemented 2026-12-15** (`auth.login_succeeded`/`auth.login_failed`/`auth.logged_out` audit actions; failed logins for unknown emails write no row and never persist the submitted email — no enumeration oracle). Operational requirements stand: production `SESSION_SECURE_COOKIE=true` behind HTTPS (§4), and the deployment environment must permit the `uncompromised()` outbound check (§4).

## 7. Acceptance-criteria verification

B1-T2 criteria (DEVELOPMENT_PLAN.md §5): *"Protected endpoints deny unauthenticated and unauthorized requests server-side; session and CSRF controls are verified; tests cover allowed and denied access for each sensitive action."*

| Criterion element | Evidence |
|---|---|
| Unauthenticated requests denied server-side | `AuthenticationTest` (logout/user/staff endpoints 401), `StaffAccountAuthorizationTest::test_unauthenticated_requests_to_staff_endpoints_are_denied` (all 9 staff endpoints). |
| Unauthorized requests denied server-side | `StaffAccountAuthorizationTest::test_non_administrator_is_denied_staff_administration` (403, no state change); `PatientPolicyTest` (all non-registration roles denied). |
| Inactive accounts denied | `AuthenticationTest` (pending/suspended/deactivated login 401; suspended session 403 + logout); `PatientPolicyTest::test_inactive_registration_user_is_denied`. |
| Allowed access works per sensitive action | `StaffAccountAuthorizationTest` (administrator list/view/create/activate/suspend/reactivate/deactivate/change-role); `AuthenticationTest::test_active_user_can_log_in_and_access_user_endpoint`; `PatientPolicyTest::test_registration_roles_can_search_view_create_and_update_patients`. |
| Session controls verified | `SanctumAuthConfigurationTest` (30-minute session + token lifetimes, session transport to `/user`); login session regeneration and logout invalidation in `AuthController` (logout asserted via `assertGuest`). |
| CSRF controls verified | `ValidateCsrfToken` in the api group + Sanctum stateful middleware (`bootstrap/app.php`); SPA client sends XSRF token (`withXSRFToken`). Note: Laravel's test client bypasses CSRF by default, so CSRF is verified by configuration inspection, not by a failing-request test — recorded honestly rather than claimed as test-proven. |
| Password policy enforced | `StaffAccountAuthorizationTest::test_weak_password_is_rejected_on_staff_creation`; `PasswordRecoveryTest::test_reset_password_rejects_weak_password`. |
| Self-service recovery without enumeration | `PasswordRecoveryTest` (identical generic response for existing/unknown emails; reset changes password, revokes tokens, does not auto-login; invalid token rejected). |
| Rate limiting on sensitive entry points | `AuthenticationTest::test_login_is_rate_limited` (429 after 5/min); `PasswordRecoveryTest::test_forgot_password_is_rate_limited` (429 after 3/min). |
| Tests fail without the change | New tests assert endpoints, middleware, policies, and config that did not exist before B1-T2 (baseline suite: 33 tests; after: 65). The pre-existing Bearer-token test in `SanctumAuthConfigurationTest` was updated to session transport as part of this package. |

Test evidence (run from `backend/`, 2026-12-14): `php artisan test` → **65 passed (399 assertions)**. `php artisan route:list --path=api/v1` shows 15 routes (health, 5 auth, 9 staff-account).

## 8. Residual risks

- **CSRF verified by configuration, not by a negative test** (see §7). A browser-level check belongs with the frontend login story.
- **`uncompromised()` outbound dependency:** password set/reset fails closed without internet access to the breached-corpus API (§4).
- **Session cookie settings in production** depend on deployment env (`SESSION_SECURE_COOKIE`, `SANCTUM_STATEFUL_DOMAINS`, `FRONTEND_URL`) — must be set per environment (§4, §6).
- **Service-layer password bypass:** `ManageStaffAccountService::createStaffAccount` accepts a raw password string; the policy is enforced at the HTTP boundary. Direct service callers (seeders, future jobs) bypass it — acceptable for now, noted for B1-T3/future hardening.
- **Rate-limit values are technical defaults**, not clinic-approved policy (§4).
