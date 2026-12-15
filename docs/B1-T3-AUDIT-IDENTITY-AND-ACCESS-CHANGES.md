# B1-T3 — Audit Identity and Access Changes

## Status and use

This document is the canonical record for work package **B1-T3: Audit identity and access changes** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, stories B1/B3). It records the append-only audit persistence built on the B1-T1 lifecycle service/domain events ([B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md) §5) and the B1-T2 HTTP surface ([B1-T2-AUTHENTICATION-AND-AUTHORIZATION.md](./B1-T2-AUTHENTICATION-AND-AUTHORIZATION.md)).

Accountable roles for this package: **Security / authorization agent** (audit semantics, listener, read authorization) and **Data-model agent** (schema, constraints, model). The orchestrator followed both role boundaries directly; no separate subagent delegation occurred (the schema, listener, and service transactions are tightly coupled, and the plan assigns ownership, not separate people).

Scope boundary: this package audits **identity/access changes only**. The general audit-event infrastructure for patient/order/result/payment/delivery changes is **B3-T1**; this table is designed so B3-T1 can generalize it (polymorphic `entity_type`/`entity_id`, `action` vocabulary, `details` payload). No frontend audit UI is included (later frontend story); the read endpoint is API-only.

## 1. Audit store

Migration `2026_12_14_000001_create_audit_events_table` (owned by IdentityAccess per A2-T1 §3) creates `audit_events`:

| Column | Purpose |
|---|---|
| `id` | Stable internal identifier. |
| `actor_id` | Staff account that performed the change (nullable FK to `users`, `restrictOnDelete`). |
| `action` | `AuditAction` enum value (see §2). |
| `entity_type` / `entity_id` | Polymorphic reference to the audited record (`User` for this package). |
| `subject_id` | The staff account the change applies to (nullable FK to `users`, `restrictOnDelete`). |
| `details` | JSON payload with non-sensitive before/after state (see §3). |
| `ip_address` | Request IP when available (nullable, max 45 chars for IPv6). |
| `created_at` | Event time (`useCurrent()`); there is deliberately **no `updated_at`**. |

Indexes: `(entity_type, entity_id)`, `(actor_id, created_at)`, `(subject_id, created_at)`, `(created_at)` — covering the auditor lookups in §4.

`restrictOnDelete` on both user FKs means audit history cannot be silently cascaded away when a staff record is removed; combined with the model guard (§5), ordinary application roles cannot alter history through the application.

## 2. Audited actions

`App\Modules\IdentityAccess\Enums\AuditAction` is the persisted vocabulary. One case per `ManageStaffAccountService` domain event, plus the self-service password reset:

| Action | Source event | Actor | Subject | Details |
|---|---|---|---|---|
| `staff_account.created` | `StaffAccountCreated` | administrator | new account | `account_status`, `role` |
| `staff_account.activated` | `StaffAccountActivated` | administrator | account | `account_status` |
| `staff_account.deactivated` | `StaffAccountDeactivated` | administrator | account | `account_status`, `reason` |
| `staff_account.suspended` | `StaffAccountSuspended` | administrator | account | `account_status`, `reason` |
| `staff_account.reactivated` | `StaffAccountReactivated` | administrator | account | `account_status` |
| `staff_account.role_changed` | `StaffRoleChanged` | administrator | account | `previous_role`, `new_role` |
| `password_recovery.initiated` | `PasswordRecoveryInitiated` | administrator | account | — |
| `password_reset.completed` | Laravel `PasswordReset` | account holder (self) | account holder | — |

Failed or unauthorized operations dispatch no event and therefore produce no audit row (verified by test). Login/logout are **not** audited in this package: B1-T3 scope is account/permission *changes*; authentication-event auditing (success/failure) is a B3-T1/F3-T4 consideration and is recorded as an open item in §7 rather than silently included or excluded.

## 3. Privacy-conscious payloads

Details payloads contain only non-sensitive state: account status, role names, and the administrator-supplied `reason` for suspend/deactivate (already required input, max 1000 chars via `ReasonRequest`). The following are **never** written to `audit_events`: passwords (plain or hashed), password-reset tokens/links, remember tokens, Sanctum tokens, or session data. A dedicated test serializes every audit row produced by create + recovery-initiation + self-service reset and asserts none of the secret values or credential-shaped detail keys appear.

