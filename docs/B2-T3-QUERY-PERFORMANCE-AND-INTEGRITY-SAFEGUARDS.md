# B2-T3 — Query Performance and Integrity Safeguards

This document is the record for work package **B2-T3: Add query performance and integrity safeguards** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B2). Accountable roles: **Data-model agent** and **QA / test agent** (see [MULTI_AGENT_SKILLS.md](./MULTI_AGENT_SKILLS.md)). It builds on the normalized schema from B2-T1 ([B2-T1-NORMALIZED-LIS-ENTITIES.md](./B2-T1-NORMALIZED-LIS-ENTITIES.md)) and the enforced state machines from B2-T2 ([B2-T2-WORKFLOW-STATES.md](./B2-T2-WORKFLOW-STATES.md)). It does not approve clinic policy: gated values in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) remain gated and are not invented here.

## 1. Acceptance criteria and how each is met

| Criterion (plan section 5) | Evidence |
|---|---|
| Required operational identifiers are unique/searchable | B2-T1 uniques (`visit_number`, `order_number`, examination/package `code`, `accession_number`, `barcode_identifier`, nullable-unique `receipt_number`) plus lookup-by-identifier tests in `QueryPerformanceAndIntegritySafeguardsTest::test_operational_identifiers_are_searchable`. Patient identifiers are deliberately **not** unique (A1-D01 duplicate review); patient ID remains the stable internal key. |
| Indexes cover agreed search and queue predicates | Seven composite `(status, timestamp)` queue indexes added by migration `2026_12_14_000300` (section 2 below), on top of the B2-T1 single-column status indexes and patient search indexes. Index existence/columns are asserted by test. |
| Tests demonstrate constraints reject invalid relationships and duplicates | B2-T1 model tests (orphan FKs, restricted deletes, every uniqueness rule, order-line integrity) plus the new B2-T3 safeguard tests (section 4): bogus status values, unstamped exceptional states, self-references, and zero quantity/amount rows are rejected at the database. |

## 2. Indexes added

Migration `2026_12_14_000300_add_query_performance_and_integrity_safeguards` adds composite queue indexes for the status-plus-timestamp predicates that worklists use ([ARCHITECTURE.md](./ARCHITECTURE.md) sections 5–6: queue views derive from explicit workflow status and timestamps). No existing B2-T1 index is duplicated.

| Table | Index | Predicate served |
|---|---|---|
| `visits` | `visits_status_checked_in_at_index` `(status, checked_in_at)` | Visit queue ordered by check-in time |
| `orders` | `orders_status_created_at_index` `(status, created_at)` | Order queue ordered by placement |
| `ordered_examinations` | `ordered_examinations_status_created_at_index` `(status, created_at)` | Laboratory worklist ordered by work-item creation |
| `specimens` | `specimens_status_collected_at_index` `(status, collected_at)` | Collection worklist (collected, awaiting receipt) |
| `specimens` | `specimens_status_received_at_index` `(status, received_at)` | Receiving/bench worklist (received, awaiting processing) |
| `results` | `results_status_entered_at_index` `(status, entered_at)` | Review/authorization queue ordered by entry time |
| `payments` | `payments_status_received_at_index` `(status, received_at)` | Cashier/reversal queue ordered by receipt time |

Both specimen indexes are needed because collection and receipt are separate attributable events (A1-D05) with separate queues. No patient `email` index is added: email is not an approved search identifier (A1-D01); the approved patient predicates — system patient ID (primary key), visit number (unique), exact name + date of birth, and contact phone — are already indexed from B2-T1 and are now asserted by test.

## 3. Database integrity safeguards

The migration adds database-level backstops for invariants the B2-T2 enums/services already enforce, following the B2-T1 `order_items` precedent: SQLite `BEFORE INSERT/UPDATE` triggers with `RAISE(ABORT)` (test database) and MySQL `CHECK` constraints (production; enforced on MySQL 8.0.16+). Other drivers rely on the B2-T2 services, as documented in the migration. Every rule was verified against the services and the existing suite, which factory-creates rows directly in intermediate states; only rules that hold for every legitimate row are enforced.

SQLite foreign-key column migrations can rebuild a table and remove its triggers. Migration `2026_12_31_000006_restore_sqlite_workflow_integrity_triggers` reinstalls the ordered-work-item and payment trigger pairs after those schema changes; the safeguard tests verify the constraints remain active after a fresh full migration.

