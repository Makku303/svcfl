# B3-T1 — Design and Emit Audit Events

## Status and use

This document is the canonical record for work package **B3-T1: Design and emit audit events** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B3). It generalizes the append-only audit store built for identity/access changes in [B1-T3-AUDIT-IDENTITY-AND-ACCESS-CHANGES.md](./B1-T3-AUDIT-IDENTITY-AND-ACCESS-CHANGES.md) to the sensitive workflow changes of the normalized LIS entities (B2-T1/B2-T2).

Accountable roles for this package: **Security / authorization agent** (audit semantics, privacy-conscious payloads, recorder guardrails, auditor read authorization) and **Data-model agent** (audit store generalization, indexes, transactional emission). The orchestrator followed both role boundaries directly; no separate subagent delegation occurred (the recorder, schema indexes, and service transactions are tightly coupled, and the plan assigns ownership, not separate people).

Scope boundary: this package instruments the **existing** sensitive transitions — the B2-T2 workflow services for visits, orders/work items, payments, specimens, and results, plus the B1-T3 identity/access events. Creation flows that do not exist yet (patient registration C1, order placement C3, payment posting C4, result entry E1, delivery E3) are not implemented here; when those packages build their services they must emit audit events through the same recorder inside their transactions. Legacy migration auditing is B3-T2/B3-T3. No frontend audit UI is included; the read endpoint remains API-only.

## 1. Audit store (generalized)

The B1-T3 `audit_events` table already carried everything B3-T1 needs — polymorphic `entity_type`/`entity_id`, `action` vocabulary, JSON `details`, `actor_id`, `subject_id`, `ip_address`, `created_at`, and no `updated_at` — so **no columns change**. Migration `2026_12_15_000001_generalize_audit_events_for_workflow_changes` (owned by IdentityAccess, the module that owns the audit store since B1-T3) only retunes indexes for the auditor lookups:

| Index | Purpose |
|---|---|
| `(entity_type, entity_id, created_at)` (replaces `(entity_type, entity_id)`) | Per-entity audit history in chronological order. |
| `(action, created_at)` (new) | Action-filtered audit review ordered by time. |
| `(actor_id, created_at)`, `(subject_id, created_at)`, `(created_at)` (B1-T3, unchanged) | Actor/subject attribution and global timeline. |

Append-only enforcement is unchanged from B1-T3: the `AuditEvent` model throws on update/delete (including mass operations via the Eloquent builder guard), the table has no `updated_at`, and both user FKs use `restrictOnDelete` so history survives account removal. Database-level `INSERT`/`SELECT`-only privileges for the application role remain a deployment requirement (F3), as recorded in B1-T3 §5.

## 2. Recorder service

`App\Modules\IdentityAccess\Services\RecordAuditEventService` is now the single write path for `audit_events`:

- `record(?User $actor, AuditAction $action, Model $entity, ?array $details = null, ?User $subject = null)` persists one append-only row with actor, action, polymorphic entity, optional subject, details, and request IP.
- The request IP is resolved at record time (`request()->ip()` when serving HTTP, `null` in console/queue context), preserving the B1-T3 behavior.
- **Privacy guardrail:** detail keys that are credential-shaped (`password`, `password_hash`, `token`, `remember_token`, `access_token`, `secret`, `authorization`) are rejected with `InvalidArgumentException` before any write, so a future caller cannot accidentally persist secrets. A test asserts the rejection and that no row is written.
- The B1-T3 listener `RecordIdentityAccessAuditEvent` now delegates to this recorder; its behavior (payloads, IP capture, transactional rollback) is unchanged and covered by the existing `IdentityAccessAuditTest` suite.

Callers invoke `record()` **inside the transaction that performs the audited change**. A failed audit write therefore rolls the change back (no unattributed committed change), and a rolled-back transaction leaves no completed-change audit row.

## 3. Audited actions

`AuditAction` gains one case per sensitive workflow transition. Every case records `previous_status`/`new_status` where a status machine is involved, plus the operational identifiers and staff-supplied reason noted below. `entity_type`/`entity_id` always reference the record that changed.

