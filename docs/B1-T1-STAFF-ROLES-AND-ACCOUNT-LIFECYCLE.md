# B1-T1 — Staff Roles and Account Lifecycle

## Status and use

This document is the canonical record for work package **B1-T1: Define staff roles and account lifecycle** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B1). It defines the versioned role/permission matrix, its persistence, the staff-account lifecycle rules, and the Sanctum-over-JWT authentication decision for the IdentityAccess module (`App\Modules\IdentityAccess`, per [A2-T1-MODULE-BOUNDARIES-AND-CONVENTIONS.md](./A2-T1-MODULE-BOUNDARIES-AND-CONVENTIONS.md) §2.1).

Accountable role for this package: **Security / authorization agent** (with clinical workflow reviewer input on role duties). This document implements only policy already approved in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (A1-D01, A1-D02, A1-D04, A1-D05, A1-D06, A1-D09, A1-D10) and story B1. Where A1 does not name the eligible role or value, the decision is recorded below as **unresolved** — it is not defaulted or invented here.

**Confirmed design decisions (user-approved 2026-12-11):**

1. The matrix is defined as versioned code **and** persisted (roles/permissions tables, one primary role per user, account status), with account-lifecycle operations in an application service + policy. Route/controller enforcement is **B1-T2** (out of scope); audit-event persistence is **B1-T3** (out of scope — lifecycle operations dispatch domain events so B1-T3 can attach audit persistence without redesign; see §5).
2. Exactly **one primary role** per staff account.
3. **Administrator** manages accounts/roles only; **no implicit clinical/cashier permissions** (no superuser).
4. **Sanctum replaces JWT** (see §6). The `php-open-source-saver/jwt-auth` composer package is **not** removed in this package; dependency removal is a follow-up.

Scope boundary: no HTTP routes/controllers for account administration (B1-T2), no audit-event table or persistence (B1-T3), no `PatientPolicy` rule implementation (C1/B1-T2 — only its `User` import namespace was updated), no new composer packages.

## 1. Role/permission matrix (versioned code + persisted)

The matrix is defined in code as PHP 8.2 backed enums — `App\Modules\IdentityAccess\Enums\RoleName` and `PermissionName` — and persisted by `Database\Seeders\RolePermissionSeeder` (idempotent `updateOrCreate` + `sync`). The enums are the source of truth; the database is a materialization of them. **11 roles, 29 permissions** (28 assigned + 1 reserved).

| Role (`name`) | Permissions |
|---|---|
| `administrator` | `manage_staff_accounts`, `manage_roles_and_permissions`, `initiate_password_recovery`, `review_access` |
| `registration_lead` | `search_patients`, `register_patients`, `update_patient_demographics`, `merge_patients`, `check_in_visits`, `place_orders`, `change_orders`, `cancel_orders` |
| `registration_staff` | `search_patients`, `register_patients`, `update_patient_demographics`, `check_in_visits`, `place_orders` |
| `cashier` | `post_payments`, `reverse_payments` |
| `collection_staff` | `collect_specimens`, `receive_specimens`, `reject_specimens`, `recollect_specimens` |
| `bench_staff` | `enter_results` |
| `result_reviewer` | `review_results` |
| `result_authorizer` | `authorize_results` |
| `result_release_staff` | `release_results`, `deliver_results`, `record_critical_result_follow_up` |
| `catalog_administrator` | `manage_catalog`, `enable_clinical_metadata` |
| `auditor` | `view_audit_events`, `view_operational_reports`, `review_access` |

Notes:

- **Administrator has no clinical, cashier, collection, result, or catalog permissions.** Account/role administration only (confirmed decision 3). There is no superuser bypass anywhere in the matrix.
- **Entry vs. authorization separation (A1-D06):** `enter_results` (bench_staff) and `authorize_results` (result_authorizer) are distinct permissions held by distinct roles; no role holds both. This makes the A1-D06 self-authorization prohibition enforceable in E2 (the entering actor cannot hold the authorizing permission for their own entries).
- **`amend_results` is reserved:** the permission exists in the enum and is seeded, but is assigned to **no role** (fail-closed). A1-D06 requires a distinct amendment permission but does not name which roles may amend; assigning it now would invent clinic policy. See unresolved decision U1 in §7.
- **Auditor** is justified by A1-D10 (periodic access review, append-only audit visibility) and ARCHITECTURE.md §9: read-only audit/report visibility plus `review_access`, no mutation permissions.
- `review_access` is held by both `administrator` (account administration oversight) and `auditor` (independent review). The cadence and process are unresolved (U3).

## 2. Sensitive-action → authorized-role mapping

Every sensitive action named in A1-D01/D02/D04/D06/D09 and story B1 maps to a named permission and authorized role(s):