**Status value domains** (exactly the B2-T2 enum values):

- `visits.status` ∈ (`checked_in`, `in_progress`, `completed`, `cancelled`)
- `orders.status` ∈ (`placed`, `in_progress`, `completed`, `cancelled`)
- `ordered_examinations.status` ∈ (`pending`, `in_progress`, `completed`, `cancelled`)
- `payments.status` ∈ (`posted`, `reversed`)
- `specimens.status` ∈ (`awaiting_collection`, `collected`, `received`, `in_process`, `completed`, `rejected`, `recollection_required`)
- `results.status` ∈ (`draft`, `entered`, `needs_review`, `authorized`, `released`, `amended`)

**Status/timestamp/reason consistency** — only where the services always set the stamps and no legitimate row exists without them:

- `cancelled` visits/orders/work items require `cancelled_at` and a non-empty `cancellation_reason`.
- `recollection_required` specimens require `recollection_required_at` and a non-empty `rejection_reason`.
- `needs_review` results require `reviewed_at`; `authorized` results require `authorized_by` and `authorized_at`; `amended` results require `amended_at`.

**Self-reference guards:** `specimens.replaces_specimen_id <> id` and `payments.reverses_payment_id <> id`. On INSERT the id is not yet known to a SQLite trigger (NULL under AUTOINCREMENT), so these bite on UPDATE; the foreign keys plus the service creation flow (recollection/reversal link to an existing row) prevent self-reference at creation time.

**Quantity/amount guards:** `order_items.quantity > 0`, `package_items.quantity > 0`, `payments.amount <> 0` (negative amounts remain legal for reversal transactions).

**Deliberately not enforced at the database** (services still enforce them; existing tests factory-create these intermediate states without stamps, so a database rule would reject legitimate test fixtures):

- `visits completed ⇒ completed_at`
- `specimens rejected ⇒ rejected_at` / reason
- `payments reversed ⇒ reversed_at` / reason
- `results released ⇒ released_at`
- `payment_items.amount > 0` — allocation sign semantics for reversals are a C4 decision
- Reverse directions (stamp ⇒ status): stamps are historical facts that may legitimately survive later transitions (e.g. an amended result keeps `reviewed_at`)

These skipped rules should be revisited once factories/tests stamp intermediate states consistently.

## 4. Verification

- New tests (24 tests, 51 assertions) in `backend/tests/Feature/Modules/Shared/QueryPerformanceAndIntegritySafeguardsTest.php`: composite queue-index existence/columns, approved patient search indexes, lookup by every operational identifier, bogus-status rejection on insert (all six status tables) and update, unstamped/blank-reason exceptional states (cancelled visit/order/work item, recollection-required specimen, needs-review/authorized/amended results), self-reference rejection, zero quantity/amount rejection, and positive controls (stamped cancelled visit, authorized result, negative reversal payment, exact name+DOB patient search). Invalid raw status values are exercised via `DB::table()` because the models enum-cast `status` on read.
- Migration reversibility was exercised on a temporary SQLite database (`migrate:fresh`, rollback of `000300`, re-migrate, full rollback — all succeeded; temporary database removed).
- Full backend suite after B2-T3: **196 passed (802 assertions), 0 failures** (baseline before B2-T3: 172 passed), including all pre-existing B2-T1 model tests and B2-T2 service/enum tests.
- Known risk: the MySQL `CHECK` path is untested locally (no MySQL available; SQLite triggers are exercised by the suite), mirroring the B2-T1 order-line constraint. Verify on the first MySQL migration run; on MySQL < 8.0.16 the CHECKs are parsed but ignored and the B2-T2 services remain the enforcement layer.

## 5. Deliberately deferred

| Concern | Owning package |
|---|---|
| Worklist query implementations and UX using these indexes | D3-T1/D3-T2 |
| Patient search/merge flow using the approved identifiers | C1 |
| Payment allocation sign rules (`payment_items.amount`) | C4 |
| Stamp-consistency rules skipped above (completed/rejected/reversed/released) | Revisit when factories stamp intermediate states; services enforce meanwhile |
| Query-plan tuning against owner-supplied volumes (A1-D11, gated) | A2/F2 sizing |
| MySQL verification of CHECK constraints | First MySQL migration run |