| Action | Emitted by | Entity | Details beyond status change |
|---|---|---|---|
| `visit.started_progress` | `ManageVisitWorkflowService::startProgress` | `Visit` | `visit_number` |
| `visit.completed` | `ManageVisitWorkflowService::complete` | `Visit` | `visit_number` |
| `visit.cancelled` | `ManageVisitWorkflowService::cancel` | `Visit` | `visit_number`, `reason` |
| `order.started_progress` | `ManageOrderWorkflowService::startProgress` | `Order` | `order_number` |
| `order.completed` | `ManageOrderWorkflowService::complete` | `Order` | `order_number` |
| `order.cancelled` | `ManageOrderWorkflowService::cancel`; visit-cancellation cascade | `Order` | `order_number`, `reason`; cascade adds `caused_by_visit_cancellation`, `visit_id` |
| `ordered_examination.cancelled` | `ManageOrderWorkflowService::cancelWorkItem`; order-cancellation cascade | `OrderedExamination` | `reason`, `order_id`; cascade adds `caused_by_order_cancellation` |
| `ordered_examination.started_progress` | `ManageOrderWorkflowService::markWorkItemInProgress` (via specimen collection) | `OrderedExamination` | `order_id` |
| `ordered_examination.completed` | `ManageOrderWorkflowService::markWorkItemCompleted` (via result authorization) | `OrderedExamination` | `order_id` |
| `payment.reversed` | `ManagePaymentWorkflowService::reverse` | original `Payment` | `amount`, `reversal_payment_id`, `reversal_amount`, `reason`, `order_id` |
| `specimen.collected` | `ManageSpecimenWorkflowService::collect` | `Specimen` | `accession_number`, `barcode_identifier` |
| `specimen.received` | `ManageSpecimenWorkflowService::receive` | `Specimen` | `accession_number`, `barcode_identifier` |
| `specimen.started_processing` | `ManageSpecimenWorkflowService::startProcessing` | `Specimen` | `accession_number` |
| `specimen.completed` | `ManageSpecimenWorkflowService::complete` | `Specimen` | `accession_number` |
| `specimen.rejected` | `ManageSpecimenWorkflowService::reject` | `Specimen` | `accession_number`, `reason` |
| `specimen.recollection_required` | `ManageSpecimenWorkflowService::requireRecollection` | `Specimen` | `accession_number`, `reason` |
| `specimen.recollected` | `ManageSpecimenWorkflowService::recollect` | new `Specimen` | `accession_number`, `replaces_specimen_id` |
| `result.submitted_for_review` | `ManageResultWorkflowService::submitForReview` | `Result` | — |
| `result.changes_requested` | `ManageResultWorkflowService::requestChanges` | `Result` | `reason` |
| `result.authorized` | `ManageResultWorkflowService::authorize` | `Result` | — |
| `result.released` | `ManageResultWorkflowService::release` | `Result` | — |
| `result.amended` | `ManageResultWorkflowService::amend` | `Result` | `revision_id`, `reason` |

The eight B1-T3 identity/access actions are unchanged.

### Cascade attribution

Multi-record transitions emit one event per changed record, attributed to the acting staff member:

- **Visit cancellation** cancels each still-active order in the same transaction (previously a mass `update()`); each cancelled order now gets its own `order.cancelled` event with `caused_by_visit_cancellation: true` and the visit identifier. Already-terminal orders are untouched and unaudited.
- **Order cancellation** likewise cancels each still-pending work item with its own `ordered_examination.cancelled` event (`caused_by_order_cancellation: true`).
- **Work-item progress helpers** (`markWorkItemInProgress`/`markWorkItemCompleted`) take the causing actor (collector/authorizer) as an optional parameter so their events are attributable; the helpers remain idempotent no-ops when the work item is already in the target/terminal state, and a no-op emits no event.

## 4. Privacy-conscious payloads

Details payloads contain only non-sensitive state: status before/after, operational identifiers (visit/order numbers, accession/barcode — the barcode is opaque and encodes no demographics per A1-D05), payment amounts (financial facts, not patient data), linkage identifiers, and staff-supplied reasons.

Never written to `audit_events`:

- Patient demographics (names, dates of birth, contact details, addresses).
- Clinical result values — including amendment prior/replacement values, which remain only in `result_revisions`; the `result.amended` event records the revision identifier and reason instead. Tests assert the entered/amended values do not appear in any audit payload.
- Credentials, tokens, password hashes, or reset links (also enforced by the recorder guardrail, §2).

Staff-supplied `reason` fields are free text already required by the workflow services; staff must not enter patient data or secrets into them (operational instruction, as in B1-T3 §3).

## 5. Read endpoint

`GET /api/v1/audit-events` (B1-T3) gains `entity_type` and `entity_id` filters alongside the existing `action`, `actor_id`, and `subject_id` filters, enabling per-entity audit history (for example, all events for one visit or result). Authorization is unchanged: server-side `view_audit_events` permission (auditor role only; administrator deliberately excluded). There is still no create/update/delete endpoint.

## 6. Acceptance-criteria verification

