# C2-T3 — Gate clinical metadata on approval

Work package **C2-T3** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic C). Accountable role: **Clinical workflow reviewer**. Policy sources: **A1-D07** (clinical metadata gate) in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) and the **B1-T1** role/permission matrix in [B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md) (unresolved item **U11**, resolved by this package). Prerequisites: **C2-T1** catalog API ([C2-T1-CATALOG-AND-PACKAGE-DATA.md](./C2-T1-CATALOG-AND-PACKAGE-DATA.md)) and **C2-T2** catalog screens ([C2-T2-CATALOG-MANAGEMENT.md](./C2-T2-CATALOG-MANAGEMENT.md)).

## Acceptance criteria (plan §5, C2-T3)

> Each clinical metadata value has an identified approver/source; unapproved reference intervals and critical thresholds are not entered or enabled.

Subtask scope: *Approved specimen requirements, preparation text, reference metadata, intervals, and thresholds.*

## Delegation record

Per the development-plan orchestrator skill, implementation was delegated to the accountable **clinical workflow reviewer** role (backend gate, tests) with disjoint file ownership; the orchestrator completed the frontend role directly and integrated/verified both. No clinical values were supplied or invented by either role — this package implements the approval **gate** only (A1-D07: values remain gated until the laboratory lead supplies them).

## Decisions applied (project owner, 2026-12-15)

1. **Scope:** no laboratory terminology management or enterprise master-data management. Only the four existing examination fields are gated; no new clinical fields were added.
2. **Enabler model:** primary approver is the **Laboratory Lead** (once identified); interim approvers are the **Clinical Governance Lead**, **Medical Director**, or a **Designated Product Owner with documented clinical delegation**. Approval recording is mandatory and system-enforced: no value is treated as approved until an approval record exists. In code, the existing `enable_clinical_metadata` permission (catalog_administrator, B1-T1) gates the approval action, and each approval record captures the approver identity, approver role label, source, and effective window. No new roles were created.
3. **Gated fields:** `specimen_type`, `preparation_instructions`, `reference_range`, `critical_threshold` — the existing fields that affect clinical interpretation/reporting.
4. **Existing values:** *grandfather but review* — values stored before this gate remain stored and readable, flagged `pending_review`, until an approval record covers them. They are never silently treated as approved and are not deleted.

## Backend gate

### Approval records

`examination_clinical_metadata_approvals` (migration `2026_12_15_000502`, Catalog-owned, append-only — no update/delete paths):

- `examination_id` (FK restrict), `field_name` (one of the four gated fields), `value_hash` (sha256 of the approved value, binding the approval to the exact value), `source` (required), `approver_id` (FK → users, restrict), `approver_role_label` (required), `effective_from`, `effective_to` nullable, timestamps.
- Index `(examination_id, field_name, effective_from)`; SQLite trigger / MySQL CHECK backstops per the C2-T1 precedent.

### Entry rules (`ManageCatalogService`)

- Creating an examination with any non-empty gated value, or changing a gated field to a new non-empty value, requires the actor to hold `enable_clinical_metadata` **and** to supply approval details (`source`, `approver_role_label`, `effective_from`, optional `effective_to`) for that field under `clinical_metadata_approvals.{field}`. Approval records are created in the same transaction. Otherwise the request fails with 422 field-level errors and nothing is written.
- Clearing a gated field (null/empty) is always allowed. Re-submitting the unchanged value is a no-op and needs no new approval.
- `POST /catalog/examinations/{examination}/clinical-metadata-approvals` approves the examination's **current** value for one field in place (the grandfather-but-review path). It requires `enable_clinical_metadata` (403 otherwise), a gated field name, and approval details; 422 when the field has no current value. Returns the updated examination resource (201).
- Every approval emits an append-only audit event (`examination.clinical_metadata_approved`) inside the same transaction, carrying the field name, source, approver role label, and effective window — never patient data.

### Status model

`Examination::clinicalMetadataStatus()` reports per-field status, exposed as `clinical_metadata_status` on every examination resource (plus `clinical_metadata_approvals` history when loaded):

| Status | Meaning |
|---|---|
| `not_recorded` | No value stored for the field. |
| `pending_review` | A value is stored but no approval covers that exact value (grandfathered pre-gate values). Readable; never treated as approved. |
| `approved` | A covering approval exists for the current value. |
| `approval_expired` | An approval exists for the current value but none covers now (expired or not yet effective). Value stays readable. |

Editing a gated field invalidates prior approvals for the old value automatically (approvals are bound by value hash); the new value starts as `pending_review` unless entered with approval details.

## Frontend (React SPA)

- Examination create/edit forms now include **reference range** and **critical threshold** inputs alongside specimen type and preparation instructions. When a gated value is new/changed, an approval fieldset (source, approver role with the interim-approver guidance, effective window) appears per changed field; users without `enable_clinical_metadata` see an explicit notice that the server will reject the change. Server 422s render per-field under the inputs.
- The examination detail view replaces the C2-T2 "pending approval" note with the live per-field approval status for all four gated fields and an approval-history table (field, source, approver role, effective window).
- Users holding `enable_clinical_metadata` get an **approve current value** form (field picker + approval details) implementing the grandfather-but-review path; others see a permission notice. UI gating is usability only — the backend enforces authorization and approval requirements on every request.

## Tests

- `ClinicalMetadataGateTest` (13 tests, new) — gated entry without approval details rejected (422, nothing persisted) on create and update; entry with approval details by an `enable_clinical_metadata` holder succeeds and records approvals; `manage_catalog`-only actor rejected; non-gated updates, clearing, and unchanged-value resubmission allowed without approval; grandfathered value shows `pending_review` and is approved in place via the endpoint; approve endpoint denied (403) without the permission; expired approval surfaces `approval_expired`; approval audit event recorded with actor attribution.
- Existing-test adjustment (`CatalogExaminationApiTest` only): two payloads that set gated fields through the API without approval details were adjusted (gated fields removed from a price-record test payload; a preparation-instructions update replaced with the non-gated description field). Assertions were not weakened.

