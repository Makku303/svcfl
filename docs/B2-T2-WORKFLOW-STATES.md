# B2-T2 — Workflow States

This document is the state-machine record for work package **B2-T2: Define and enforce workflow states** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B2). Accountable roles: **Workflow / backend agent** and **Clinical workflow reviewer** (see [MULTI_AGENT_SKILLS.md](./MULTI_AGENT_SKILLS.md)). It finalizes the provisional status strings left by B2-T1 ([B2-T1-NORMALIZED-LIS-ENTITIES.md](./B2-T1-NORMALIZED-LIS-ENTITIES.md), section 3) into enforced state machines, following the approved direction in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) decision **A1-D03** and the baseline in [ARCHITECTURE.md](./ARCHITECTURE.md) section 7. It does not approve clinic policy: gated values (rejection-reason list A1-D05, review criteria A1-D06, reference intervals/critical thresholds A1-D07/A1-D08) remain gated and are not invented here.

## 1. State machines

Each entity has its own machine; payment state is independent of laboratory state and neither implies the other (A1-D03/A1-D04). Status columns stay plain strings in the database; the allowed values and edges live in backed enums under each module's `Enums/` directory, following the `AccountStatus` precedent, so state lists can evolve without migrations.

| Entity | Enum | States | Terminal |
|---|---|---|---|
| Visit | `VisitStatus` | `checked_in` → `in_progress` → `completed`; `cancelled` (reason required) from any non-terminal state | `completed`, `cancelled` |
| Order | `OrderStatus` | `placed` → `in_progress` → `completed`; `cancelled` (reason required) from any non-terminal state | `completed`, `cancelled` |
| Ordered examination (work item) | `OrderedExaminationStatus` | `pending` → `in_progress` → `completed`; `cancelled` (reason required) | `completed`, `cancelled` |
| Payment | `PaymentStatus` | `posted` → `reversed` (only via a linked reversal transaction) | `reversed` |
| Specimen | `SpecimenStatus` | `awaiting_collection` → `collected` → `received` → `in_process` → `completed`; `rejected` (reason required) from any non-terminal state; `recollection_required` (reason required) from `collected`/`received`/`in_process` | `completed`, `rejected` |
| Result | `ResultStatus` | `draft` → `entered` → `authorized` → `released` → `amended` → `authorized` …; `entered` → `needs_review` → `entered` | none (amendment cycle) |

```mermaid
stateDiagram-v2
    [*] --> checked_in
    checked_in --> in_progress
    in_progress --> completed
    checked_in --> cancelled
    in_progress --> cancelled
    completed --> [*]
    cancelled --> [*]
```

```mermaid
stateDiagram-v2
    [*] --> awaiting_collection
    awaiting_collection --> collected
    collected --> received
    received --> in_process
    in_process --> completed
    awaiting_collection --> rejected
    collected --> rejected
    received --> rejected
    in_process --> rejected
    collected --> recollection_required
    received --> recollection_required
    in_process --> recollection_required
    recollection_required --> rejected
```

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> entered
    entered --> needs_review
    needs_review --> entered
    entered --> authorized
    authorized --> released
    released --> amended
    amended --> authorized