B3-T1 criteria (DEVELOPMENT_PLAN.md §5): *"Sensitive committed changes produce attributable audit events; rolled-back transactions do not appear as completed changes; standard application roles cannot update/delete audit entries."* Subtask scope: *"Append-only audit storage, privacy-conscious payload design, and service instrumentation."*

| Criterion element | Evidence |
|---|---|
| Sensitive committed changes produce attributable audit events | `WorkflowAuditEventsTest`: visit start/complete/cancel, order cancel + cascade, work-item progress, payment reversal, specimen collect/receive/reject/recollect, and result submit/changes-requested/authorize/release/amend each assert actor, action, entity, status change, and non-null `created_at`. Cascade events attribute each cancelled order/work item to the acting staff member. |
| Rolled-back transactions do not appear as completed changes | `test_audit_write_failure_rolls_back_the_workflow_change` (visit unchanged, 0 rows); `test_rolled_back_transaction_leaves_no_completed_change_audit_event` (order cancel fails on the second audit write → order/work item unchanged, 0 rows). Failed/unauthorized transitions emit nothing (`test_failed_or_unauthorized_transitions_produce_no_audit_event`). |
| Standard application roles cannot update/delete audit entries | `test_workflow_audit_events_are_append_only` (model update and mass delete throw; row unchanged) plus the B1-T3 suite (builder guard, no write endpoints, auditor-only reads). DB-privilege hardening remains a deployment requirement (§1). |
| Privacy-conscious payloads | Recorder rejects credential-shaped keys (`test_recorder_rejects_credential_shaped_detail_keys`); result values absent from all payloads (`test_result_lifecycle_is_audited_without_clinical_values`, `test_result_amendment_is_audited_without_prior_or_replacement_values`); B1-T3 secret-absence test unchanged. |
| Auditor can review per-entity history | `test_auditor_can_filter_audit_events_by_entity` (entity_type/entity_id filter returns only that visit's events; action filter still works). |
| Existing behavior preserved | B1-T3 `IdentityAccessAuditTest` and all five B2-T2 workflow service suites pass unchanged (49 tests); full suite green (see §7). |
| Tests fail without the change | The new suite asserts audit rows, cascade attribution, rollback coupling, and endpoint filters that did not exist before B3-T1. |

## 7. Test evidence

Run from `backend/` (2026-12-15): `php artisan test --filter=WorkflowAuditEventsTest` → **14 passed (106 assertions)**; affected existing suites (`IdentityAccessAuditTest` + the five workflow service tests) → **49 passed (193 assertions)**; full suite `php artisan test` → **210 passed** (196 baseline + 14 new). Migration verified via the test suite's `RefreshDatabase` (SQLite `:memory:` per `phpunit.xml`).

## 8. Unresolved decisions and residual risks

- **Creation-flow auditing**: patient registration (C1), order placement (C3), payment posting (C4), result entry (E1), and delivery (E3) services do not exist yet. Those packages must emit audit events through `RecordAuditEventService` inside their transactions; the recorder and vocabulary pattern are established here, but the actions for those flows are owned by their packages.
- **Authentication-event auditing** (login success/failure, logout): **resolved 2026-12-15** — record them as audit events (actor/email hash, IP, outcome; no credentials). Implementation is a B1-T3 follow-up / F3 item (see [B1-T3-AUDIT-IDENTITY-AND-ACCESS-CHANGES.md](./B1-T3-AUDIT-IDENTITY-AND-ACCESS-CHANGES.md) §7).
- **Audit retention period**: provisional A1-D10 standard approved 2026-12-15 — **10 years**, append-only; no retention/deletion job runs until the privacy/compliance owner confirms against local requirements before production. Rows are retained indefinitely until then.
- **DB-level append-only privileges**: deployment requirement (§1), owned by operations/F3.
- **`reason` free text**: staff must not enter patient data/secrets (§4) — operational instruction.
- **Legacy migration auditing**: B3-T2/B3-T3 own import/cutover audit considerations.

## Decision history

- **2026-12-15:** B3-T1 established. Generalized the B1-T3 audit store (index retune migration, no column changes), added `RecordAuditEventService` as the single privacy-guarded write path (identity listener refactored onto it, behavior unchanged), extended `AuditAction` with 22 workflow cases, instrumented the five B2-T2 workflow services inside their existing transactions (including per-record cascade events for visit/order cancellations and causing-actor attribution for work-item progress), and added `entity_type`/`entity_id` filters to the auditor endpoint. 14 new tests in `WorkflowAuditEventsTest`; full suite 210 passed.