| Sensitive action | Permission | Authorized role(s) | Source |
|---|---|---|---|
| Search patients by approved identifiers | `search_patients` | registration_lead, registration_staff | A1-D01 |
| Register a patient | `register_patients` | registration_lead, registration_staff | A1-D01, B1 |
| Update patient demographics | `update_patient_demographics` | registration_lead, registration_staff | A1-D01 |
| Merge duplicate patient records | `merge_patients` | **registration_lead only** | A1-D01 ("Registration Lead permission") |
| Check in a visit | `check_in_visits` | registration_lead, registration_staff | A1-D02 |
| Place an order | `place_orders` | registration_lead, registration_staff | A1-D02 ("only authorized ordering staff") |
| Change an order | `change_orders` | **registration_lead only** | A1-D02 (see note) |
| Cancel an order | `cancel_orders` | **registration_lead only** | A1-D02 (see note) |
| Post a payment | `post_payments` | cashier | A1-D04 ("only cashier-permissioned staff") |
| Reverse a payment | `reverse_payments` | cashier | A1-D04 |
| Collect a specimen | `collect_specimens` | collection_staff | A1-D05, B1 |
| Receive a specimen | `receive_specimens` | collection_staff | A1-D05 |
| Reject a specimen | `reject_specimens` | collection_staff | A1-D05 |
| Recollect a specimen | `recollect_specimens` | collection_staff | A1-D05 |
| Enter a result | `enter_results` | bench_staff | A1-D06 (distinct permission) |
| Review a result | `review_results` | result_reviewer | A1-D06 (distinct permission) |
| Authorize a result | `authorize_results` | result_authorizer | A1-D06 ("only eligible authorized roles" — eligibility specifics unresolved, U2) |
| Release a result for handover | `release_results` | result_release_staff | A1-D06, A1-D09 |
| Amend a released result | `amend_results` | **none — reserved** | A1-D06 (eligible roles unresolved, U1) |
| Deliver / hand over a result | `deliver_results` | result_release_staff | A1-D09 |
| Record critical-result follow-up | `record_critical_result_follow_up` | result_release_staff | A1-D08, A1-D09 |
| Manage catalog definitions | `manage_catalog` | catalog_administrator | B1 (catalog administration) |
| Enable clinical metadata | `enable_clinical_metadata` | catalog_administrator | A1-D07 gate (values gated; permission exists, values do not) |
| Create/activate/deactivate/suspend/reactivate staff accounts; assign roles | `manage_staff_accounts` | administrator | B1, ARCHITECTURE.md §9 |
| Manage role/permission definitions | `manage_roles_and_permissions` | administrator | B1 |
| Initiate password recovery for a staff account | `initiate_password_recovery` | administrator | ARCHITECTURE.md §9 |
| Periodic access review | `review_access` | administrator, auditor | A1-D10 (cadence unresolved, U3) |
| View audit events | `view_audit_events` | auditor | A1-D10 |
| View operational reports | `view_operational_reports` | auditor | A1-D10, B1 |

Note on order change/cancel: A1-D02 requires "authorized ordering staff" and a recorded reason + audit event for changes after specimen collection. This package restricts `change_orders`/`cancel_orders` to registration_lead as the conservative least-privilege reading; whether registration_staff may also change/cancel (e.g. before collection) is recorded as unresolved decision U4 for the clinic operations owner. The permission split exists either way, so the decision can be changed by matrix edit + reseed without schema change.

## 3. Persistence

Migrations (owned by IdentityAccess per A2-T1 §3; files stay in `database/migrations/`):

- `2026_12_11_030000_create_roles_and_permissions_tables.php` — `roles` (`id`, unique `name`, `label`, timestamps), `permissions` (same shape), `role_permission` pivot (`role_id` FK cascade-on-delete, `permission_id` FK cascade-on-delete, unique pair, timestamps).
- `2026_12_11_030001_add_role_and_account_status_to_users_table.php` — `users.role_id` (nullable FK to `roles`, **restrictOnDelete** so a role in use cannot be deleted), `users.account_status` (string, default `pending_activation`), `users.activated_at`, `users.deactivated_at` (nullable timestamps).

**Account status values** (`App\Modules\IdentityAccess\Enums\AccountStatus`): `pending_activation` (created, cannot sign in), `active` (may authenticate and act within role permissions), `suspended` (temporarily blocked; record/history preserved; reactivatable), `deactivated` (administratively disabled; record preserved; reactivatable). There is deliberately **no deleted state**: deactivation never deletes the record (A1-D01/A1-D10 history preservation).

**Nullable `role_id`:** existing rows (e.g. the seeded Test User before this package) have no role. `role_id` is therefore nullable during transition; accounts created through `ManageStaffAccountService` always receive a role, and a user without a role holds **no permissions** (fail-closed, tested). `DatabaseSeeder` assigns the Test User the `administrator` role explicitly and activates the account, preserving the previous test-user behavior (same name/email/password) while making its privileges explicit.

## 4. User model relocation

`App\Models\User` → `App\Modules\IdentityAccess\Models\User` (per A2-T1 §2.1/§6), via `git mv`. Changes in the same package, per the A2-T1 path:

