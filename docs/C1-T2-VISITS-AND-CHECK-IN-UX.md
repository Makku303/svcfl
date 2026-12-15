# C1-T2 — Create visits and check-in UX

Work package **C1-T2** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic C). Accountable roles: **Workflow / backend agent** and **Frontend / workflow UX agent**. Policy sources: **A1-D02** (visit numbering, approved 2026-12-11) and **A1-D03** (visit state machine) in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md); permission `check_in_visits` from the B1-T1 matrix (registration_lead, registration_staff).

## Acceptance criteria (plan §5, C1-T2)

> Visit numbers remain unique under concurrent requests; visit records contain required actor/time/status; staff can complete check-in by keyboard and see actionable validation errors.

## Endpoints

All under `auth:sanctum` + `active_account`, authorization enforced server-side by `VisitPolicy` via `ManageVisitWorkflowService`:

| Endpoint | Permission | Behavior |
|---|---|---|
| `POST /api/v1/visits` | `check_in_visits` | Body: `patient_id` + `idempotency_key`. Creates the visit transactionally → `201 {visit}`. Replay with the same key + patient + actor → `200 {visit}` (original visit, no new row/history/audit). Same key for a different patient or actor → `409`. Merged patient → `422` on `patient_id`. |
| `GET /api/v1/visits/{visit}` | `check_in_visits` | Visit summary including the append-only `status_history` timeline. |

`VisitResource` exposes `id`, `visit_number`, `patient_id`, a **minimized** patient (`id`, `first_name`, `last_name`, `date_of_birth` — never phone/email/address), `status` + `status_label`, `checked_in_at`, `registered_by` + `registered_by_name`, completion/cancellation fields, and `status_history` only when loaded.

## Visit-number allocation (A1-D02)

Format `YYYYMMDD-####`, sequential per day. Allocation happens **inside** the check-in transaction: existing rows for the day's prefix are locked (`lockForUpdate`) and counted, so concurrent transactions serialize on the count; the unique constraint on `visit_number` is the backstop, and a collision retries with a freshly computed number (bounded at 5 attempts, then the failure surfaces — never a silent success).

## Idempotency

The check-in form generates one `idempotency_key` per confirmation attempt sequence (`crypto.randomUUID()`), reuses it across retries, and regenerates only when the selected patient changes or after a `409`. The service looks the key up before creating (and re-checks inside the transaction under lock); `visits.idempotency_key` is nullable-unique so the database itself rejects a second row per key. Factory-created and legacy-imported visits carry no key.

## Status history and audit

- `visit_status_histories` (Visits-owned): one append-only row per status change — the initial `checked_in` entry at check-in plus one per `ManageVisitWorkflowService` transition (`in_progress`, `completed`, `cancelled` with reason). No `updated_at`; the model throws on update/delete (mirrors `SpecimenEvent`). Details carry operational identifiers only.
- Audit: `visit.checked_in` (`visit_number`, `patient_id`, `status`) emitted inside the check-in transaction via `RecordAuditEventService`. No demographics in any payload.

## Schema

- `2026_12_15_000400_create_visit_status_histories_table.php` — `visit_id`, `status`, `actor_id`, `occurred_at`, `details` (json), `created_at`; indexes `(visit_id, occurred_at)`, `status`; FKs restrict deletion.
- `2026_12_15_000401_add_idempotency_key_to_visits_table.php` — nullable unique `visits.idempotency_key`.

## Frontend (React SPA)

- **Login** (`/login`): Sanctum session sign-in; generic server errors surfaced via `role="alert"`.
- **Check-in** (`/check-in`, requires `check_in_visits`): step 1 finds the patient by an approved identifier (patient ID, visit number, or exact name + DOB — the C1-T1 search modes) or registers a new patient inline; registration surfaces exact-match candidates for review with explicit "not merged" copy (never auto-merged, A1-D01). Step 2 shows a prominent confirmation box (name, DOB, patient ID) before the single **Check in patient** submit; the button disables while in flight and the idempotency key is reused across retries. Per-field errors render under inputs (`aria-describedby`) plus an alert summary; input is preserved on recoverable errors. Fully keyboard-operable: native form controls, visible focus, focus moves to the confirmation heading on selection.
- **Visit summary** (`/visits/:visitId`): large visit number, status badge (text, not color-only), patient/check-in/registrar details, and the status-history timeline; loading, 404, and error states included.
- UI permission gating is usability only — the backend enforces `check_in_visits` on every endpoint.

## Tests

- `VisitCheckInTest` (15 tests) — creation + minimized output, audit without demographics, sequential and continuing visit numbers, idempotent replay (no duplicate visit/history/audit), key-reuse conflicts (different patient, different actor → 409), merged-patient rejection, unauthorized/unauthenticated denial, validation, summary with history, summary authorization.
- `ManageVisitWorkflowServiceTest` — extended with status-history assertions for start-progress, complete, and cancel transitions.

Full backend suite: **277 passed (1299 assertions)**. Frontend: `npm run build` (tsc strict) and `npm run lint` both pass.

## Out of scope / outstanding

- **C1-T3** (security + QA privacy/edge-case verification) remains separate; the tests above cover C1-T2's own criteria. True multi-process concurrency (parallel HTTP requests racing on visit-number allocation) is covered by construction (row locks + unique constraint + bounded retry) and sequential tests, not by a parallel-load test.
- **Ordering** (C3) is the next step after check-in; the visit summary intentionally shows no order/payment data yet.
- Browser-level Sanctum cookie flow was not exercised end-to-end in this environment (dev-server stateful-domain setup); the HTTP surface is covered by feature tests using the test kernel, and the SPA uses the B1-T2 axios session transport unchanged. A manual browser pass (login → search → check-in → summary) is recommended before release.
- Visit-number allocation uses `COUNT` under lock per day; at very high daily volumes this is still correct, only slower. No policy decision is outstanding for C1-T2.
