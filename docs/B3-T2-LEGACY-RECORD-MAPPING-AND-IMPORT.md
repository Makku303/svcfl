# B3-T2 — Map and Import Legacy Records

## Status and use

This document is the canonical record for work package **B3-T2: Map and import legacy records** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic B, and section 4, story B3). It inventories the legacy snapshot (`svcl_backup_20261106/`, a reference snapshot that is never run or modified — see [A1-T1-CURRENT-WORKFLOW-REVIEW.md](./A1-T1-CURRENT-WORKFLOW-REVIEW.md) §1.2), defines the source-to-target mapping, and records the repeatable, idempotent import built for this package.

Accountable roles for this package: **Data-model agent** (legacy inventory, source mapping, import schema, source-identifier preservation) and **Workflow / backend agent** (repeatable import command, validation, exception reporting, idempotency, transactional service). The orchestrator followed both role boundaries directly; no separate subagent delegation occurred (the mapping, schema, and import service are tightly coupled, and the plan assigns ownership, not separate people).

Policy basis: [A1-D13](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (documented source mapping; repeatable, idempotent imports; useful legacy IDs preserved as legacy references; zero unexplained reconciliation differences or signed-off exceptions; rollback rehearsed before cutover — reconciliation/cutover itself is B3-T3), [A1-D02](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (legacy `diagnostics.id` preserved as a legacy reference only, never reused as a visit/order number), [A1-D04](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (legacy "OR NO" migrated as-is into a legacy-reference field, never as a receipt number), and [A1-D01](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (possible duplicate patients are reviewed, never auto-merged).

Scope boundary: this package builds the mapping and the import mechanism and proves it against representative legacy-shaped data. It does **not** perform the production cutover, reconcile production totals, or retire legacy result-entry paths — those are [B3-T3](./DEVELOPMENT_PLAN.md) (operations / integration + clinical workflow reviewer). No legacy result values are imported (see §2.5): the legacy result path never persisted a complete workflow, and any historical results that exist outside this repository are a B3-T3/clinic decision, not an assumption here.

## 1. Legacy inventory

Evidence: legacy migrations and models in `svcl_backup_20261106/`, mapped in [A1-T1-CURRENT-WORKFLOW-REVIEW.md](./A1-T1-CURRENT-WORKFLOW-REVIEW.md) §§1–4. The legacy application is a Laravel Breeze-era app with five models (`Diagnostics`, `Results`, `Packages`, `IndividualTest`, `User`); only `IndividualTest → Packages` has a defined relationship.

| Legacy table | Shape (from migrations) | Role in legacy app | Import disposition |
|---|---|---|---|
| `diagnostics` | `id`, unique `key` (UUID), `name`, `age` (string), `gender`, `contact`, `address`, `email`, `reqphysician`, `package1`–`package4`, `individualTest1`–`individualTest7` (free-text names), split name/address columns (`firstName`, `lastName`, `houseBuildingNo`, `streetName`, `barangaySubdivision`, `cityMunicipality`, `region`, `zipCode`), timestamps | One row per public intake submission: demographics + requesting physician + selected package/test **names as strings**. Staff lookup reused `diagnostics.id` as "REQUEST NO". Repeat submissions for the same person always created new rows. | **Imported** as patient + visit + order + order items + ordered examinations (§3). |
| `packages` | `id` (increments), `packageName` (no timestamps, no uniqueness) | Catalog of bundle names shown on the intake form (deduplicated in PHP by name). No price, active flag, or components of its own. | **Imported** as catalog `packages` (§2.2). |
| `individualtest` | `id` (increments), `individualTest` (name), nullable `packageId` FK → `packages.id` (`nullOnDelete`) | Catalog of individual test names; `packageId` suggests an intended package→component link. No price or metadata. | **Imported** as catalog `examinations`; `packageId` becomes `package_items` (§2.2). |
| `users` | `id`, `name`, unique `email`, `password` (non-nullable), `role` (default `client`), `lname`, `isActive`, timestamps | Staff auth table **conflated with patients**: intake inserted a `users` row (name + email only, no password) for every new email. Roles were never enforced. | **Not imported as staff.** Patient-derived rows are represented by the imported `patients` record from `diagnostics`; staff accounts are re-created under B1, never migrated from this table (§2.4). |
| `results` | **No migration exists.** The `Results` model is a single wide record (~100 analyte columns plus `patientNo`/`requestNo`/`orNo` free-text fields) extending `Authenticatable`, with no relationship to `diagnostics`. | Result entry was non-functional: 14 of 15 staff pages had inert SAVE buttons; the one submitting page (bloodtype) posted to a broken handler (`ResultsController::store()` has a missing import and `>`-instead-of-`=>` typos) with no table to write to. | **Unsupported — reported, never imported** (§2.5). |
| `password_reset_tokens`, `sessions`, `cache`, `jobs` | Laravel framework tables | Auth/session/queue plumbing. | **Out of scope** — framework state, not clinical/financial records. |

## 2. Mapping decisions

### 2.1 Catalog: `packages` and `individualtest` → `examinations` / `packages` / `package_items`

Target catalog tables (B2-T1) require a unique `code` and a `name`; legacy catalog rows have only a name and no price, specimen type, or preparation metadata.

- Each distinct legacy package name becomes one target `packages` row: `name` = legacy `packageName`, `code` = `LEGACY-PKG-<legacy id>` (first row for a duplicated name wins; later duplicates are reported as exceptions, §4), `unit_price` = `0.00` (legacy had no prices — **no price is invented**; C2 owns pricing), `is_active` = `true`, `description` = null.
- Each distinct legacy individual-test name becomes one target `examinations` row: `name` = legacy `individualTest`, `code` = `LEGACY-EXAM-<legacy id>`, `unit_price` = `0.00`, `is_active` = `true`, `specimen_type`/`preparation_instructions`/`reference_range`/`critical_threshold` = null (A1-D07 gated values are never invented or carried over from legacy templates).
- Each legacy `individualtest.packageId` link becomes one target `package_items` row (`package_id`, `examination_id`, `quantity` = 1), provided both names resolved. A link whose package name was a duplicate, or whose test name was a duplicate, is reported as an exception rather than guessed.
- Name matching is **exact after trimming whitespace** (case-sensitive). The legacy form deduplicated by exact name (`unique('packageName')`), so exact matching reproduces legacy semantics; near-matches are reported as unresolved selections for staff review, never fuzzy-matched.

### 2.2 Intake rows: `diagnostics` → patient + visit + order

Each legacy `diagnostics` row is one historical intake. It maps to exactly one target patient, one visit, and one order:

| Legacy `diagnostics` field | Target | Rule |
|---|---|---|
| `firstName` / `lastName` | `patients.first_name` / `last_name` | Split columns preferred; fall back to splitting `name` on the last space. Either part may be null when unknown (target columns are nullable by design). |
| `name` | (fallback only) | Used only when split columns are empty. |
| `age` | — | **Not imported.** Legacy `age` is a free string captured at intake with no date of birth; deriving a birth date from it would fabricate clinical identity data. Recorded as an unsupported field (§2.6). |
| `gender` | `patients.sex` | Copied as-is (trimmed); empty → null. No value list is invented. |
| `contact` | `patients.contact_phone` | Copied as-is (trimmed); empty → null. |
| `email` | `patients.email` | Copied as-is (trimmed, lower-cased); empty → null. Not unique in target (duplicates are reviewed, A1-D01). |
| `address` / split address columns | `patients.address` | Split columns joined when present; otherwise the concatenated `address`. Empty → null. |
| `reqphysician` | — | **Not imported as a structured field.** The target schema has no requesting-physician column (ordering clinician is a C3 concern); the value is preserved in the import record's source snapshot (§3.3) for B3-T3 review. |
| `key` (UUID) | `legacy_import_records.source_key` | Preserved verbatim; part of the idempotency key (§3.2). |
| `id` | `legacy_import_records.source_id` + visit/order legacy references | Preserved as a legacy reference only (A1-D02) — never reused as a visit or order number. |
| `package1`–`package4`, `individualTest1`–`individualTest7` | `order_items` + `ordered_examinations` | Each non-empty selection becomes one order item (§2.3). Empty slots are skipped. |
| `created_at` | `visits.checked_in_at`, `orders.created_at` | The intake timestamp is the closest legacy equivalent of check-in/order time. |

Target visit/order numbering follows A1-D02 formats with a legacy namespace so migrated numbers can never collide with live numbering:

- `visit_number` = `LEGACY-<diagnostics id>` padded to the `YYYYMMDD-####` shape is **not** used; instead the importer allocates `LEGACY-VISIT-<id>` … — see §3.1 for the exact deterministic scheme. The essential invariant: numbers are deterministic functions of the legacy source id, unique, and disjoint from the live `YYYYMMDD-####` sequence.
- `order_number` likewise deterministic from the legacy source id.
- `visits.registered_by` and `orders.ordered_by` require a staff user (FK `restrictOnDelete`). Legacy intakes were anonymous public submissions with no staff actor, so the import requires an explicit `--actor=<user id>` (an active staff account) recorded as the importing actor; migrated visits/orders reference that actor. No actor is invented.
- Initial states: visit `checked_in`, order `placed`, ordered examinations `pending` — the B2-T2 initial states. Legacy rows carry no lifecycle state, so no later state is inferred. (Whether historical intakes should be closed as completed is a B3-T3 cutover decision, not assumed here.)

### 2.3 Selections: free-text names → order items and work items

For each non-empty `packageN` / `individualTestN` slot, in slot order:

- **Package slot** → one `order_items` row (`line_type = 'package'`, `package_id` resolved by exact name, `description_snapshot` = legacy name, `unit_price_snapshot` = `0.00`, `quantity` = 1, `line_total_snapshot` = `0.00`), then one `ordered_examinations` work item per component of that package (`package_items`), each with `description_snapshot` = component examination name and `specimen_type_snapshot` = null. A package with no components creates the order item with **zero** work items and is reported as an exception (ambiguous: the legacy catalog link may simply be missing).
- **Individual-test slot** → one `order_items` row (`line_type = 'examination'`, `examination_id` resolved by exact name, snapshots as above) and one `ordered_examinations` work item.
- **Unresolved name** (no catalog row with that exact name): the selection is **not** imported as a guessed examination/package. The diagnostics row is still imported (patient/visit/order), the unresolved selection is recorded as an exception on the import record, and the row's status is `imported_with_exceptions` (§4). Staff resolve these by adding/correcting catalog entries and re-running the import — the retry path (§3.2) then completes the row.
- **Duplicate selection within one row** (same name in two slots, or the same examination both standalone and via a package): the target `unique(order_item_id, examination_id)` constraint forbids duplicate work items per line, and overlap policy is C3. The importer keeps the first occurrence per order item and reports later duplicates as exceptions; it never silently drops or merges them.

### 2.4 `users` → not imported as staff

Legacy `users` conflates staff logins with patient-derived rows (name + email, no password, role defaulting to `client` and never enforced). Importing them as staff accounts would create credential-less logins and repeat the conflation A1-T1 flagged. Therefore:

- No target `users` rows are created from legacy `users`.
- Patient-derived `users` rows are fully represented by the imported `patients` record from the matching `diagnostics` row (same name/email).
- Genuine legacy staff accounts, if any exist in production data, must be re-created under the B1 lifecycle by an administrator; the import reports the legacy `users` count for B3-T3 reconciliation but migrates none of them.

### 2.5 `results` → unsupported, reported, never imported

There is no legacy `results` table (no migration), the only submitting handler is broken, and 14 of 15 entry pages submit nothing. Any `results` data in a production legacy database would therefore be partial (at most bloodtype attempts) and unlinkable: the model's `patientNo`/`requestNo` are free text that no code derives from `diagnostics`, and there is no foreign key.

Decision: **legacy result values are not imported by B3-T2.** The import inventories the legacy `results` table when present (row count) and reports it as an unsupported source with an exception entry, so B3-T3/clinic stakeholders decide explicitly whether historical results exist elsewhere (paper, another system) and how they are handled. Importing unattributable free-text analyte columns into per-examination `results` rows would fabricate traceability the legacy system never had. This also keeps the B3-T2 invariant intact: no migrated record can bypass review/authorization, because no result rows are created at all.

### 2.6 Unsupported and ambiguous cases (summary)

| Case | Handling |
|---|---|
| Legacy `results` table/rows | Counted and reported as unsupported; never imported (§2.5). |
| `diagnostics.age` (no DOB) | Not imported; no birth date derived (§2.2). |
| `diagnostics.reqphysician` | Preserved in source snapshot only; no target column (§2.2). |
| Selection name with no catalog match | Exception on the row; row imported without that selection; retry after catalog fix (§2.3). |
| Duplicate catalog names (`packages`/`individualtest`) | First row wins; duplicates reported as exceptions (§2.1). |
| Package with no components | Order item imported, zero work items, exception reported (§2.3). |
| Duplicate selection within a row | First occurrence kept; duplicates reported as exceptions (§2.3). |
| Missing/blank `key` or unparseable row | Row rejected with an exception; no partial patient/visit/order (§4). |
| Legacy `users` rows | Counted for reconciliation; never imported as staff (§2.4). |
| Legacy "OR NO" (`results.orNo`) | No `results` import exists to carry it; per A1-D04 it would be a legacy-reference field, never a receipt number. Recorded here so B3-T3 does not mistake it for payment data. There are no legacy payments to import (no payment table existed). |

## 3. Import design

### 3.1 Deterministic identifiers

All migrated operational identifiers are deterministic functions of the legacy source id, which makes reruns naturally idempotent and keeps migrated numbering disjoint from live numbering (A1-D02):

| Target field | Value |
|---|---|
| `examinations.code` (legacy catalog) | `LEGACY-EXAM-<legacy individualtest id>` |
| `packages.code` (legacy catalog) | `LEGACY-PKG-<legacy packages id>` |
| `visits.visit_number` | `LEGACY-VISIT-<diagnostics id>` |
| `orders.order_number` | `LEGACY-ORD-<diagnostics id>` |

### 3.2 Idempotency and retry

Every source record gets one row in `legacy_import_records`, keyed by `(source_table, source_key)` where `source_key` is the legacy `diagnostics.key` UUID for intake rows and `LEGACY-<id>` for catalog rows. The unique constraint on `(source_table, source_key)` is the idempotency backbone:

- **First run** creates the target records and the import record (`status = imported` or `imported_with_exceptions`) in one transaction per source record.
- **Rerun** finds the existing import record and skips the source record (`skipped` count) — no duplicate patients, visits, orders, or catalog rows are created, even if the command is run twice concurrently against the same source snapshot (the unique constraint plus per-record transactions make the second writer fail safe; see §5).
- **Retry after fixing exceptions**: a row in `imported_with_exceptions` (or `failed`) is reprocessed on the next run. Reprocessing is **additive only**: already-created target records are reused (found via the deterministic identifiers in §3.1), missing pieces (e.g. a previously unresolved selection) are added, and nothing is updated or deleted. When all exceptions clear, the row's status becomes `imported`.
- **Changed source data**: if a legacy row's content changes between runs (same `key`, different selections), the additive retry adds new selections but never removes or edits previously imported ones. Source snapshots (§3.3) make such drift visible to B3-T3 reconciliation. Legacy data is expected to be frozen at cutover; drift handling beyond visibility is a B3-T3 decision.

### 3.3 Import bookkeeping schema

Two tables, owned by the module that owns the import use case (Operations per [ARCHITECTURE.md](./ARCHITECTURE.md) module ownership — audit/operations infrastructure; the import is an operational migration tool, not a clinical workflow):

- `legacy_import_runs` — one row per command execution: actor (importing staff user), `dry_run` flag, status (`running`/`completed`/`failed`), per-source counts (read/imported/skipped/exceptions), `started_at`/`finished_at`, and a free-text `notes` field. Dry runs also write a run row (with `dry_run = true`) so exception reports are attributable; a dry run writes **no** clinical/financial/catalog records.
- `legacy_import_records` — one row per source record per source table: `source_table`, `source_key`, `source_id`, `status` (`pending`/`imported`/`imported_with_exceptions`/`failed`), nullable FKs to the created target records (`patient_id`, `visit_id`, `order_id`, `examination_id`, `package_id`), `exceptions` (JSON list of `{code, message, field}`), `source_snapshot` (JSON of the legacy row as read — the preservation mechanism for fields with no target column, e.g. `reqphysician`, `age`), `import_run_id` (last run that touched the record), timestamps. Unique `(source_table, source_key)`.

Models: `App\Modules\Operations\Models\LegacyImportRun` and `LegacyImportRecord` (no factories needed; the import service is the only writer).

### 3.4 Source access

The importer reads the legacy database through a dedicated `legacy` connection (`config/database.php`, env `LEGACY_DB_*`, documented in `.env.example`). The legacy snapshot directory is never used as a runtime database and never modified. For SQLite legacy databases the connection is a plain file path; for MySQL it is a standard host/database/credentials set. The import only ever **reads** the source connection (`SELECT`s); all writes go to the default connection.

### 3.5 Command and service

- `php artisan legacy:import [--dry-run] [--actor=<user id>] [--json]` — the repeatable import command (Workflow/backend role). `--actor` is required for a real run (it becomes `registered_by`/`ordered_by` and the audit actor); a dry run may omit it. `--json` emits the run summary as JSON for scripting/B3-T3 reconciliation.
- `App\Modules\Operations\Services\ImportLegacyRecordsService` — the application service behind the command. It inventories the source, processes catalog rows first (so intake selections can resolve), then intake rows, each in its own transaction, and returns a structured summary (counts per source, exceptions per record). Controllers are not involved; this is a console/operations use case.
- **Audit**: a completed real run emits one `legacy_import.completed` audit event (new `AuditAction` case) attributed to the actor, with run id and counts in details — no patient demographics or clinical values. The event is written inside the final transaction of the run; a failed run emits `legacy_import.failed` is **not** added (the run row itself is the failure record, and partial per-record successes are committed history that must remain attributable — see §5).

## 4. Validation and exception reporting

Validation happens per source record before any write for that record; failures become exceptions, never partial writes and never silent skips:

| Exception code | Meaning | Row outcome |
|---|---|---|
| `missing_source_key` | `diagnostics.key` empty | `failed` — no target records |
| `invalid_email` | Non-empty email fails validation | `failed` — no target records (email is copied to patients; a malformed value must not enter the registry) |
| `unresolved_package` / `unresolved_examination` | Selection name has no catalog match | Row imported without that selection; `imported_with_exceptions` |
| `duplicate_catalog_name` | Later catalog row repeats a name | Catalog row skipped (first wins); exception on that catalog record |
| `package_without_components` | Package selection resolved but package has no components | Order item imported with zero work items; `imported_with_exceptions` |
| `duplicate_selection` | Same selection repeated within one intake row | First kept, repeats reported; `imported_with_exceptions` |
| `unsupported_results_table` | Legacy `results` rows exist | Run-level exception in the summary; no records imported from it |
| `processing_failed` | Unexpected error while processing the record | That record's transaction rolls back; `failed` with the error message; run continues with the next record |

The dry run executes the full mapping/validation pipeline against the source and reports exactly what a real run would do — counts of records that would be imported, skipped (already imported), and exceptions per record — while writing only its `legacy_import_runs` row. Dry-run exception lists are therefore trustworthy pre-cutover evidence for B3-T3.

## 5. Transaction and failure semantics

- **Per-record transactions**: each source record (and its target patient/visit/order/items/work items, or catalog row) is written in its own transaction. A failure rolls back only that record; previously imported records stay imported and attributable. There is deliberately no single mega-transaction: a legacy import over thousands of rows must be resumable, and resumability requires committed progress.
- **Run-level failures** (source connection unavailable, missing `--actor` for a real run, actor not an active staff account): the command fails before processing any record, marks the run `failed`, and exits non-zero. No target records are written.
- **Concurrency**: two simultaneous runs against the same source snapshot race on the `(source_table, source_key)` unique constraint and the deterministic identifier uniques; the loser fails that record with `processing_failed` and can simply be rerun (it will skip). Operational guidance: run one import at a time (B3-T3 runbook).
- **Rollback of a completed import**: there is no destructive rollback command. Undoing a migrated record means deleting it through normal application controls (FK `restrictOnDelete` prevents deleting parents with children, so teardown must be child-first) — rehearsed as part of B3-T3 cutover preparation. The import records table is the map for any such teardown.

## 6. Acceptance-criteria verification

B3-T2 criteria (DEVELOPMENT_PLAN.md §5): *"Mapping is documented; dry run identifies unsupported/ambiguous records; rerunning the import does not duplicate migrated records; source identifiers are preserved where useful."* Subtask scope: *"Legacy inventory, source mapping, repeatable import commands, validation, exception reporting, and idempotency."*

| Criterion element | Evidence |
|---|---|
| Mapping is documented | This document: §1 inventory, §2 field-level mapping and decisions, §2.6 unsupported/ambiguous table. |
| Dry run identifies unsupported/ambiguous records | `LegacyImportTest::test_dry_run_reports_exceptions_without_writing_target_records` — unresolved selections, duplicate catalog names, package-without-components, and the unsupported `results` inventory all appear in the dry-run summary; zero target records written. |
| Rerunning does not duplicate | `test_rerunning_the_import_does_not_duplicate_migrated_records` — second run reports all rows `skipped`; patient/visit/order/catalog counts unchanged. |
| Source identifiers preserved | `legacy_import_records.source_key`/`source_id` hold the legacy UUID/id for every record; deterministic `LEGACY-*` visit/order/catalog identifiers (§3.1); `source_snapshot` preserves unmapped fields (`age`, `reqphysician`). Asserted in `test_import_maps_a_diagnostics_row_to_patient_visit_order_and_work_items`. |
| Validation & exception reporting | §4 codes; asserted per-code in the test suite. |
| Repeatable command | `legacy:import` with `--dry-run`/`--actor`/`--json`; exercised end-to-end via `Artisan::call` in tests and a manual smoke run (§7). |

## 7. Test evidence

Run from `backend/` (2026-12-15): `php artisan test --filter=LegacyImportTest` → **9 passed (107 assertions)**; full suite `php artisan test` → **219 passed (1015 assertions)**, 0 failures (210 baseline + 9 new). Pint formatting applied to all new/changed PHP files.

Manual smoke evidence: a throwaway legacy SQLite database seeded with representative `diagnostics`/`packages`/`individualtest`/`users`/`results` rows was imported with `legacy:import --dry-run` and then for real (twice) against a throwaway target database. Dry run reported the empty-package, unresolved-selection, and unsupported-results exceptions with no target writes; the real runs produced 2 patients / 2 visits (`LEGACY-VISIT-1`, `LEGACY-VISIT-2`) / 2 orders / 3 work items / 2 packages / 3 examinations, 2 `legacy_import.completed` audit events, and an idempotent second run (all catalog rows skipped, clean intake skipped, exception rows retried). Both databases and all smoke scripts were deleted afterwards.

## 8. Unresolved decisions and residual risks

- **Production legacy data shape**: this package was built and tested against the legacy *schema* with representative synthetic rows. Whether production legacy databases contain additional columns, larger volumes, or `results` rows is unknown until B3-T3 inventories the real source. The importer reads by column name and tolerates missing optional columns (split name/address), but a production dry run is the required first step before any real import.
- **Historical intake closure**: migrated visits/orders start in `checked_in`/`placed` (§2.2). **Resolved 2026-12-15** (A1-D13 standard): historical migrated visits/orders are closed as `completed` at cutover as an administrative runbook action (B3-T3 §6) — the importer itself still infers no closure.
- **Catalog pricing/metadata**: migrated catalog rows carry `0.00` prices and null clinical metadata. C2 (catalog administration) owns assigning approved prices/metadata before migrated examinations/packages are orderable in live workflows; until then they are import provenance, not sellable catalog entries. (They are created `is_active = true` so selections resolve; C2/B3-T3 may deactivate them.)
- **Duplicate patients**: repeat legacy intakes for the same person become separate target patients (A1-D01: never auto-merge). Duplicate review/merge is C1; the import preserves source keys so reviewers can find candidate duplicates.
- **Legacy `results` disposition**: §2.5 reports and does not import. **Resolved 2026-12-15** (A1-D13 standard): historical results found outside the legacy database are re-entered only through the authorized E1–E3 workflow or formally excluded by signed-off exception — never bulk-imported without provenance. Out of B3-T2 scope.
- **Rollback rehearsal**: §5 defines the teardown path; rehearsing it against production-shaped data is B3-T3.

## Decision history

- **2026-12-15:** B3-T2 established. Legacy inventory and field-level mapping documented (this file); `legacy_import_runs`/`legacy_import_records` bookkeeping schema (Operations-owned); `ImportLegacyRecordsService` + `legacy:import` command with dry-run, per-record transactions, exception reporting, additive retry, and deterministic `LEGACY-*` identifiers; legacy `results`/`users` explicitly not imported (reported instead); `legacy_import.completed` audit action added.