- `config/auth.php`: `AUTH_MODEL` default → `App\Modules\IdentityAccess\Models\User`; `api` guard driver default → `sanctum` (see §6).
- `database/factories/UserFactory.php`: `@extends` docblock updated; explicit `$model` property (required because the model no longer lives under `App\Models`, so Laravel's factory-name resolution cannot infer it); defaults now set `role_id` (first seeded role, if any), `account_status = active`, `activated_at = now()`.
- `database/seeders/DatabaseSeeder.php`: calls `RolePermissionSeeder`, then creates/updates the Test User as an active administrator.
- `App\Modules\PatientRegistry\Policies\PatientPolicy`: `use` import updated to the new namespace only (no rule changes — that is C1/B1-T2 work).
- `User::newFactory()` added (mirroring `Patient::newFactory()`) so `User::factory()` resolves `Database\Factories\UserFactory`.

The model now uses Sanctum's `HasApiTokens`, drops `JWTSubject` and both JWT claim methods (the old `getJWTCustomClaims()` read a non-existent `$this->role` attribute), and adds: `role()` relationship, `hasRole()`, `hasPermissionTo()` (fail-closed for inactive/role-less accounts), a `can()` override delegating permission-name abilities to the matrix, and account-status helpers (`isActive()`, `isSuspended()`, `isDeactivated()`, `isPendingActivation()`).

## 5. Account lifecycle service + policy

`App\Modules\IdentityAccess\Services\ManageStaffAccountService` implements the lifecycle; `App\Modules\IdentityAccess\Policies\UserPolicy` expresses who may administer accounts (registered for the `User` model in `AppServiceProvider::boot()` via `Gate::policy`).

Operations: `createStaffAccount` (creates in `pending_activation` with a primary role), `activate`, `deactivate`, `suspend`, `reactivate`, `assignRole`, `initiatePasswordRecovery` (Laravel's password broker — no custom token system).

Rules enforced server-side in the service + policy:

- Only an **active** account holding `manage_staff_accounts` (i.e. the administrator role) may perform lifecycle operations; password-recovery initiation additionally requires `initiate_password_recovery`. Inactive administrators hold no permissions and are blocked.
- An administrator **cannot deactivate or suspend their own account**.
- The **last active administrator cannot be deactivated, suspended, or demoted** (lockout prevention; demotion of the sole administrator is blocked, and the deactivation guard counts active administrators).
- **Deactivation/suspension never deletes the record** and revokes the subject's Sanctum tokens (`tokens()->delete()`), so existing sessions/tokens stop working immediately.
- Invalid transitions (e.g. activating an already-active account, suspending a non-active account) throw `ValidationException` — explicit conflicts, never silent overwrites (A2-T1 §5 rule 6). Unauthorized actors throw `AuthorizationException`.

**Audit hook for B1-T3:** each successful operation dispatches exactly one domain event carrying actor + subject (`StaffAccountCreated`, `StaffAccountActivated`, `StaffAccountDeactivated`, `StaffAccountSuspended`, `StaffAccountReactivated`, `StaffRoleChanged`, `PasswordRecoveryInitiated` under `App\Modules\IdentityAccess\Events`). B1-T3 persists append-only audit events by listening to these events; no audit table is written in B1-T1 and no redesign is needed.

Controllers/routes are intentionally absent (B1-T2 wires HTTP and maps `AuthorizationException`/`ValidationException` to responses).

## 6. Sanctum-over-JWT decision record

**Decision (user-directed, 2026-12-11):** Sanctum replaces JWT as the API authentication mechanism.

- `config/auth.php`: `api` guard driver default `jwt` → `sanctum`; the JWT-only `hash => false` option removed.
- `User` no longer implements `JWTSubject`; JWT claim methods removed; `HasApiTokens` added.
- `config/jwt.php` deleted; JWT variables removed from `backend/.env.example`. (The gitignored local `backend/.env` still contains JWT variables; they are now inert and can be removed locally at leisure.)
- The `php-open-source-saver/jwt-auth` composer package is **not** removed in this package (per confirmed decision 4); removal is a follow-up once nothing references it.
- **Frontend verification:** `frontend/src/api/client.ts` sends `Authorization: Bearer <token>` from session storage — exactly what Sanctum expects — so **no frontend change is needed**. (No login flow exists in the SPA yet; token issuance endpoints are B1-T2 work.)
- `routes/api.php` already guarded `/v1/user` with `auth:sanctum`; it now matches the guard default.

## 7. Unresolved policy decisions

These are recorded, not defaulted. Each names the accountable owner role, affected stories, and a target resolution point. The matrix is structured so resolving any of them is a matrix edit + reseed (or, for U5/U6/U15, a B1-T2 configuration decision; for U8/U12–U14, an operational procedure), not a schema redesign. U1–U7 were recorded by the security/authorization role; U8–U17 were added by the clinical workflow review (§9, 2026-12-11) and the target-resolution-point column was added at the same time.

**Resolution (2026-12-15):** The project owner directed that all open decisions be resolved by applying global/recommended standards (see [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md), "Recommended standards applied"). U1–U17 are resolved as follows; where a standard needs code not yet built, the owning package and gate are named and current fail-closed behavior stands until it lands. U5/U6/U15 were already resolved 2026-12-14 in B1-T2 (see [B1-T2-AUTHENTICATION-AND-AUTHORIZATION.md](./B1-T2-AUTHENTICATION-AND-AUTHORIZATION.md) §6); U7 was resolved 2026-12-15 for C1; U11 was resolved 2026-12-15 in C2-T3.

| ID | Resolution (recommended standard, approved 2026-12-15) | Owning package / gate |
|---|---|---|
| U1 | `amend_results` assigned to `result_authorizer`; entrant may never amend their own released result; amendment requires reason + re-authorization by a non-entrant (A1-D06 standard). Permission stays unassigned in code until the E4 matrix edit + reseed — fail-closed meanwhile. | E4 (E4-T1) |
| U2 | Eligible authorizer = `authorize_results` holder (`result_authorizer`) who is not the entrant; no examination-type sub-scoping at launch. | E2 (E2-T1) |
| U3 | Quarterly access review by administrator + auditor, evidenced in the audit log. | B1 operations; before production |
| U4 | `registration_staff` may change/cancel orders before specimen collection only (reason + audit); after collection, registration_lead only. Matrix edit at C3. | C3 |
| U5 | Resolved 2026-12-14 (B1-T2 maximum-security policy). Addendum 2026-12-15: **reactivation forces a password reset** — code change owned by B1 hardening (current `reactivate()` restores the previous password). | B1 hardening |
| U6 | Resolved 2026-12-14 (30-minute session/token lifetime, B1-T2). | Done |
| U7 | Resolved 2026-12-15 for C1 (system patient ID, visit number, exact name + DOB; see A1-D01). | Done (C1-T1) |
| U8 | One primary role per account stands; multi-duty staff hold separate per-role accounts (`firstname.lastname.<role>`), never shared credentials; temporary cover = time-boxed second account approved by clinic operations. | B1 operations; before production |
| U9 | Review criteria checklist per A1-D06 standard (value present/plausible, reference snapshot present or flagged, specimen state valid, no unresolved flags, decision + reason recorded). | E2 (E2-T1) |
| U10 | `reverse_payments` covers reversals, refunds, and adjustments as new auditable transactions; no separate permission at launch. | C4 (C4-T1) |
| U11 | Resolved 2026-12-15 in C2-T3 (see resolution row below). | Done |
| U12 | Clinic operations requests, privacy owner approves, administrator provisions on that approval; evidence in audit reason. | B1 operations; before production provisioning |
| U13 | `pending_activation` expires after 30 days unactivated; 90 days without sign-in flags for quarterly review, suspend if unconfirmed. | B1/F3 operations |
| U14 | Sealed break-glass administrator credential, two-person rule (clinic operations + privacy owner); use audited, reviewed within 24 h, rotated after use. | B1/F3 operations; before production |
| U15 | Resolved 2026-12-14 (self-service recovery added alongside administrator-initiated, B1-T2). | Done |
| U16 | Minimum-necessary read visibility per role (see A1-T2 standards table). | D1/D3/E1/E3 |
| U17 | Confirmed: `result_release_staff` records critical follow-up; 30-min/2-h escalation ladder per A1-D08 standard. | E4 (E4-T1) |

| ID | Question | Why it matters | Decision owner (role) | Affected stories | Target resolution point |
|---|---|---|---|---|---|
| U1 | Which roles may **amend** released results (`amend_results`)? | A1-D06 requires a distinct amendment permission; the permission exists but is assigned to no role (fail-closed) until eligibility is decided. | Laboratory director / quality lead | E2, E3, E4 | Before E4 build (E4-T1); amendment stays fail-closed until then |
| U2 | Who is an **eligible authorizer** beyond holding `authorize_results` (qualifications, scope by examination type)? | A1-D06 says "only eligible authorized roles" without naming them; this package creates the distinct authorizer role/permission but eligibility criteria are clinic policy. | Laboratory director / quality lead | E2 | Before E2 build (E2-T1) |
| U3 | **Access-review cadence** and process for `review_access` (A1-D10: "cadence set by privacy owner before production"). | Periodic review is required; without a cadence the control cannot be scheduled or evidenced. | Privacy / compliance owner | B1, production readiness | Before production deployment (A1-D10) |
| U4 | May `registration_staff` **change/cancel orders** (e.g. before collection), or is that registration_lead-only? | A1-D02 names "authorized ordering staff" without splitting place vs. change/cancel; this package conservatively restricts change/cancel to registration_lead. Until decided, registration_staff cannot correct their own pre-collection orders and the lead is a bottleneck. | Clinic operations / laboratory lead | C3 | Before C3 build |
| U5 | **Password policy specifics** (length/complexity/expiry, lockout) for staff accounts, including whether **reactivation forces a password reset**. | ARCHITECTURE.md §9 requires password recovery (implemented via Laravel broker); strength/expiry values are not in A1 decisions and must not be invented. B1-T2 owns session/password configuration. Reactivation currently restores the previous password unchanged. | Privacy / compliance owner with technical lead | B1-T2 | Before B1-T2 completion; values confirmed before production |
| U6 | **Token lifetime / abilities** for Sanctum personal access tokens (expiry, per-token scopes). | `config/sanctum.php` currently has no expiry (`'expiration' => null`, tokens never expire); setting one is a security-policy value for B1-T2 to confirm with the privacy owner. Relevant on shared clinic workstations. | Privacy / compliance owner | B1-T2 | Before B1-T2 token issuance; confirmed before production |
| U7 | Exact **searchable identifier list** for patient search (A1-D01 gated value). | Determines which identifiers `search_patients` may use; the permission exists, the identifier list does not yet. | Clinic operations / privacy owner | C1 | Before C1 build (A1-D01) |
| U8 | **Multi-duty staff:** one primary role per account means a person covering several duties (e.g. registration + cashier, bench + review across shifts) needs a separate account per role. Is that the clinic's staffing model, and what is the procedure (account naming, credential handling, recovery) for multi-duty staff? | Undocumented, this either blocks normal small-clinic staffing or pressures staff into credential sharing, which destroys the per-actor attribution A1-D03/A1-D06 require (one human, several user IDs; or several humans, one ID). Role change (`assignRole`) replaces the role wholesale and cannot express simultaneous or temporary cover duties. | Clinic operations / laboratory lead, with privacy owner | B1, all workflow stories | Before B1-T2 account-administration UX is finalized; confirmed before production |
| U9 | **Review criteria checklist** for result review (A1-D06 gated value: "supplied by laboratory director/quality lead before E2 build"). | Reviewers cannot apply consistent criteria that do not exist; E2 must not hard-code invented criteria. Not defaulted in B1-T1 code, but was missing from this register. | Laboratory director / quality lead | E2 | Before E2 build (E2-T1) |
| U10 | Does **`reverse_payments`** also cover refunds/adjustments (A1-D04: cancellations/adjustments/refunds/reversals are new auditable transactions), or is a distinct permission required? | A1-D04 names only post/reverse for cashier-permissioned staff; refunds are financially sensitive and may need separate authority or limits. The matrix currently has only `post_payments`/`reverse_payments`. | Clinic finance / operations | C4 | Before C4 build (C4-T1) |
| U11 | Who may **enable clinical metadata** (`enable_clinical_metadata`, currently catalog_administrator only), and what recorded laboratory-lead approval (source, approver, effective dates per A1-D07) must accompany enabling? | A1-D07 gates the values, not just the permission: permission alone must not be able to activate unapproved reference intervals/thresholds. | Laboratory lead | C2, E1 | Before C2/E1 activation (C2-T3) |
| U11 (resolved 2026-12-15) | **Resolution:** owner confirmed the enabler model — Laboratory Lead primary approver; interim Clinical Governance Lead / Medical Director / designated Product Owner with documented clinical delegation. The `enable_clinical_metadata` permission (catalog_administrator) gates the approval action, and every approval requires a recorded source, approver identity + role label, and effective dates (system-enforced; permission alone cannot enable a value). Implemented in C2-T3; see [C2-T3-CLINICAL-METADATA-GATE.md](./C2-T3-CLINICAL-METADATA-GATE.md). Clinical values remain gated on laboratory-lead supply (A1-D07). | — | — | — | Resolved |
| U12 | **Account provisioning approval (joiner):** who requests and who approves creation/activation of a staff account, and what evidence is recorded? | The service requires an administrator actor, but the organizational approval step (clinic manager/HR authorization) is undefined; without it, account creation authority rests solely with the administrator role. | Clinic operations / privacy owner | B1, production readiness | Before production account provisioning (B1-T2 admin UX) |
| U13 | **Dormant accounts:** expiry/review rule for `pending_activation` accounts that are never activated, and for active accounts with no recent sign-in. | No dormant state or last-activity tracking exists; stale active accounts are a standing least-privilege risk (A1-D10). The U3 access-review cadence does not by itself define dormancy triggers. | Privacy / compliance owner | B1, production readiness | Before production deployment (with U3) |
| U14 | **Break-glass access:** emergency procedure when the sole active administrator is unavailable, compromised, or has left, given the self-deactivation and last-administrator guards. | The lockout guards are correct fail-safes but can lock the clinic out of account administration; ARCHITECTURE.md §9 requires incident handling to be defined. No emergency path is documented. | Privacy / compliance owner with technical/operations lead | B1, F3, production readiness | Before production deployment |
| U15 | **Password-recovery initiation model:** administrator-initiated only (current `UserPolicy`/`ManageStaffAccountService` behaviour), or self-service recovery with administrator approval? Who covers out-of-hours lockouts? | Currently only an administrator holding `initiate_password_recovery` can start recovery for another account; staff have no self-service path. ARCHITECTURE.md §9 requires password recovery to be defined, not just implemented. | Privacy / compliance owner with clinic operations | B1-T2 | Before B1-T2 build |
| U16 | **Read/worklist visibility per role:** which patient/visit/order details may collection, bench, review, authorization, and release roles view (minimum necessary, A1-D10)? | Identity confirmation at collection (A1-D05) and at handover (A1-D09) presupposes those roles can see visit/patient identity details, but B1-T1 grants no patient-view permission to collection/bench/release roles. D1/D3/E1/E3 must define this explicitly rather than inheriting broad access. | Laboratory lead / clinic operations, with privacy owner | D1, D3, E1, E3 | Before D1/D3/E1/E3 builds respectively |
| U17 | Who may **record and escalate critical-result follow-up** (currently `record_critical_result_follow_up` assigned to result_release_staff)? | A1-D08 defines the follow-up workflow but does not name the recording role; the assignment to release staff is a B1-T1 interpretation to confirm, including who owns escalation when contact fails. | Laboratory director / clinical governance | E4 | Before E4 build (E4-T1) |

## 8. Acceptance-criteria verification

B1-T1 criteria (DEVELOPMENT_PLAN.md §5): *"Clinic-approved roles map to explicit permissions and account lifecycle rules; sensitive actions have named authorized roles; unresolved policy choices are recorded, not defaulted."*

| Criterion element | Evidence |
|---|---|
| Roles map to explicit permissions | §1 matrix; `RoleName::permissions()` + `PermissionName` enums; `RolePermissionSeeder`; `RolePermissionMatrixTest` (seeded matrix matches enums exactly; seeder idempotent). |
| Account lifecycle rules defined and enforced | §3 statuses + §5 service/policy; `StaffAccountLifecycleTest` (create/activate/assign, suspend/reactivate, deactivate preserves record + revokes tokens, self-deactivation blocked, last-admin demotion blocked — the last-admin *deactivation* guard is not directly reachable because self-deactivation is blocked first and a deactivated peer is unauthorized, so lockout prevention is asserted indirectly; see F-07 in §9 — non-admin/inactive actors blocked, password recovery via broker, suspend/deactivate require a non-empty reason per F-09). |
| Sensitive actions have named authorized roles | §2 mapping table (A1-D01/D02/D04/D06/D09 + B1); `test_permission_checks_allow_and_deny_by_role`. |
| Entry/authorization separation (A1-D06) | Distinct `enter_results`/`authorize_results` permissions and roles; `test_entry_and_authorization_permissions_are_distinct` + unit test `test_no_role_holds_both_entry_and_authorization`. |
| Administrator has no implicit clinical/cashier permissions | §1; `test_administrator_has_no_clinical_cashier_or_catalog_permissions` + unit test. |
| Every permission assigned or explicitly reserved | `amend_results` reserved (U1); `test_every_permission_is_assigned_to_at_least_one_role_or_documented_as_reserved`. |
| Sanctum replaces JWT; SPA unaffected | §6; `SanctumAuthConfigurationTest` (guard driver, provider model, no `JWTSubject`, token authenticates `/api/v1/user`, unauthenticated denied); `frontend/src/api/client.ts` verified Bearer-only. |
| Unresolved policy choices recorded, not defaulted | §7 (U1–U17 after clinical review) with owner roles, affected stories, and target resolution points. |
| Tests fail without the change | New tests assert seeded tables, enums, lifecycle service, and Sanctum config that did not exist before B1-T1 (baseline suite: 4 tests; after: 33). |

Test evidence (run from `backend/`, re-verified 2026-12-11 after F-06/F-07/F-09 fixes): `php artisan test --filter=IdentityAccess` → **29 passed** (224 assertions); full suite `php artisan test` → **33 passed** (230 assertions). `php artisan migrate:fresh --seed` verified on the local dev sqlite DB (11 roles, 29 permissions, Test User as active administrator).

## 9. Clinical workflow review (2026-12-11)

**Reviewer role:** Clinical workflow reviewer (accountable role per DEVELOPMENT_PLAN.md §5, B1-T1 row). **Date:** 2026-12-11. **Scope:** traceability of every sensitive action in A1-D01/D02/D04/D05/D06/D09 and story B1 duties against §1–§2 and the seeded matrix; workflow separation across the registration → cashier → collection → bench → review → authorize → release handoffs; account lifecycle against joiner/mover/leaver operations; audit of §7 unresolved decisions; fail-closed check on `amend_results`. **Evidence read:** this document; `backend/app/Modules/IdentityAccess/` (enums, models, `UserPolicy`, `ManageStaffAccountService`, 7 events); migrations `2026_12_11_030000`/`030001`; `RolePermissionSeeder`; `DatabaseSeeder`; `UserFactory`; `config/auth.php`, `config/sanctum.php`; `routes/api.php`; `AppServiceProvider`; tests under `backend/tests/{Feature,Unit}/Modules/IdentityAccess/` (re-run 2026-12-11: 28 passed, 220 assertions); A1-T2 register; ARCHITECTURE.md §5/§7/§9; DEVELOPMENT_PLAN.md §4 story B1 and §5 B1-T1 row. This review does not replace clinic stakeholder sign-off and invents no clinic policy, thresholds, or eligibility rules.

### 9.1 Operational journey trace (ARCHITECTURE.md §5)

| Step | Accountable role(s) in matrix | Attribution / handoff check |
|---|---|---|
| Check-in / search / register (A1-D01) | registration_lead, registration_staff (`search_patients`, `register_patients`, `check_in_visits`) | Merge is registration_lead-only per A1-D01. Searchable identifier list gated (U7) — permission exists, values do not. OK. |
| Order (A1-D02) | registration_lead, registration_staff (`place_orders`); change/cancel registration_lead-only | A1-D02 requires reason + audit for post-collection changes; enforcement is C3/B2-T2, not B1-T1. Conservative restriction recorded as U4. OK with U4. |
| Payment (A1-D04) | cashier (`post_payments`, `reverse_payments`) | Payment state separate from laboratory state; no payment permission leaks into clinical roles. Refund/adjustment scope unresolved (U10). OK with U10. |
| Collect / receive / reject / recollect (A1-D05) | collection_staff (all four permissions) | Collection and receipt are distinct permissions/events per A1-D05. Identity-check visibility for collection role is U16. OK with U16. |
| Enter results (A1-D06) | bench_staff (`enter_results`) | Entry alone cannot release (E1). OK. |
| Review (A1-D06) | result_reviewer (`review_results`) | Review criteria gated (U9, added by this review). OK with U9. |
| Authorize (A1-D06) | result_authorizer (`authorize_results`) | Self-authorization prohibited by permission separation; eligibility criteria gated (U2). OK with U2. |
| Release / deliver / critical follow-up (A1-D09, A1-D08) | result_release_staff (`release_results`, `deliver_results`, `record_critical_result_follow_up`) | Release only for eligible authorized results is E3 enforcement. Critical-follow-up role assignment to confirm (U17). OK with U17. |
| Amend (A1-D06) | **none** (`amend_results` reserved) | Fail-closed; correctly gated as U1. See F-01. |
| Catalog / clinical metadata (B1, A1-D07) | catalog_administrator (`manage_catalog`, `enable_clinical_metadata`) | Values gated by A1-D07; enabling authority/approval record resolved in C2-T3 (U11 resolution above). OK. |
| Administration / audit (B1, A1-D10) | administrator (account admin only); auditor (read-only) | No superuser. `review_access` cadence gated (U3). OK. |

No silent gaps: every sensitive action above has a named role except amendment, which is deliberately fail-closed (U1). No unintended overlaps: no role holds both `enter_results` and `authorize_results` (verified in `RoleName::permissions()` and `RolePermissionMatrixUnitTest::test_no_role_holds_both_entry_and_authorization`); administrator holds no clinical/cashier/catalog permissions.

### 9.2 Findings

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| F-01 | observation | `amend_results` fail-closed handling is correct and complete: seeded, assigned to no role, documented as reserved in §1/§2, gated as U1, and enforced by tests. No other permission is seeded-but-unassigned, and no role has zero permissions (auditor is read-only by design, A1-D10). | `PermissionName::reserved()` returns `[AmendResults]`; `RoleName::permissions()` assigns it nowhere; `RolePermissionMatrixTest::test_every_permission_is_assigned_to_at_least_one_role_or_documented_as_reserved` and unit `test_amend_results_is_reserved_and_unassigned` pass. |
| F-02 | major | **One-role-per-account operational consequence is undocumented.** A person covering multiple duties needs a separate account per role; the document states the model (§"Confirmed design decisions" 2, §3) but never addresses multi-duty staffing, credential handling, or attribution across a person's accounts. `assignRole` replaces the role wholesale, so temporary cover (e.g. cashier covering registration) cannot be expressed without losing the original role. | `ManageStaffAccountService::assignRole()` overwrites `role_id`; no multi-account or cover-duty procedure in §3/§5. Recorded as U8. |
| F-03 | major | **§7 was missing the A1-D06 review-criteria gate.** A1-D06 requires the checklist "before E2 build"; B1-T1 code correctly does not default it, but §7 did not record it, so E2 could proceed without noticing the gate. | A1-T2 register A1-D06; §7 before this review (U1–U7 only). Recorded as U9. |
| F-04 | major | **§7 lacked target resolution points** (DEVELOPMENT_PLAN.md §4 A1 requires "owner, and target resolution point"). U1–U7 named owners and stories but no resolution point, so gates could drift past their build stories. | §7 before this review; A1 acceptance criteria. Column added; U1 corrected to E4 (amendment is E4-T1/E4-T2 scope, not E2/E3). |
| F-05 | minor | **Status-line policy list omitted A1-D05** although §2 maps collection/receipt/rejection/recollection to A1-D05 and the enums cite it. Documentation inconsistency only; no code impact. | Status paragraph vs §2 table; `PermissionName` specimen block comment. Corrected in this review. |
| F-06 | minor | **§8 test-evidence counts are stale.** §8 claims "28 passed" for IdentityAccess and "32 passed (226 assertions)" full suite; re-run on 2026-12-11 gives 28 passed (220 assertions) for IdentityAccess. The full-suite figure was not re-verified in this review. | `php artisan test --filter=IdentityAccess` (backend/, XDEBUG_MODE=off): 28 passed, 220 assertions. Routed to security role to correct §8. |
| F-07 | minor | **§8 overstates the last-administrator test.** `test_last_active_administrator_cannot_be_deactivated` does not exercise the deactivation guard on the sole administrator (the guard is unreachable via deactivation because self-deactivation is blocked first and a deactivated peer is unauthorized); it asserts lockout prevention indirectly. The demotion guard is directly tested. §8 wording should be narrowed. | `StaffAccountLifecycleTest::test_last_active_administrator_cannot_be_deactivated` (comment acknowledges the indirect path); `ManageStaffAccountService::guardNotLastActiveAdministrator()`. Routed to security role. |
| F-08 | minor | **Reactivation restores the previous password unchanged** and does not clear `deactivated_at` semantics beyond nulling it; no forced reset on reactivation. For a leaver returning or a compromised account, credential freshness is a policy question, not a code default to assume. | `ManageStaffAccountService::reactivate()`; no password-reset dispatch. Folded into U5. |
| F-09 | minor | **Suspend/deactivate accept an optional free-text reason** (`string $reason = ''`) with no requirement that it be non-empty, and the reason is carried only on the domain event (no persistence until B1-T3). A1-D03 requires actor/timestamp/reason for exceptional transitions; until B1-T3 lands, reasons are not durably recorded. Acceptable for B1-T1 scope, but B1-T2/B1-T3 must require and persist them. | `ManageStaffAccountService::deactivate()/suspend()` signatures; `StaffAccountDeactivated`/`StaffAccountSuspended` events. |
| F-10 | observation | **Joiner approval, dormant accounts, and break-glass access are undefined operationally.** The service enforces administrator-only lifecycle operations, but who approves a new account (U12), what happens to never-activated or long-unused accounts (U13), and how the clinic recovers if the sole administrator is unavailable (U14) are clinic operations decisions, correctly not invented in code. | `ManageStaffAccountService` (no approval/dormancy/break-glass concepts); ARCHITECTURE.md §9 (provisioning/deprovisioning, incident handling). |
| F-11 | observation | **Password-recovery initiation is administrator-only** with no self-service path; out-of-hours lockout cover is undefined. The broker mechanism itself is correct (no custom token system). | `UserPolicy::initiatePasswordRecovery()` requires `initiate_password_recovery` (administrator only); `ManageStaffAccountService::initiatePasswordRecovery()`. Recorded as U15. |
| F-12 | observation | **No patient/worklist read permission exists for collection, bench, review, authorization, or release roles.** A1-D05 identity confirmation and A1-D09 handover verification presuppose limited identity visibility; D1/D3/E1/E3 must define minimum-necessary read access explicitly (U16) rather than inheriting broad access. | `PermissionName` has no patient-view permission for these roles; §2 maps only mutation actions. |
| F-13 | observation | **`record_critical_result_follow_up` assigned to result_release_staff is an interpretation**, not an A1-D08 naming. A1-D08 defines the workflow (recipient/time/actor/outcome, escalation) without naming the recording role. Confirm at E4 (U17). | §2 mapping cites A1-D08/A1-D09; A1-T2 A1-D08 names no role. |
| F-14 | observation | **`enable_clinical_metadata` sits with catalog_administrator**, but A1-D07 requires source + named approver + effective dates per value. The permission must not become a standalone activation switch; the approval record requirement is U11. | `RoleName::CatalogAdministrator`; A1-T2 A1-D07. |
| F-15 | observation | **Nullable `role_id` transition state is fail-closed** (role-less accounts hold no permissions, tested) but has no documented expiry: pre-existing role-less rows could persist indefinitely. B1-T2/production readiness should require every account to hold a role before go-live. | Migration `2026_12_11_030001` (`role_id` nullable); `User::hasPermissionTo()`; `test_user_without_role_holds_no_permissions`. |
| F-16 | observation | **No code/seed mismatch found in the matrix itself.** §1 table, `RoleName::permissions()`, `PermissionName` (29 cases), and `RolePermissionSeeder` (persists all 29, syncs per-role assignments from the enum) agree exactly; `RolePermissionMatrixTest::test_every_role_has_its_documented_permissions` passes. The only mismatches are documentation-level (F-05, F-06, F-07). | Enums + seeder read 2026-12-11; tests re-run green. |

### 9.3 Gated-value audit (nothing silently defaulted)

| Gated item | Source | B1-T1 handling | Verdict |
|---|---|---|---|
| Review criteria checklist | A1-D06 | No criteria in code/seed; was missing from §7 | Not defaulted; recorded as U9 by this review |
| Searchable identifier list | A1-D01 | Permission only; no identifier list in code | Not defaulted; U7 |
| Access-review cadence | A1-D10 | Permission only; no cadence/schedule in code | Not defaulted; U3 |
| Password specifics | ARCHITECTURE.md §9 | Laravel broker defaults only (`expire` 60, `throttle` 60 in `config/auth.php`); no strength/expiry/lockout policy invented | Not defaulted; U5 (framework defaults are not clinic policy and must be confirmed in B1-T2) |
| Token lifetime | B1-T1 §6 | `config/sanctum.php` `'expiration' => null` (tokens never expire) — pre-existing framework default, explicitly flagged in U6 | Not defaulted as policy; U6 must be resolved before token issuance in B1-T2 |
| Amendment eligibility | A1-D06 | `amend_results` unassigned (fail-closed) | Correct; U1 |
| Authorizer eligibility | A1-D06 | Distinct role/permission; no qualification rules in code | Not defaulted; U2 |
| Clinical metadata values | A1-D07 | Permission only; no values seeded | Not defaulted; U11 |
| Rejection-reason list | A1-D05 | No reasons in B1-T1 scope (D2) | Not defaulted; owned by D2-T1, not a B1-T1 gap |

### 9.4 Acceptance-criteria verdicts (clinical side)

B1-T1 criteria (DEVELOPMENT_PLAN.md §5): *"Clinic-approved roles map to explicit permissions and account lifecycle rules; sensitive actions have named authorized roles; unresolved policy choices are recorded, not defaulted."*

| Criterion element | Verdict | Basis |
|---|---|---|
| Clinic-approved roles → explicit permissions | **Met, with recorded interpretations** | 11 roles / 29 permissions in §1 match enums + seeder exactly (F-16). Two assignments are B1-T1 interpretations of A1 text rather than A1 namings — change/cancel restricted to registration_lead (U4) and critical-follow-up recording to result_release_staff (U17) — both now recorded as decisions for clinic confirmation, not silent defaults. |
| Account lifecycle rules | **Met for B1-T1 scope** | pending_activation → active → suspended/deactivated, reactivation, role change, password recovery via broker; deactivation preserves history and revokes tokens; self-deactivation and last-administrator lockout blocked. Operational gaps (joiner approval U12, dormancy U13, break-glass U14, multi-duty U8) are recorded decisions, not missing code. |
| Sensitive actions have named authorized roles | **Met** | §2 maps every A1-D01/D02/D04/D05/D06/D09 action and B1 duty to a named role; amendment is the sole deliberate exception (fail-closed, U1). Handoffs registration → cashier → collection → bench → review → authorize → release each have a distinct accountable role; payment state is not conflated with laboratory state (cashier permissions are disjoint from clinical roles). |
| Unresolved choices recorded, not defaulted | **Met after this review** | §7 now carries U1–U17 with question, impact, decision-owner role, affected stories, and target resolution point. Before this review, U1–U7 lacked resolution points (F-04) and the review-criteria gate was absent (F-03). No gated value was found defaulted in code or seed (§9.3). |

### 9.5 Residual risks and routing

- **To security/authorization role (code/doc fixes, not made here):** correct §8 test counts (F-06) and last-administrator test wording (F-07); consider requiring non-empty suspend/deactivate reasons when B1-T2 wires HTTP (F-09); confirm Sanctum token expiry decision U6 before B1-T2 issuance.
- **To clinic stakeholders (decisions, §7):** U8 (multi-duty staffing model) is the highest operational risk — if the clinic cannot staff separate people per role, the one-role-per-account model needs an explicit, approved operating procedure before production, or attribution (A1-D03/D06) will degrade in practice.
- **To downstream stories:** U2/U9 gate E2, U1 gates E4, U7 gates C1, U4 gates C3, U10 gates C4, U11 gates C2/E1, U16 gates D1/D3/E1/E3 read access. None block B1-T1 itself.
- **No blocker findings.** The matrix is traceable to A1 policy, fail-closed where policy is gated, and consistent between document, enums, and seeder.

## Decision history

- **2026-12-11:** B1-T1 established. One-primary-role model; administrator without clinical/cashier permissions; 11 roles / 29 permissions as versioned enums persisted via seeder; account statuses `pending_activation`/`active`/`suspended`/`deactivated`; lifecycle service + `UserPolicy` with self-deactivation and last-administrator guards; domain events as the B1-T3 audit hook; Sanctum replaces JWT (package removal deferred); `amend_results` reserved pending U1. User model moved to `App\Modules\IdentityAccess\Models\User` per A2-T1 §6 path.
- **2026-12-11:** Clinical workflow review (§9) recorded. §7 extended with target resolution points and U8–U17; U1 affected stories corrected to E2/E3/E4 with E4-T1 resolution point; status-line policy list corrected to include A1-D05. No code changed by this review.
- **2026-12-15:** U1–U17 resolved by recommended standards per owner direction (see §7 resolution table and the A1-T2 register). No code changed by this entry; matrix/code follow-ups are owned by C3 (U4), C4 (U10), E2 (U2/U9), E4 (U1/U17), and B1 hardening (U5 reactivation reset).