```

## 2. Enforcement

Transitions are enforced only by transaction-backed application services under each module's `Services/` directory. Controllers (later packages) call these services; direct status edits are not a supported path.

| Service | Transitions owned | Key rules |
|---|---|---|
| `ManageVisitWorkflowService` | start progress, complete, cancel | Completion requires all orders terminal; cancellation requires a reason and cancels still-active orders in the same transaction. Permission: `check_in_visits`. |
| `ManageOrderWorkflowService` | start progress, complete, cancel; work-item cancel; work-item progress helpers | Completion requires all work items terminal; cancellation requires a reason and cancels still-pending work items in the same transaction. Permissions: `place_orders`, `cancel_orders`. |
| `ManagePaymentWorkflowService` | reverse | Creates a new negated payment linked via `reverses_payment_id` and marks the original `reversed` in the same transaction; originals are never edited or deleted (A1-D04). Permission: `reverse_payments`. |
| `ManageSpecimenWorkflowService` | collect, receive, start processing, complete, reject, require recollection, recollect | Collection and receipt are separate attributable events (actor + time in `specimen_events`); collection advances the parent work item; rejection/recollection require a reason; recollection creates a new specimen linked via `replaces_specimen_id` (A1-D05). Permissions: `collect_specimens`, `receive_specimens`, `reject_specimens`, `recollect_specimens`. |
| `ManageResultWorkflowService` | submit for review, request changes, authorize, release, amend | Authorization requires the `authorize_results` permission, a non-empty value, and an authorizer other than the entrant (A1-D06 self-authorization prohibition); authorization completes the parent work item; amendment records a `ResultRevision`, clears authorization/release stamps, and requires re-authorization before release. Permissions: `enter_results`, `review_results`, `authorize_results`, `release_results`, `amend_results` (currently unassigned — fail-closed until the laboratory director decides eligibility, per B1-T1). |

Error contract (A1-D03):

- **Invalid transition** → `InvalidWorkflowTransitionException` (HTTP 409) naming the current state, the requested target, and the allowed transitions. Never a silent overwrite.
- **Missing required reason / unmet precondition** (e.g. completing with active children, authorizing own or empty result) → `ValidationException` (HTTP 422).
- **Missing permission** → `AuthorizationException` (HTTP 403), checked server-side via the B1 role matrix (`User::hasPermissionTo`).

## 3. Timestamps and reasons

Migration `2026_12_14_000200_add_workflow_transition_columns` adds the transition stamps the B2-T1 schema lacked. The responsible actor was already recorded on each owning record (`registered_by`, `ordered_by`, `collected_by`/`received_by`, `entered_by`/`authorized_by`, `received_by`); exceptional transitions additionally record a reason (A1-D03).

| Table | Added columns |
|---|---|
| `visits` | `completed_at`, `cancelled_at`, `cancellation_reason` |
| `orders` | `cancelled_at`, `cancellation_reason` |
| `ordered_examinations` | `cancelled_at`, `cancellation_reason` |
| `payments` | `reversed_at`, `reversal_reason` |
| `specimens` | `rejected_at`, `recollection_required_at` (reason reuses `rejection_reason`) |
| `results` | `reviewed_at`, `amended_at` |

## 4. Clinical workflow review — open decisions

Reviewed from the clinical workflow reviewer role. The machines above implement the approved A1-D03 direction and the ARCHITECTURE section 7 baseline; the following operational questions remain for clinic/laboratory stakeholders and are **not** decided by this package:

| # | Question | Why it matters | Owner (per register) |
|---|---|---|---|
| 1 | Exact visit/order state names and whether `in_progress` is needed at visit/order level, or whether those levels should jump straight to `completed`/`cancelled`. | Affects worklist filters and close-visit screens (C1/D3). | Laboratory lead / clinic operations (A1-D03) |
| 2 | Whether a specimen in `recollection_required` may still be processed, or must be rejected first (currently: only `rejected` is reachable). | Determines whether recollection is a flag on a live specimen or a terminal rejection path (D2). | Laboratory / phlebotomy lead (A1-D05) |
| 3 | Approved rejection-reason list (currently free text, required but unvalidated). | Reason coding drives quality reporting and recollection policy (D2). | Laboratory lead (A1-D05, gated) |
| 4 | Review criteria checklist and who may authorize which result types (currently: permission + not-the-entrant + non-empty value). | Authorization gate completeness (E2). | Laboratory director / quality lead (A1-D06, gated) |
| 5 | Who may amend released results (the `amend_results` permission is deliberately unassigned, fail-closed). | Amendment authority and separation of duties (E4). | Laboratory director / quality lead (A1-D06) |
| 6 | Whether `needs_review` should also be reachable from `authorized` (post-authorization query before release). | Reviewer query handling between authorization and release (E2/E3). | Laboratory director (A1-D06) |

**Resolutions (2026-12-15, recommended standards; see [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md)):** #1 keep `in_progress` at visit/order/work-item level (already implemented). #2 a `recollection_required` specimen must not be processed — only `rejected` is reachable, then a new linked specimen is recollected (already implemented). #3 coded rejection-reason list approved in A1-D05 (`insufficient_quantity`, `hemolyzed`, `clotted`, `wrong_container`, `mislabeled_or_unlabeled`, `contaminated`, `expired_or_improper_transport`, `patient_mismatch`, `other` + detail); D2 validates the code. #4/#5 per the A1-D06 standard (authorizer = permission holder, non-entrant; review checklist; amendment by `result_authorizer`, never self-amendment). #6 `needs_review` stays reachable only from `entered`; post-authorization corrections go through amendment. No state-machine change is required by these resolutions.

## 5. Deliberately deferred

| Concern | Owning package |
|---|---|
| HTTP endpoints, form requests, resources for transitions | C1–E4 (per-module) |
| Visit-number generation, check-in flow | C1 |
| Order placement, package resolution, overlap decisions, idempotency keys | C3 |
| Payment posting, receipt generation, allocation rules | C4 |
| Accession/barcode generation, label printing, worklist UX | D1–D3 |
| Result entry screens, review criteria enforcement, report snapshots, delivery events | E1–E3 |
| Amendment authorization policy and critical-result follow-up | E4 |
| General audit-event instrumentation for workflow transitions | B3-T1 (identity/access slice exists) |
| Search/worklist index tuning | B2-T3 |

## 6. Verification

- New tests (49 tests, 181 assertions): enum unit tests under `tests/Unit/Modules/<Module>/` pin every allowed/forbidden edge; feature service tests under `tests/Feature/Modules/<Module>/Services/` cover happy paths, invalid-transition conflicts (409), missing-reason validation, unauthorized actors, transactional cascades (visit/order cancellation, payment reversal, specimen collection advancing the work item, result authorization completing the work item), recollection linkage, self-authorization prohibition, and the fail-closed amendment permission.
- Full backend suite after B2-T2: **172 passed (751 assertions), 0 failures**, including all pre-existing B2-T1 model tests and IdentityAccess tests (baseline before B2-T2: 123 passed).