The `reason` is administrator free text; administrators must not enter patient data or secrets into it. This is an operational instruction, recorded here because the application cannot reliably detect free-text content.

## 4. Read endpoint

`GET /api/v1/audit-events` (`AuditEventController@index`, inside the `auth:sanctum` + `active_account` group) returns paginated audit events (50/page, newest first) as `AuditEventResource` rows: `id`, `actor_id`, `action`, `entity_type`, `entity_id`, `subject_id`, `details`, `ip_address`, `created_at`.

Authorization is server-side via the existing `view_audit_events` permission (B1-T1 matrix): only the **auditor** role holds it. The administrator role deliberately does **not** — account administration and audit review are separated (no implicit superuser, B1-T1 decision 3). Optional filters: `action` (validated against the `AuditAction` enum; invalid values return 422), `actor_id`, `subject_id`.

There is no create/update/delete endpoint for audit events.

## 5. Append-only enforcement and transactionality

Two layers, both application-level:

1. **Model guard** — `AuditEvent` throws `RuntimeException` on `updating` and `deleting`, and the table has no `updated_at`. Mass operations bypass model events, so the model's Eloquent builder additionally throws on `update()` and `delete()` (`AuditEvent::query()->update(...)` / `->delete()`), closing the query-builder bypass. No application code path can silently edit or remove history.
2. **Transactional dispatch** — `ManageStaffAccountService` wraps each mutation + event dispatch in `DB::transaction`, and `RecordIdentityAccessAuditEvent` runs synchronously as a subscriber (registered in `AppServiceProvider::boot()`). If the audit write fails, the account change rolls back: an unattributed change is never committed. A test forces an audit-write failure and asserts the target account remains active with zero audit rows. The self-service password reset (`AuthController::resetPassword`) is likewise wrapped in `DB::transaction` around the broker reset, so the password change, token revocation, and audit row commit or roll back together; a test forces an audit-write failure and asserts the password hash is unchanged with zero audit rows.

The listener resolves the request IP at record time (`request()->ip()` when serving HTTP, `null` in console/queue context) rather than via constructor injection: the subscriber is constructed once at boot, so an injected `Request` would be the boot-time request and the recorded IP would be wrong or null. A test asserts an HTTP role change records the request IP.

**Deployment requirement (not defaulted):** database-level enforcement should complement the model guard in production — grant the application DB role `INSERT`/`SELECT` only on `audit_events` (no `UPDATE`/`DELETE`). This is a deployment/operations control (F3), recorded here so it is not mistaken for already-implemented protection. Direct SQL by a privileged operator can still alter rows; that residual risk is inherent to a single-database deployment and is mitigated operationally (backups, access control), not by application code.

## 6. Acceptance-criteria verification

B1-T3 criteria (DEVELOPMENT_PLAN.md §5): *"Approved account and permission changes are attributable by actor, action, entity, and time; ordinary application roles cannot silently alter audit history; sensitive values are not unnecessarily logged."*

| Criterion element | Evidence |
|---|---|
| Attributable by actor, action, entity, time | `IdentityAccessAuditTest`: creation, activate/suspend/reactivate/role-change/deactivate, recovery initiation, and self-service reset each assert `actor_id`, `action`, `entity_type`/`entity_id`, `subject_id`, and non-null `created_at`. HTTP role change also audited (`test_http_account_changes_are_audited`). |
| Ordinary roles cannot silently alter history | `test_audit_events_cannot_be_updated_or_deleted` (model guard throws; row unchanged); `test_mass_update_and_delete_cannot_alter_audit_history` (builder guard throws on mass `update()`/`delete()`); no write endpoints exist; read endpoint denies non-auditor roles including administrator (`test_non_auditor_roles_cannot_read_audit_events`). DB-privilege hardening recorded as a deployment requirement (§5). |
| Sensitive values not unnecessarily logged | `test_audit_payloads_never_contain_passwords_hashes_or_tokens` (plain passwords, hash, reset token, and credential-shaped keys absent from all rows). |
| Failed changes leave no false audit trail | `test_failed_operations_produce_no_audit_event` (unauthorized deactivate → 0 rows, account unchanged). |
| Audit failure cannot leave unattributed change | `test_audit_write_failure_rolls_back_the_account_change`; `test_password_reset_rolls_back_when_audit_write_fails` (password hash unchanged, zero audit rows). |
| Request IP recorded for HTTP changes | `test_http_account_changes_record_request_ip` (listener resolves `request()->ip()` at record time; `null` outside HTTP context). |
| History survives deactivation | `test_audit_history_survives_subject_deactivation`; `restrictOnDelete` FKs (§1). |
| Auditor read access works, others denied | `test_auditor_can_read_audit_events_and_filter_by_action` (incl. 422 on invalid action filter); `test_non_auditor_roles_cannot_read_audit_events` (403 cashier/administrator, 401 unauthenticated). |
| Tests fail without the change | New tests assert the `audit_events` table, listener, transactional dispatch, and endpoint that did not exist before B1-T3 (baseline suite: 65 tests; after: 77). The 2026-12-14 hardening added tests for the mass-operation builder guard, HTTP IP capture, and password-reset rollback, each of which fails against the pre-hardening code. |

