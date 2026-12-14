# B2-T1 — Normalized LIS Entities

This document is the schema record for work package **B2-T1: Implement normalized LIS entities** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B2). Accountable role: **Data-model agent** (see [MULTI_AGENT_SKILLS.md](./MULTI_AGENT_SKILLS.md)). It records what was built, the constraints that protect it, and what is deliberately deferred to later packages. It does not approve clinic policy: gated values in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (reference intervals and critical thresholds A1-D07/A1-D08, rejection-reason list A1-D05, retention periods A1-D10) remain gated and are not invented here.

## 1. Entity and relationship map

The core traceability chain follows [ARCHITECTURE.md](./ARCHITECTURE.md) section 6:

```mermaid
flowchart LR
    Patient --> Visit --> Order --> OrderItem --> OrderedExamination --> Specimen
    OrderedExamination --> Result --> ResultReview
    Result --> ResultRevision
    Specimen --> SpecimenEvent
    Examination --> PackageItem
    Package --> PackageItem
    OrderItem -. examination or package .-> Examination
    OrderItem -. examination or package .-> Package
    OrderedExamination -. provenance .-> Package
    OrderedExamination -. provenance .-> PackageItem
    Order --> Payment --> PaymentItem --> OrderItem
    Specimen -. recollection .-> Specimen
    Payment -. reversal .-> Payment
```

| Table | Owning module | Key relationships |
|---|---|---|
| `patients` | PatientRegistry | Has many visits. Demographics only; no unique constraint on name/DOB/phone (duplicates are reviewed, never auto-merged — A1-D01). |
| `visits` | Visits | Belongs to patient; unique `visit_number`; `registered_by` staff FK. |
| `examinations` | Catalog | Individually saleable definition; unique `code`; nullable `reference_range` / `critical_threshold` columns exist for approved values only (A1-D07 — no values seeded). |
| `packages` / `package_items` | Catalog | Bundle + components; unique `code`; `unique(package_id, examination_id)`. |
| `orders` | Orders | Belongs to visit; unique `order_number`; `ordered_by` staff FK. |
| `order_items` | Orders | Billable line: exactly one of `examination_id` / `package_id` matching `line_type`, with description/price snapshots frozen at order time. |
| `ordered_examinations` | Orders | Resolved work items; link to source order item, examination, and (for package purchases) package + package item provenance; `unique(order_item_id, examination_id)`. |
| `payments` / `payment_items` | Orders | Amount/method/receipt (`receipt_number` unique when set); `reverses_payment_id` self-FK supports reversal-as-new-transaction (A1-D04). Posting rules are C4. |
| `specimens` | Specimens | Belongs to ordered examination; unique `accession_number` and opaque `barcode_identifier` (no demographics); `replaces_specimen_id` self-FK for recollection linkage. |
| `specimen_events` | Specimens | Append-only collection/receipt/rejection/routing history (model guard throws on update/delete, following the `AuditEvent` precedent). |
| `results` | Results | One result per ordered examination (`unique(ordered_examination_id)`); value/unit/reference-range snapshot/flag/entry source; amendments are revisions, never overwrites. |
| `result_reviews` / `result_revisions` | Results | Append-only review decisions and amendment history (prior/replacement values, required reason, actor, time). |

Models live under `backend/app/Modules/<Module>/Models/` with explicit foreign keys, casts, and `newFactory()` overrides (the `Patient`/`User` precedent). Migrations live in `backend/database/migrations/` in foreign-key-safe order and record their owning module in the docblock (A2-T1 section 3). The pre-existing unreleased `patients` scaffold migration was extended in place; no released data depended on its id+timestamps-only shape.

## 2. Integrity rules enforced by the schema

- **Foreign keys with `restrictOnDelete` everywhere** on clinical/financial records: parents with children cannot be deleted, and children cannot reference nonexistent parents. No cascade deletes of traceable records.
- **Uniqueness:** `visit_number`, `order_number`, examination/package `code`, `accession_number`, `barcode_identifier`, `receipt_number` (nullable-unique), `unique(package_id, examination_id)`, `unique(order_item_id, examination_id)`, `unique(payment_id, order_item_id)`, `unique(results.ordered_examination_id)`.
- **Order-line integrity:** exactly one of `examination_id`/`package_id` set, matching `line_type`. Laravel 11's `Blueprint` has no `check()` builder, so the migration issues driver-specific enforcement: SQLite `BEFORE INSERT/UPDATE` triggers (test database) and a MySQL `CHECK` constraint (production). Other drivers must enforce the same invariant in the C3 order-placement service; the migration documents this rather than silently allowing invalid lines.
- **Snapshots:** `order_items` freeze `description_snapshot`, `unit_price_snapshot`, `quantity`, `line_total_snapshot`; `ordered_examinations` freeze `description_snapshot` and `specimen_type_snapshot`. Later catalog edits cannot rewrite historical orders (verified by test).
- **Append-only history:** `specimen_events`, `result_reviews`, and `result_revisions` have no `updated_at` and their models throw on update/delete (AuditEvent precedent).
- **Indexes** support the agreed lookups: patient name+DOB candidate search `(last_name, first_name, date_of_birth)` and `contact_phone`; visit/order/specimen status and timestamp predicates for worklists.

## 3. Provisional status values (finalized in B2-T2)

Status columns are plain strings holding the [ARCHITECTURE.md](./ARCHITECTURE.md) section 7 baseline values (for example specimen `awaiting_collection`, result `draft`). They are **schema placeholders only**: B2-T2 owns the approved state machines, allowed transitions, and transaction-backed services, and A1-D03 requires invalid transitions to return explicit conflicts. No transition logic, policies, controllers, or routes were built in B2-T1.

> **Update (B2-T2):** the state machines, enums, transition services, and timestamp/reason columns are now implemented — see [B2-T2-WORKFLOW-STATES.md](./B2-T2-WORKFLOW-STATES.md). The status strings above remain the persisted values; the enums are the enforced contract.

## 4. Deliberately deferred

| Concern | Owning package |
|---|---|
| Workflow states, transitions, timestamps, transaction services | B2-T2 |
| Search/worklist index tuning beyond the baseline above | B2-T3 |
| General audit-event instrumentation for new modules | B3-T1 (identity/access slice already exists from B1-T3) |
| Legacy record mapping/import | B3-T2 |
| Visit-number generation, patient search/merge flow | C1 |
| Catalog CRUD, package versioning, pricing rules | C2 |
| Order placement, package resolution, overlap decisions, idempotency | C3 |
| Payment posting, receipt generation, reversals | C4 |
| Specimen collection/receipt/rejection workflows, label printing | D1–D2 |
| Result entry/review/authorization/release/amendment workflows | E1–E4 |
| Delivery events, critical-result follow-up, QC/reagent records | E3/E4, F1 |

## 5. Verification

- New model tests (43 tests, 97 assertions) under `backend/tests/Feature/Modules/<Module>/` cover: full-chain traceability in both directions, orphan FK rejection, restricted parent deletes, every uniqueness rule, order-line integrity (both-set / neither-set / type-mismatch), snapshot independence from catalog edits, recollection linkage, append-only guards, and patient name+DOB candidate search.
- Full backend suite after B2-T1: **120 passed (560 assertions), 0 failures**, including all pre-existing IdentityAccess and PatientRegistry tests.
- Known risk: the MySQL `CHECK` constraint path is untested locally (SQLite triggers are exercised by the suite); verify on the first MySQL migration run.