Results (this environment):

- Backend: `php artisan test --filter=Catalog` → **86 passed (484 assertions)**; full suite `php artisan test` → **380 passed (1939 assertions)**.
- Frontend: `npm run build` (tsc strict + vite) and `npm run lint` both pass.

## Acceptance-criteria verdicts

| Criterion | Verdict | Evidence |
|---|---|---|
| Each clinical metadata value has an identified approver/source | Verified (mechanism) | Approval records require source, approver identity + role label, and effective dates; status is exposed per field; approvals are auditable. Actual clinical values remain gated on laboratory-lead supply (A1-D07) — none were entered or seeded here. |
| Unapproved reference intervals and critical thresholds are not entered or enabled | Verified | Create/update reject new gated values without `enable_clinical_metadata` + approval details (422, nothing written); pre-gate values surface as `pending_review`, never `approved`; tests cover create, update, approve-endpoint denial, and expiry. |

## Clinical workflow review (2026-12-15)

The clinical workflow reviewer role reviewed this implementation read-only. Verdict: gate mechanism verified for API paths; the following findings were addressed in this package — approver role labels restricted to the four approved labels (server-enforced vocabulary, dropdown in the UI); approver name exposed in the API and shown in the approval-history table; specimen/preparation values marked with their approval status in the detail summary grid; approve-in-place form limited to fields with a stored, not-yet-approved value and showing the current value/status; edit form surfaces not-yet-approved stored fields; tests added for future-dated approvals, manage-only approve denial, edit-invalidates-prior-approval, and unrecognized role labels.

The review also recorded decisions that require clinic stakeholder confirmation and are **not** resolved by this package (no policy invented):

| # | Question | Owner role | Resolution point |
|---|---|---|---|
| 1 | May the same person enter and approve metadata (self-approval), by analogy to A1-D06's prohibition for results? Currently single-actor by construction (catalog_administrator holds both permissions). | Laboratory Lead / clinical governance | Before first real clinical value is entered; record as A1-D07 addendum |
| 2 | Must a distinct named approver be captured separately from the recorder, or is recorder + role label sufficient? | Laboratory Lead | Before C2/E1 activation |
| 3 | Who is the named Laboratory Lead individual, and where is interim delegation (esp. Designated Product Owner) documented? | Clinic operations / Laboratory Lead | Before interim approvals are used for real values |
| 4 | Review cadence/ownership for the `pending_review` backlog and expiring approvals (no worklist or alerting exists yet). | Laboratory Lead / quality lead | Before production activation |
| 5 | Should ordering/preparation display (C3) and orderability depend on approval status? `is_orderable_now` currently ignores it. | Laboratory Lead with clinic operations | Before C3 build |
| 6 | E1 snapshot contract: snapshot approved reference metadata at entry time only; behavior when none is approved. | Laboratory Lead | Before E1 build |
| 7 | Critical-threshold representation for E4 evaluation (free text vs structured). | Laboratory Director / clinical governance (A1-D08) | Before E4 build |

**Resolutions (2026-12-15, recommended standards; see [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md)):** #1 self-approval prohibited (recorder ≠ approver for real values; interim second holder/delegate required). #2 distinct named approver required separately from recorder (already enforced: approver identity + role label). #3 named Laboratory Lead recorded in the register before the first real value; interim delegation documented per approval. #4 `pending_review` backlog reviewed monthly by the Laboratory Lead; approvals flagged 30 days before expiry (worklist in C2 follow-up/F2). #5 orderability ignores approval status; C3 ordering/preparation display shows approval status and warns on `pending_review`. #6 E1 snapshots approved metadata at entry; if none approved, entry proceeds with an explicit missing-metadata flag. #7 structured thresholds preferred (comparator + threshold + unit); free text only where structured is impossible. Actual clinical values remain gated on laboratory-lead supply through this gate.

**Code alignment (2026-12-15):** #1 is **not yet enforceable in code** — examinations carry no entry-attribution (`entered_by`) column, so recorder ≠ approver cannot be checked; entry + approval by one `enable_clinical_metadata` holder under a recorded delegation label remains the interim behavior (documented in `ManageCatalogService`). Enforcing #1 requires entry-attribution schema (C2 follow-up). #5's display half is C3 scope (not started). The C2-T2 overlap standard (reject overlapping price/version windows at entry, 422; touching boundaries allowed) **is implemented** in `ManageCatalogService` with tests in `CatalogExaminationApiTest`/`CatalogPackageApiTest`.

## Out of scope / outstanding

- **Clinical values themselves** (reference intervals, critical thresholds, specimen/preparation text) remain gated on the laboratory lead supplying approved values with source/approver/effective dates (A1-D07). The named individual laboratory lead is still TBD; until identified, the interim approver roles above apply.
- **E1** (result entry) will snapshot approved reference metadata onto results; it must consume only `approved` values (see `approvedClinicalMetadataAt()`), never `pending_review` ones.
- **E4** critical-result follow-up depends on approved critical thresholds (A1-D08); no threshold is enabled by this package.
- Direct model/factory writes bypass the service gate by design (test fixtures, legacy import); such values surface as `pending_review` until approved through the endpoint.
- Browser-level Sanctum cookie flow was not exercised end-to-end in this environment (same limitation noted in C1-T2/C2-T2); the HTTP surface is covered by feature tests.