Test evidence (run from `backend/`, 2026-12-14): `php artisan test --filter=IdentityAccessAuditTest` → **15 passed (74 assertions)**; full suite `php artisan test` → **123 passed (570 assertions)**. `php artisan route:list --path=api/v1` shows `GET api/v1/audit-events`. Migration verified via `migrate:fresh --seed` on SQLite (the local MySQL service was not running; tests use SQLite `:memory:` per `phpunit.xml`).

## 7. Unresolved decisions and residual risks

- **Authentication-event auditing** (login success/failure, logout): **resolved 2026-12-15** — record login success/failure and logout as audit events (actor/email hash, IP, outcome; no credentials; generic anti-enumeration responses unchanged). Implementation is a B1-T3 follow-up / F3 item; not implemented in B1-T3 itself. See [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md).
- **Audit retention period**: provisional standard approved 2026-12-15 (A1-D10): **10 years**, append-only; no retention/deletion job runs until the privacy/compliance owner confirms the period against local requirements before production. Rows are retained indefinitely until then.
- **DB-level append-only privileges**: deployment requirement (§5), owned by operations/F3.
- **Generalization to B3-T1**: patient/order/result/payment/delivery auditing reuses this store shape; B3-T1 owns that design. This package does not pre-empt B3-T1 decisions (e.g., before/after diff format for clinical records).
- **`reason` free text**: administrators must not enter patient data/secrets (§3) — operational instruction.
- **IP address**: recorded when a request context exists; service-layer calls without HTTP context store `null`. No geolocation or user-agent capture (data minimization).

## Decision history

- **2026-12-14:** B1-T3 established. Append-only `audit_events` (IdentityAccess-owned migration), `AuditAction` vocabulary, synchronous `RecordIdentityAccessAuditEvent` subscriber covering all seven B1-T1 domain events plus Laravel `PasswordReset`, transactional dispatch in `ManageStaffAccountService` (audit failure rolls back the change), model-level update/delete guard, and a read-only `GET /api/v1/audit-events` endpoint gated by `view_audit_events` (auditor role only). Authentication-event auditing and retention remain open (§7).
- **2026-12-14 (hardening):** Re-verified B1-T3 against the plan after B2-T1. Closed three gaps: (1) mass `update()`/`delete()` bypassed the model-event guard — the Eloquent builder now throws on both; (2) `ip_address` was captured from a boot-time injected `Request` (stale/null in practice) — the listener now resolves `request()->ip()` at record time, `null` outside HTTP context; (3) the self-service password reset was not transactional with its audit row — `AuthController::resetPassword` now wraps the broker reset in `DB::transaction`. Three focused tests added; full suite 123 passed.
- **2026-12-15 (B3-T1 generalization):** B3-T1 generalized this store to workflow changes (see [B3-T1-AUDIT-EVENTS.md](./B3-T1-AUDIT-EVENTS.md)): index retune migration (no column changes), `RecordAuditEventService` as the single write path (this package's listener now delegates to it; behavior unchanged), 22 new workflow `AuditAction` cases, instrumentation of the five B2-T2 workflow services, and `entity_type`/`entity_id` filters on the auditor endpoint. The identity/access actions, payloads, and append-only enforcement above are unchanged.
- **2026-12-15 (recommended standards):** §7 resolved — authentication-event auditing approved (B1-T3 follow-up/F3) and audit retention set to the A1-D10 provisional 10-year standard (no deletion job until owner confirmation). No code changed by this entry.
