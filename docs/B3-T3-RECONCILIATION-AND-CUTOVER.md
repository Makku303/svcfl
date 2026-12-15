# B3-T3 — Reconcile and Prepare Cutover

## Status and use

This document is the canonical record for work package **B3-T3: Reconcile and prepare cutover** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B3). It defines the count/total reconciliation between the legacy source and the migrated target, the guarded rollback rehearsal, the cutover readiness gates, and the retirement of legacy result-entry paths.

Accountable roles for this package: **Operations / integration agent** (reconciliation tooling, rollback/cutover checks, runbook) and **Clinical workflow reviewer** (workflow traceability review; identification of clinic decisions that must be confirmed by stakeholders — see §7). The orchestrator followed both role boundaries directly; no separate subagent delegation occurred (the reconciliation, rollback, and cutover-check services share the Operations module and the B3-T2 import bookkeeping, and the plan assigns ownership, not separate people).

Policy basis: [A1-D13](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (documented source mapping; repeatable, idempotent imports; useful legacy IDs preserved as legacy references; **zero unexplained reconciliation differences or explicitly signed-off exceptions**; rollback rehearsed before cutover; legacy result-entry paths retired at cutover and must not bypass the authorized workflow), [A1-D01](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (possible duplicate patients are reviewed, never auto-merged), [A1-D06](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (no self-authorization; only eligible roles authorize), and [A1-D02](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (legacy IDs preserved as references only, never reused as live numbers).

Scope boundary: this package builds the reconciliation, rollback, and cutover-check mechanisms and proves them against representative legacy-shaped data. It does **not** perform the production cutover, reconcile production totals, or retire production legacy paths — those require the clinic-approved production dry run and sign-off described in §6. No legacy result values are imported (see [B3-T2 §2.5](./B3-T2-LEGACY-RECORD-MAPPING-AND-IMPORT.md)): the legacy result path never persisted a complete workflow, and any historical results that exist outside this repository remain a clinic decision (§7).

## 1. Reconciliation design

`ReconcileLegacyImportService` compares the legacy source (read-only, through the `legacy` connection) with the migrated target records and produces an attributable report. It never writes clinical, financial, or catalog records, never merges patients, and never edits migrated records. A dry run writes only its `legacy_reconciliation_runs` row.

### 1.1 Per-source counts

| Source | Legacy count | Target count |
|---|---|---|
| `diagnostics` | Rows in legacy `diagnostics` | `legacy_import_records` rows for `diagnostics` not in `rolled_back` status |
| `packages` | Rows in legacy `packages` | Target `packages` with `LEGACY-PKG-*` codes |
| `examinations` (`individualtest`) | Rows in legacy `individualtest` | Target `examinations` with `LEGACY-EXAM-*` codes |

A source/target count mismatch is an **unexplained difference** (`count_mismatch`). Migrated totals (patients, visits, orders, ordered examinations) are reported alongside for operational visibility.

### 1.2 Pending exceptions

Import records still in `imported_with_exceptions` or `failed` status (excluding `rolled_back`) are listed with their source key, source id, status, and exception codes. These are the exceptions that require clinic/operations sign-off under A1-D13.

### 1.3 Source drift

For each migrated `diagnostics` record, the current legacy row is compared with the `source_snapshot` captured at import. A changed row (`source_row_changed`) or a missing row (`source_row_missing`) is reported for staff review. The importer is additive-only (B3-T2 §3.2), so drift never silently rewrites migrated records; drift makes post-import source changes visible before cutover.

### 1.4 Duplicate-patient candidates

Migrated patients are grouped by normalized email and by normalized name + contact phone. Groups with more than one patient are reported as duplicate candidates for authorized review (A1-D01). Reconciliation never merges them. Groups carry patient ids and the match key only — never demographics.

### 1.5 Verdict and sign-off

The verdict follows A1-D13 exactly:

- `reconciled` — zero unexplained differences **and** zero pending exceptions.
- `exceptions_pending_sign_off` — anything else. The listed exceptions must be explicitly signed off by a named, active staff member (`legacy:reconcile --sign-off=<run id> --actor=<user id> [--notes=...]`), recorded with actor, time, and notes. Sign-off accepts the listed exceptions as known and owned; it never edits migrated records and never clears the underlying import exceptions.
- `failed` — the run itself failed (e.g. source unavailable); the run row records the error.

A completed real run emits one `legacy_reconciliation.completed` audit event; a sign-off emits one `legacy_reconciliation.signed_off` event. Details carry run ids, counts, and verdicts only — never patient demographics or clinical values.

### 1.6 Bookkeeping schema

`legacy_reconciliation_runs` (Operations-owned, migration `2026_12_15_000200`): actor, `dry_run` flag, status (`running`/`completed`/`failed`), verdict, per-source source/target counts, legacy users/results inventory counts, exception count, duplicate-candidate group count, the full report JSON, sign-off fields (`signed_off_by`, `signed_off_at`, `sign_off_notes`), and started/finished timestamps. Model: `App\Modules\Operations\Models\LegacyReconciliationRun`.

## 2. Guarded rollback

`LegacyRollbackService` rehearses and executes the teardown path defined in B3-T2 §5. The import records table is the map; deletion is child-first; FK `restrictOnDelete` prevents deleting parents with children.

- **Dry run** (`legacy:rollback --actor=<id> --dry-run`): lists exactly what would be deleted and every guard blocking it, without writing anything.
- **Real run**: refuses (explicitly, per record) any record with live dependents or workflow progress beyond the initial migrated states. Blocked records are reported, never force-deleted.
- **Deletion order** (per record, one transaction): results/specimens (dependents, defensively) → work items → order items → order → visit → patient; package items → package/examination. The import record is detached first (its own FKs reference the targets), then retained with status `rolled_back` so the teardown stays attributable and rerunnable.
- **Ordering**: intakes are processed before catalog records, because catalog guards check whether order items still reference them. Catalog guards ignore order items/work items belonging to intakes already planned for deletion in the same run (this is what makes a dry run's plan accurate).
- **Audit**: one `legacy_import.rolled_back` event per real execution, counts only.

### 2.1 Guards

| Guard code | Meaning |
|---|---|
| `has_payments` | Order has payments; migrated financial records are never deleted by rollback. |
| `order_progressed` | Order progressed beyond `placed`. |
| `work_item_progressed` | A work item progressed beyond `pending`. |
| `has_specimens` | Work items have specimens; specimen history is never deleted. |
| `has_results` | Work items have results; result history is never deleted. |
| `visit_progressed` | Visit progressed beyond `checked_in`. |
| `package_in_use` | Package referenced by order items of intakes not being removed. |
| `examination_in_use` | Examination referenced by order items/work items of intakes not being removed. |

Rollback is a rehearsal/correction tool for cutover preparation, not a general delete facility: live workflow records created outside the import are never touched, and any record with real workflow progress is blocked rather than deleted.

## 3. Cutover readiness gates

`LegacyCutoverCheckService` (`legacy:cutover-check`) is read-only and evaluates four gates. It exits non-zero when any gate fails, so cutover scripts cannot mistake a blocked cutover for success.

| Gate | Pass condition |
|---|---|
| `reconciliation` | Latest completed reconciliation run is `reconciled`, or `exceptions_pending_sign_off` with an explicit sign-off recorded (A1-D13). |
| `pending_exceptions` | No import records carry pending exceptions, or a signed-off reconciliation run covers them. |
| `legacy_result_bypass` | No legacy-sourced result (`entry_source = legacy_import`) bypasses review/authorization: released without authorization, or self-authorized (entrant = authorizer, A1-D06), counts as a violation. |
| `legacy_routes_retired` | The known legacy route names (`results`, `diagnostics.search`, `express-diagnostics`) and paths (`diagnostics/search`, `diagnostics/bloodtype`, `admin-pages/diagnostics/bloodtype`, `express-diagnostics`) are not registered in this application. |

### 3.1 Retirement of legacy result-entry paths

The legacy snapshot's result-entry and lookup paths (A1-T1 §3) are:

- `POST /diagnostics/search` — unauthenticated patient lookup returning a full intake row.
- `POST /diagnostics/bloodtype` / `POST /admin-pages/diagnostics/bloodtype` — the only submitting result handler, broken (missing import, `>`-instead-of-`=>` typos, no validation, no `results` table).
- Fourteen inert SAVE pages and seventeen static public "Print Results" pages — no persistence, no lookup, no identity check.
- The public intake `POST /express-diagnostics` (duplicate registrations, one to a broken `create()`).

None of these routes exist in the new application: [routes/api.php](../backend/routes/api.php) registers only health, authentication, staff-account, and audit endpoints, and the result lifecycle is enforced by `ManageResultWorkflowService` (permission-checked, state-machine-guarded, audited — B2-T2/B3-T1). The cutover check proves this continuously: if any retired name/path is ever registered, the `legacy_routes_retired` gate fails. After cutover, the only way to enter, authorize, or release a result is the authorized workflow; there is no parallel legacy path to bypass it.

## 4. Commands

| Command | Purpose |
|---|---|
| `php artisan legacy:reconcile [--dry-run] [--actor=<id>] [--json]` | Reconcile legacy source vs migrated target; print counts, verdict, exceptions, drift, duplicate candidates. |
| `php artisan legacy:reconcile --sign-off=<run id> --actor=<id> [--notes=...]` | Explicitly sign off a completed run's listed exceptions (A1-D13). |
| `php artisan legacy:rollback --actor=<id> [--dry-run] [--source-key=...] [--json]` | Guarded rollback rehearsal/execution. |
| `php artisan legacy:cutover-check [--actor=<id>] [--json]` | Evaluate cutover gates; non-zero exit when blocked. |

All commands are registered in [bootstrap/app.php](../backend/bootstrap/app.php) alongside `legacy:import` (B3-T2).

## 5. Acceptance-criteria verification

B3-T3 criteria (DEVELOPMENT_PLAN.md §5): *"Reconciliation results meet clinic-approved tolerances or list exceptions for sign-off; rollback steps are rehearsed; legacy release paths cannot bypass the authorized workflow after cutover."* Subtask scope: *"Count/total reconciliation, rollback/cutover checks, and retirement of legacy result-entry paths."* Tolerance basis: A1-D13 (zero unexplained differences or explicitly signed-off exceptions).

| Criterion element | Evidence |
|---|---|
| Reconciliation meets tolerances or lists exceptions for sign-off | `LegacyReconciliationTest::test_clean_import_reconciles_with_zero_differences` (verdict `reconciled`, zero differences/exceptions); `test_pending_exceptions_block_reconciled_verdict_until_signed_off` (verdict `exceptions_pending_sign_off`, explicit sign-off with actor/time/notes, double sign-off rejected); `test_count_mismatch_is_reported_as_unexplained_difference`. |
| Rollback steps are rehearsed | `LegacyRollbackTest::test_dry_run_lists_plan_without_deleting` (plan + guards, zero writes); `test_real_rollback_deletes_child_first_and_marks_records` (child-first deletion, `rolled_back` marking, audit event); `test_rollback_is_blocked_by_payments_and_progress` / `test_rollback_is_blocked_by_results` (guards refuse live dependents/progress). |
| Legacy release paths cannot bypass the authorized workflow | `LegacyCutoverCheckTest::test_legacy_result_bypass_is_detected` (released-without-authorization and self-authorized legacy results fail the gate); `test_properly_authorized_legacy_result_passes`; `test_retired_legacy_route_registration_fails_the_gate` (registering the legacy bloodtype route fails the gate); §3.1 route inventory. |
| Count/total reconciliation | §1.1 per-source counts + migrated totals; asserted in `test_clean_import_reconciles_with_zero_differences`. |
| Drift and duplicate visibility | `test_source_drift_is_detected_without_editing_migrated_records`; `test_duplicate_patient_candidates_are_reported_not_merged`. |

## 6. Cutover runbook (production procedure)

This is the procedure the tooling supports. Steps 1–4 are executable today against a production-shaped legacy database; step 5 (production sign-off and path retirement in the legacy deployment) requires clinic/technical-lead direction (§7).

1. **Freeze and inventory.** Freeze legacy writes. Point `LEGACY_DB_*` at the production legacy database (read-only credentials recommended). Run `php artisan legacy:import --dry-run` and review every exception (B3-T2 §4).
2. **Import.** Run `php artisan legacy:import --actor=<id>` once (one import at a time). Fix catalog gaps and rerun — exception rows retry additively; clean rows skip.
3. **Reconcile.** Run `php artisan legacy:reconcile --actor=<id>`. Resolve or explicitly sign off every listed exception (`--sign-off` with notes). Review duplicate-patient candidates with authorized staff (never auto-merge, A1-D01) and source-drift entries.
4. **Rehearse rollback.** Run `php artisan legacy:rollback --actor=<id> --dry-run` and confirm the plan matches expectations. If the import must be undone, run without `--dry-run`; blocked records (payments, progress, dependents) stay and must be handled through normal application controls.
5. **Cutover gate.** Run `php artisan legacy:cutover-check --actor=<id>`; all four gates must pass. Then, in the legacy deployment, disable the legacy result-entry/lookup paths (§3.1) so they cannot be used in parallel with the authorized workflow. Keep the legacy database read-only for audit reference per the retention decision (§7).
6. **Post-cutover.** New work enters only through the authorized workflow (E1–E3). Per the 2026-12-15 standard (§7, Q2), close historical migrated visits/orders as `completed` at cutover through the normal workflow services (administrative closure, audited) — the importer itself infers no closure. Historical results found outside the legacy database are re-entered through E1–E3 or excluded by signed-off exception (Q1).

## 7. Clinical workflow review — decisions requiring stakeholder confirmation

Reviewer role: clinical workflow reviewer. This section traces the migration journey (legacy intake → migrated patient/visit/order/work items → authorized result workflow) and records what must be confirmed by clinic stakeholders. No clinical thresholds, retention periods, or authorization rules are asserted here.

**Traceability findings (verified in code/tests):**

- Every migrated intake traces source key → patient → visit (`LEGACY-VISIT-*`) → order (`LEGACY-ORD-*`) → order items → work items, with the raw legacy row preserved in `source_snapshot` (including `age` and `reqphysician`, which have no target columns). Actors and timestamps are explicit: the importing staff member is recorded as `registered_by`/`ordered_by` and in the audit event; no actor is invented for anonymous legacy intakes.
- Migrated records start in the initial workflow states (`checked_in` / `placed` / `pending`). No later state is inferred from legacy data, because legacy rows carry no lifecycle state. Payment, specimen, and result states remain independent (A1-D04/A1-D03); nothing in the migration implies one controls another.
- No legacy result values are migrated, so no migrated record can bypass review/authorization. The cutover gate additionally fails if any legacy-sourced result is released without authorization or self-authorized (A1-D06).
- Duplicate-patient candidates and source drift are surfaced for authorized human review; neither is auto-resolved.

**Open decisions (owner role per A1-D13 and the decision register):**

| # | Question | Why it matters | Decider |
|---|---|---|---|
| B3T3-Q1 | Do historical results exist outside the legacy database (paper, another system, the broken bloodtype path in production)? If so, how are they handled — re-entry through the authorized workflow, or formal exclusion? | Determines whether any clinical history is missing at cutover; importing unattributable values would fabricate traceability (B3-T2 §2.5). | Laboratory lead + technical lead (A1-D13) |
| B3T3-Q2 | Should historical migrated visits/orders be closed (e.g. `completed`) at cutover, or left in initial states for staff to progress? | Affects worklist hygiene and whether stale `checked_in`/`placed` records mislead staff. The tooling deliberately does not infer closure. | Laboratory lead + clinic operations |
| B3T3-Q3 | Who signs off reconciliation exceptions, and what evidence is required? (Tooling records actor/time/notes; the accountable individual is TBD per A1-D13.) | A1-D13 requires explicitly signed-off exceptions; an unnamed sign-off is not a sign-off. | Technical lead / laboratory lead (named individuals TBD) |
| B3T3-Q4 | What retention applies to the frozen legacy database and import snapshots after cutover? | A1-D10 retention periods are gated on verified local requirements; no period is assumed here. | Privacy/compliance owner |
| B3T3-Q5 | When are migrated catalog rows (0.00 prices, null clinical metadata) priced/activated or deactivated for live ordering? | Until C2 assigns approved prices/metadata, migrated examinations/packages are import provenance, not sellable catalog entries (B3-T2 §8). | Catalog owner / laboratory lead (C2) |
| B3T3-Q6 | What is the production rollback decision point — latest time/trigger at which a rollback (vs. forward-fix) is authorized? | Rollback is rehearsed and guarded, but the go/no-go trigger is an operational policy decision, not a code default. | Technical/operations lead (A1-D12/A1-D13) |

**Resolutions (2026-12-15, recommended standards; A1-D13):** Q1 — re-enter through the authorized E1–E3 workflow or formally exclude by signed-off exception; never bulk-import without provenance. Q2 — close historical migrated visits/orders as `completed` at cutover (administrative runbook action, §6 step 6). Q3 — dual sign-off: technical lead **and** laboratory lead, with notes (tooling already records actor/time/notes). Q4 — A1-D10 provisional standard: 10 years for the frozen legacy database and import snapshots. Q5 — migrated rows stay non-sellable until a catalog administrator prices them via C2 (deactivate if not priced before go-live). Q6 — rollback on any failed cutover gate, unexplained reconciliation difference, or data-loss/corruption evidence; forward-fix only after post-cutover verification passes.

**Code alignment (2026-12-15):** Q3 dual sign-off is **implemented** — `ReconcileLegacyImportService::signOff()` now requires two distinct accountable actors (first + second, each audited; same-actor second sign-off rejected), `legacy_reconciliation_runs.second_signed_off_by/at` added, and both cutover gates require `hasDualSignOff()`. Q1/Q2/Q4/Q5/Q6 remain runbook/operational standards (no code change; Q2 closure is an administrative action at cutover time).

## 8. Test evidence

Run from `backend/` (2026-12-15): `php artisan test --filter=LegacyReconciliationTest` → **7 passed (48 assertions)**; `--filter=LegacyRollbackTest` → **5 passed (36 assertions)**; `--filter=LegacyCutoverCheckTest` → **7 passed (26 assertions)**; full suite `php artisan test` → **238 passed (1125 assertions)**, 0 failures (219 baseline + 19 new). Pint formatting applied to all new/changed PHP files.

## 9. Unresolved decisions and residual risks

- **Production data shape**: built and tested against the legacy *schema* with representative synthetic rows. Production volumes, additional columns, or `results` rows are unknown until the production dry run (§6 step 1). The reconciliation tolerates missing optional tables/columns the same way the importer does.
- **Historical intake closure, exception sign-off ownership, retention, catalog activation, rollback trigger**: §7 (B3T3-Q2–Q6) — **resolved 2026-12-15** by recommended standards (A1-D13/A1-D10); see §7 resolutions. Named individual signatories remain TBD and must be recorded at cutover.
- **Historical results**: §7 (B3T3-Q1) — **resolved 2026-12-15**: re-entry through E1–E3 or formal exclusion only; no bulk import without provenance.
- **Duplicate patients**: reported, never merged (A1-D01). Merge/review workflow is C1.
- **Legacy deployment retirement**: the new application provably registers no legacy paths (§3.1), but disabling them in the legacy deployment itself is an operational step (§6 step 5) requiring technical-lead direction.

## Decision history

- **2026-12-15:** B3-T3 established. Count/total reconciliation with A1-D13 verdict and explicit sign-off (`legacy_reconciliation_runs`); guarded, rehearsed rollback with dependent/progress guards and `rolled_back` marking; four-gate cutover check including legacy-bypass and retired-route gates; legacy result-entry path inventory (§3.1); clinical review with open decisions B3T3-Q1–Q6 (§7).
