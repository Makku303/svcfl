# C1-T3 — Verify privacy and edge cases

Work package **C1-T3** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic C). Accountable roles: **Security / authorization agent** and **QA / test agent**. Policy sources: **A1-D01** (patient identifiers, data minimization), **A1-D02** (visit numbering), and **A1-D10** (minimum necessary data, least-privilege access, append-only audit, privacy-conscious logging) in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md). Builds on [C1-T1](./C1-T1-PATIENT-SEARCH-AND-DUPLICATE-REVIEW.md) and [C1-T2](./C1-T2-VISITS-AND-CHECK-IN-UX.md).

## Acceptance criteria (plan §5, C1-T3)

> Unauthorized search is denied; returned fields follow role policy; tests cover duplicate submissions, ambiguous matches, and visit-number collisions.

## Security review outcome

The security/authorization review covered every C1 HTTP surface (patient search, registration, merge, visit check-in, visit summary) plus the audit read endpoint:

- **Data minimization — verified.** Search candidates expose exactly `id`, `first_name`, `last_name`, `date_of_birth`, `contact_phone_last4` ([PatientCandidateResource](../backend/app/Modules/PatientRegistry/Http/Resources/PatientCandidateResource.php)). Visit responses expose a minimized patient (`id`, name, DOB only) and never the idempotency key ([VisitResource](../backend/app/Modules/Visits/Http/Resources/VisitResource.php)). The full patient representation is returned only for a record the caller just created or merged under authorization. No full phone, email, address, or sex value appears in any candidate, check-in, or summary response.
- **Authorization — verified.** All C1 endpoints sit under `auth:sanctum` + `active_account` and enforce `PatientPolicy`/`VisitPolicy` server-side in the services. Every non-registration role (including `administrator` — no implicit superuser, B1-T1 matrix), inactive accounts (suspended/deactivated/pending), and role-less accounts are denied. Denied attempts create no records and write no audit rows.
- **Audit review — verified.** `patient.registered`, `patient.merged`, and `visit.checked_in` payloads carry operational identifiers (and the staff merge reason) only — exact key sets are asserted by test. `RecordAuditEventService` rejects credential-shaped keys. No application logging in the PatientRegistry or Visits modules emits patient data. The audit read endpoint remains gated by `view_audit_events` (auditor only).
- **Duplicate/ambiguity handling — verified with one recorded gap.** Check-in replay is idempotent (same key + patient + actor returns the original visit; no duplicate visit, history, or audit row). Merge replay is denied (source already merged) with no second history/audit row. Registration has **no idempotency key**: an identical resubmission creates a second record, but the first is surfaced as a candidate for staff review and neither record is merged or altered. Adding registration idempotency is a workflow-backend decision for a future package, not assumed here.
- **Visit-number allocation — defect found and fixed.** Allocation previously used `COUNT(day rows) + 1`. With a gapped day sequence (e.g. `0001` and `0003` exist, `0002` missing — possible after a rollback or legacy import), count-based allocation recomputes an existing number on every retry and check-in fails permanently. [ManageVisitWorkflowService::allocateVisitNumber](../backend/app/Modules/Visits/Services/ManageVisitWorkflowService.php) now allocates one past the highest suffix in use that day, still under `lockForUpdate` inside the check-in transaction with the unique constraint as backstop and the bounded retry preserved. Sequential behavior is unchanged.

## Tests

New feature tests (29 tests):

- `PatientPrivacyEdgeCasesTest` (17) — exact minimized field sets for search candidates and registration candidates (including absence of the existing patient's phone/email/address from the response body), null last-4 when no phone, full role matrix denied at policy level for all nine non-registration roles, cashier and administrator denied over HTTP, inactive/role-less denial (policy loop + HTTP), denied attempts write no audit events, ambiguous exact name+DOB returns all candidates, partial/unapproved identifiers (partial name, email, address, empty criteria) rejected with 422, duplicate registration submission surfaces candidates without merging, merge replay denied without duplicate history/audit, and exact audit-payload key sets for registration and merge.
- `VisitPrivacyEdgeCasesTest` (12) — exact minimized field sets for check-in and summary responses (no idempotency key, no contact data, no sex), full role matrix denied at policy level, cashier and auditor denied over HTTP, inactive/role-less denial, duplicate check-in submission replays without new visit/history/audit rows, **visit-number allocation past a gapped sequence** (`0001`+`0003` → next is `0004`), uniqueness across repeated check-ins, and exact check-in audit-payload keys.

Test-method note: within one test method, the stateful session guard keeps the first `actingAs` user for subsequent requests, so multi-user HTTP matrices were split into single-user methods plus policy-level loops (which are session-independent and cover every role).

Full backend suite: **306 passed (1501 assertions)** — up from 277 at C1-T2, no regressions.

## Out of scope / outstanding

- **Per-search audit logging**: **resolved 2026-12-15** (recommended standard) — routine searches are not individually audit-logged (A1-D01 requires auditable merge/review; consistent with B3-T1's sensitive-change scope). Registration, merge, and check-in remain audited.
- **Registration idempotency** (duplicate-submission protection for `POST /patients`): **resolved and implemented 2026-12-15** (recommended standard) — optional `idempotency_key` (same pattern as visit check-in); replay with same key + actor + payload returns the original record (no duplicate row or audit event), reuse by a different actor or with a different payload conflicts (409). Without a key, behavior is unchanged. See `ManagePatientRegistryService::register()` and `PatientRegistrationTest`.
- **True multi-process concurrency** on visit-number allocation remains covered by construction (row locks + unique constraint + bounded retry) and sequential/gap tests, not a parallel-load test — unchanged from C1-T2.
- **Retention periods** (A1-D10): provisional standard approved 2026-12-15 — 10 years for patient/visit/order/specimen/result/payment records and audit events (no deletion job until the privacy/compliance owner confirms against local requirements before production; no compliance claim).
- Ordering (C3) is the next step after check-in; this package adds no order/payment surface.
