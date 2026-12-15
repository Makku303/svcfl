# A1-T1 — Current Workflow Map

## Status of this document

This is a code-evidence review for work package A1-T1 (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic A). It maps what the repository code actually does today, in both the legacy snapshot and the current application. It is **not** clinic sign-off, not a statement of clinic standard operating procedures, and not approval of any clinical, payment, or authorization rule. Undocumented or conflicting steps are recorded as open questions in [section 6](#6-open-questions-requiring-clinic-confirmation) and cross-referenced to the decision register in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (IDs A1-D01–A1-D14). Decisions A1-D01–A1-D14 were approved on 2026-12-11 in that register (with gated clinical/legal values still pending owner supply); this review cross-references them without restating them as requirements.

Target-design concepts (patients, visits, orders, specimens, results, payments, audit history) come from [ARCHITECTURE.md](./ARCHITECTURE.md) and are used only as a comparison baseline. They are not claims about existing behavior.

## 1. Scope and evidence

### 1.1 What was reviewed

| Area | Legacy snapshot | Current application |
|---|---|---|
| Routes | [routes/web.php](../svcl_backup_20261106/routes/web.php), [routes/auth.php](../svcl_backup_20261106/routes/auth.php) | [backend/routes/api.php](../backend/routes/api.php), [backend/routes/web.php](../backend/routes/web.php) |
| Controllers / requests / policies | [DiagnosticsController](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php), [ResultsController](../svcl_backup_20261106/app/Http/Controllers/ResultsController.php), [PackagesController](../svcl_backup_20261106/app/Http/Controllers/PackagesController.php), [IndividualTestController](../svcl_backup_20261106/app/Http/Controllers/IndividualTestController.php), [UserController](../svcl_backup_20261106/app/Http/Controllers/UserController.php) | [PatientController](../backend/app/Http/Controllers/Modules/PatientRegistry/Http/Controllers/Api/V1/PatientController.php), [StorePatientRequest](../backend/app/Http/Requests/Modules/PatientRegistry/Http/Requests/StorePatientRequest.php), [PatientPolicy](../backend/app/Policies/PatientPolicy.php) |
| Models | [Diagnostics](../svcl_backup_20261106/app/Models/Diagnostics.php), [Results](../svcl_backup_20261106/app/Models/Results.php), [Packages](../svcl_backup_20261106/app/Models/Packages.php), [IndividualTest](../svcl_backup_20261106/app/Models/IndividualTest.php), [User](../svcl_backup_20261106/app/Models/User.php) | [Patient](../backend/app/Models/Patient.php), [User](../backend/app/Models/User.php) |
| Migrations | `svcl_backup_20261106/database/migrations/` (10 files; see [diagnostics migration](../svcl_backup_20261106/database/migrations/2024_07_05_053700_create_diagnostics_table.php), [packages migration](../svcl_backup_20261106/database/migrations/2024_07_08_000003_create_packages_table.php), [individualtest migration](../svcl_backup_20261106/database/migrations/2024_07_13_000004_create_individualtest_table.php)) | `backend/database/migrations/` (users, cache, jobs, personal access tokens, patients) |
| Views / pages | Intake form, 15 admin diagnostic pages, 17 public result pages (see section 2) | [frontend/src/App.tsx](../frontend/src/App.tsx) (stock Vite template), [frontend/src/api/client.ts](../frontend/src/api/client.ts), [backend/resources/views/welcome.blade.php](../backend/resources/views/welcome.blade.php) |
| Tests | `svcl_backup_20261106/tests/` (Breeze auth/profile scaffolding) | `backend/tests/` (health endpoint + placeholder); no frontend tests |

Method and limits: static code inspection only (routes, controllers, models, migrations, views, tests, git history). No clinic SOPs, interviews, production database, or runtime behavior were available to this review, so "absent in code" means absent from the repository evidence — clinic staff may perform steps outside the system (for example on paper) that this review cannot confirm or deny. No patient data is reproduced; only code structure is cited.

### 1.2 Legacy vs. current determination

**Determination: `svcl_backup_20261106/` is a superseded legacy snapshot, not the current application. `backend/` + `frontend/` are the current application, at an early foundation/scaffold stage.**

Evidence:

- [ARCHITECTURE.md](./ARCHITECTURE.md) (module ownership section) states the repository's new application is separate and that "`svcl_backup_20261106` is a legacy reference snapshot and is not the implementation baseline."
- [QUICK_START.md](./QUICK_START.md) states: "`svcl_backup_20261106` is a legacy/reference snapshot only: do not run, modify, or treat it as the new application's implementation."
- Git history: `backend/` and `frontend/` were added as new scaffolds in recent commits (`3e399f1` backend structure, `5ddd76c` frontend setup, `2463d7c` API routes/health test), while the legacy directory was not part of those changes.
- Structure differs fundamentally: the legacy snapshot is a server-rendered Laravel Breeze monolith (Blade views, session auth, `laravel/breeze` in its [composer.json](../svcl_backup_20261106/composer.json)); the current application is an API-only Laravel backend ([backend/composer.json](../backend/composer.json) adds Sanctum and JWT auth, no Breeze) plus a separate React/Vite frontend ([frontend/package.json](../frontend/package.json)). No legacy controller, model, migration, or view was carried into `backend/`; the only carried-over concept is an empty `patients` shell (see section 2.1).
- The legacy directory name itself carries a snapshot date (`20261106`), consistent with a backup taken before the new application was scaffolded.

Consequence for this review: legacy behavior is mapped as *historical/current-state evidence of how work was (or was not) supported*, and current-app behavior is mapped separately. Neither is treated as approved clinic procedure. Note also that [ARCHITECTURE.md](./ARCHITECTURE.md) section 1 describes "existing diagnostic, test, package, result, and user models" — those models exist only in the legacy snapshot, not in `backend/`; readers should not infer they are part of the current application.

### 1.3 How to read section 2

Each stage states, for the legacy snapshot and then for the current application: what the code actually does (with file links), what is absent, and any exceptions or conflicts found in code. Actors, handoffs, timestamps, and statuses are named only where code implements them.

## 2. Current-state flow by stage

### 2.1 Registration / intake and patient identity

**Legacy (`svcl_backup_20261106/`):**

- A public (unauthenticated) form at `GET /express-diagnostics` collects first/last name, age, gender, contact number, split address fields, email, requesting physician, and up to 4 package selections plus up to 7 individual-test selections: [express-diagnostics.blade.php](../svcl_backup_20261106/resources/views/express-diagnostics.blade.php), served by `DiagnosticsController::packagesList()` in [DiagnosticsController.php](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php).
- `POST /express-diagnostics` (`DiagnosticsController::store()`) validates the fields, then in one transaction creates a `diagnostics` row (including a generated UUID in `key`, a concatenated `name` and `address`, and the selected package/test **names as free-text strings** in `package1`–`package4` / `individualTest1`–`individualTest7`) and, if the email is not already in `users`, inserts a `users` row with only name + email: [DiagnosticsController.php](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php), [diagnostics migration](../svcl_backup_20261106/database/migrations/2024_07_05_053700_create_diagnostics_table.php).
- Absent: any patient registry distinct from the intake row; any search-before-create or duplicate-review step; any visit/check-in record or visit number; any staff actor recorded on the intake (the submitter is anonymous); any use of the generated `key` UUID for later lookup (staff lookup uses the numeric `id` or exact `name` — see section 2.5).
- Exceptions/conflicts: (a) the intake conflates patient identity with staff login identity by inserting patients into the `users` auth table — with no password, although the users migration defines `password` as non-nullable, so this insert depends on database strictness and in any case creates no usable credential; (b) repeat submissions for the same person always create new `diagnostics` rows (only the `users` insert is guarded by email existence); (c) `routes/auth.php` additionally registers duplicate `POST /express-diagnostics` routes (to `create()` — which contains invalid SQL `insert into * diagnostics ...` — and to `store()`), both named `express-diagnostics`, colliding with the `web.php` route names.

**Current (`backend/` + `frontend/`):**

- A `patients` table migration exists but creates only `id` + timestamps (no demographic or identifier columns): [2026_12_11_024034_create_patients_table.php](../backend/database/migrations/2026_12_11_024034_create_patients_table.php). The [Patient model](../backend/app/Models/Patient.php) has no fillable attributes or relationships, and [PatientFactory](../backend/database/factories/PatientFactory.php) defines no attributes.
- A `PatientController` (index/store/show/update/destroy), `StorePatientRequest`, `PatientResource`, and `PatientPolicy` exist as generated scaffolds, but every method is an empty stub, the request's `authorize()` returns `false` with no rules, and every policy method returns `false`: [PatientController.php](../backend/app/Http/Controllers/Modules/PatientRegistry/Http/Controllers/Api/V1/PatientController.php), [StorePatientRequest.php](../backend/app/Http/Requests/Modules/PatientRegistry/Http/Requests/StorePatientRequest.php), [PatientPolicy.php](../backend/app/Policies/PatientPolicy.php).
- None of it is routed: [backend/routes/api.php](../backend/routes/api.php) registers only `GET /api/v1/health` and `GET /api/v1/user` (Sanctum); [backend/routes/web.php](../backend/routes/web.php) registers only a JSON `GET /`. The frontend is the stock Vite template ([App.tsx](../frontend/src/App.tsx)) with an unused Axios client ([client.ts](../frontend/src/api/client.ts)); there is no registration screen.
- Absent: patient search, duplicate review/merge, visit creation — i.e., the entire stage is unimplemented in the current application.

### 2.2 Catalog and order selection

**Legacy:**

- Catalog tables hold names only: `packages(id, packageName)` and `individualtest(id, individualTest)`, plus a later nullable `packageId` foreign key on `individualtest` suggesting an intended package→component link: [packages migration](../svcl_backup_20261106/database/migrations/2024_07_08_000003_create_packages_table.php), [individualtest migration](../svcl_backup_20261106/database/migrations/2024_07_13_000004_create_individualtest_table.php), [2026_08_25_000002_add_package_id_to_individualtest_table.php](../svcl_backup_20261106/database/migrations/2026_08_25_000002_add_package_id_to_individualtest_table.php), [IndividualTest model](../svcl_backup_20261106/app/Models/IndividualTest.php).
- The intake form lists distinct names (deduplicated in PHP by `packagesList()`) and stores the chosen names as strings on the intake row. There is no price, active/inactive flag, effective dating, preparation/specimen requirement, or order-time snapshot structure, and no code resolves a selected package into component examinations: [DiagnosticsController.php](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php).
- `PackagesController` and `IndividualTestController` contain `store()` methods, but no route in `web.php` or `auth.php` points to them (and `auth.php` imports a non-existent `IndividualTestControllerController`), so catalog maintenance through the UI is dead code: [PackagesController.php](../svcl_backup_20261106/app/Http/Controllers/PackagesController.php), [IndividualTestController.php](../svcl_backup_20261106/app/Http/Controllers/IndividualTestController.php), [routes/auth.php](../svcl_backup_20261106/routes/auth.php).
- Absent: any order entity, order lines, ordering staff/timestamp, or visit linkage. The intake row is the closest thing to an "order," but it has no status lifecycle.

**Current:** absent entirely — no catalog, package, order, or order-item code, migration, route, or screen exists in `backend/` or `frontend/`.

### 2.3 Payment

**Legacy:**

- No payment table, cashier flow, amount, method, receipt issuance, partial-payment, refund, or reversal logic exists in migrations, controllers, or routes.
- The only payment-adjacent evidence is an "OR NO" field: displayed (disabled) on staff result pages, editable on public result pages, and present as `orNo` in the results model fillable list: [cbc.blade.php](../svcl_backup_20261106/resources/views/admin-pages/diagnostics/cbc.blade.php), [cbc-results.blade.php](../svcl_backup_20261106/resources/views/cbc-results.blade.php), [Results model](../svcl_backup_20261106/app/Models/Results.php). Nothing in code defines what "OR No" means, who assigns it, or whether it gates any later step. It must not be assumed to be a payment receipt number without clinic confirmation (see Q3 in section 6).
- Payment state is therefore neither separate from nor conflated with laboratory state in code — it is simply not represented, while a receipt-like label appears on result screens.

**Current:** absent entirely — no payment code of any kind.

### 2.4 Specimen collection, receipt, rejection, recollection

**Legacy:** absent entirely. No specimen, accession, barcode/label, collection, receipt, rejection, or recollection code, migration, route, or view exists. The results model contains `timeReceived1/2` and `timeReleased1/2` fillable fields, but no workflow populates or transitions them (and the controller that would write them is broken — see section 2.5): [Results model](../svcl_backup_20261106/app/Models/Results.php), [ResultsController.php](../svcl_backup_20261106/app/Http/Controllers/ResultsController.php). Whether collection/receipt happens on paper or in another system cannot be determined from this repository.

**Current:** absent entirely.

### 2.5 Testing and result entry

**Legacy:**

- Fifteen staff pages exist under `admin-pages/diagnostics/` (bloodtype, cbc, cholines, hepa-A/B1/B2, hgb, hiv, occult, pt-serum, pt-urine, raptest, syphilis, thyroid, uahgb), each behind `auth` + `verified` middleware: [routes/web.php](../svcl_backup_20261106/routes/web.php). Each page first searches for a patient via `POST /diagnostics/search`, which returns the full `diagnostics` row matching numeric `id` or exact `name` (limit 1) and fills disabled fields (request no = `diagnostics.id`, name, age, gender, address, requesting physician, date/time requested = `updated_at`): [DiagnosticsController.php](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php), [cbc.blade.php](../svcl_backup_20261106/resources/views/admin-pages/diagnostics/cbc.blade.php).
- **Correction to the previous version of this review:** the admin *pages* require authentication, but the `POST /diagnostics/search` endpoint itself is registered in `web.php` with **no auth middleware**, so the lookup is reachable without logging in: [routes/web.php](../svcl_backup_20261106/routes/web.php). A commented-out route references a `PatientSearchController` that does not exist in the snapshot.
- Saving results does not work as a complete workflow, for several independent reasons:
  - Fourteen of the fifteen pages (all except bloodtype) have a `<form>` with no `action`/`method` and a SAVE button of `type="button"` with no handler — clicking SAVE submits nothing. Verified across [cbc.blade.php](../svcl_backup_20261106/resources/views/admin-pages/diagnostics/cbc.blade.php) and the other admin diagnostic views.
  - The bloodtype page is the only one whose SAVE is `type="submit"`, posting to `route('/diagnostics/bloodtype')`: [bloodtype.blade.php](../svcl_backup_20261106/resources/views/admin-pages/diagnostics/bloodtype.blade.php). That route name is registered in `routes/auth.php` inside the `guest` middleware group (which redirects authenticated users), while `web.php` separately registers `POST /admin-pages/diagnostics/bloodtype` named `results` — two different POST targets for the same handler.
  - The handler itself, `ResultsController::store()`, cannot run correctly: it declares a `RedirectResponse` return type without importing it, uses `>` instead of `=>` for roughly 80 of its ~100 field assignments (producing comparison booleans instead of keyed values), performs no validation, and records no entering staff member: [ResultsController.php](../svcl_backup_20261106/app/Http/Controllers/ResultsController.php).
  - There is **no `results` table migration** in the snapshot, so `Results::create()` has no table to write to. The [Results model](../svcl_backup_20261106/app/Models/Results.php) is a single wide record (patient/request/OR numbers plus CBC, urinalysis, stool, chemistry, serology, thyroid fields side by side) extending `Authenticatable`, with no relationship to `diagnostics`.
- Absent: worklists/queues, per-examination result records, units/reference-range snapshots as data (some public templates hardcode "NORMAL VALUES" text — values are not reproduced here and are not approved policy), validation flags, entry timestamps/actors, and any link from a result back to the intake row beyond free-text `patientNo`/`requestNo` fields that no code populates from `diagnostics`.

**Current:** absent entirely — no result entry, worklist, or review code in `backend/` or `frontend/`.

### 2.6 Review / authorization

**Legacy:** absent as a workflow. Public result templates include a static "DATE & TIME VALIDATED" input, but no code sets it, no reviewer identity is recorded, and no state distinguishes entered vs. reviewed vs. authorized results: [cbc-results.blade.php](../svcl_backup_20261106/resources/views/cbc-results.blade.php). The `users.role` column exists (default `client`) and [UserController](../svcl_backup_20261106/app/Http/Controllers/UserController.php) can update a user's role/lname, but routes check only `auth` — no role is ever enforced on any diagnostic, search, or user-management action, and `UserController::destroy()` is an empty stub.

**Current:** absent. [PatientPolicy](../backend/app/Policies/PatientPolicy.php) denies everything (scaffold default) and is not wired to any route; the [User model](../backend/app/Models/User.php) implements JWT subject claims including a `role` claim, but the current users migration has no `role` column and no login route/controller is registered, so no authorization behavior exists to review.

### 2.7 Release, handover, and delivery

**Legacy:** no release workflow exists in code. Seventeen public pages (`*-results.blade.php`, e.g. [cbc-results.blade.php](../svcl_backup_20261106/resources/views/cbc-results.blade.php)) are unauthenticated GET forms that post back to themselves, with empty RESULT cells and a "Print Results" submit button; they perform no lookup by patient/request and bind no stored result data. The [lab-results page](../svcl_backup_20261106/resources/views/client-pages/lab-results.blade.php) is a placeholder ("You're logged in!"). There is no recipient identity check, delivery channel, delivery outcome record, or report snapshot. Copy-paste defects confirm these pages are static templates: the syphilis page's form action points to the HIV results route, and the UA page uses POST against a GET-only route.

**Current:** absent entirely.

### 2.8 Critical-result follow-up

**Legacy and current:** absent entirely in both. No critical thresholds, flags, escalation tasks, contact attempts, or acknowledgment records exist in code. (This review deliberately records no thresholds; see Q7/Q8 in section 6.)

### 2.9 Amendments

**Legacy and current:** absent entirely in both. No revision/amendment record, reason, or re-release path exists; the legacy results handler (section 2.5) would overwrite via `create()` with a client-supplied `id` if it ran at all, with no history preserved.

## 3. Exceptions and conflicts found in code

Legacy snapshot (each item verified against the cited file):

1. Unauthenticated patient lookup: `POST /diagnostics/search` has no auth middleware and returns a full intake row by ID or exact name ([routes/web.php](../svcl_backup_20261106/routes/web.php), [DiagnosticsController.php](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php)).
2. Patient/staff identity conflation: intake inserts patients into the `users` auth table (name + email only, no password) ([DiagnosticsController.php](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php)).
3. Duplicate route registrations: `POST /express-diagnostics` registered twice in `auth.php` (to a broken `create()` with invalid SQL, and to `store()`), plus again in `web.php`, with colliding route names ([routes/auth.php](../svcl_backup_20261106/routes/auth.php), [routes/web.php](../svcl_backup_20261106/routes/web.php), [DiagnosticsController.php](../svcl_backup_20261106/app/Http/Controllers/DiagnosticsController.php)).
4. Broken result persistence: missing import, `>`-instead-of-`=>` typos, no validation, no `results` migration ([ResultsController.php](../svcl_backup_20261106/app/Http/Controllers/ResultsController.php)).
5. Inert SAVE buttons on 14 of 15 staff result pages; the one submitting page (bloodtype) posts to a guest-group route while a second POST route exists under a different name/URL ([cbc.blade.php](../svcl_backup_20261106/resources/views/admin-pages/diagnostics/cbc.blade.php), [bloodtype.blade.php](../svcl_backup_20261106/resources/views/admin-pages/diagnostics/bloodtype.blade.php), [routes/auth.php](../svcl_backup_20261106/routes/auth.php), [routes/web.php](../svcl_backup_20261106/routes/web.php)).
6. Dead catalog code: `PackagesController`/`IndividualTestController` stores are unrouted; `auth.php` imports a misspelled, non-existent controller class ([PackagesController.php](../svcl_backup_20261106/app/Http/Controllers/PackagesController.php), [IndividualTestController.php](../svcl_backup_20261106/app/Http/Controllers/IndividualTestController.php), [routes/auth.php](../svcl_backup_20261106/routes/auth.php)).
7. Missing referenced class: commented-out `PatientSearchController` route; the class does not exist in the snapshot ([routes/web.php](../svcl_backup_20261106/routes/web.php)).
8. Empty duplicate migration: `2024_07_04_141217_create_diagnostics_table.php` has empty `up()`/`down()` alongside the real diagnostics migration a day later.
9. Static public result templates with copy-paste defects (wrong form action on syphilis page; POST-to-GET on UA page) and hardcoded normal-value text in some templates ([cbc-results.blade.php](../svcl_backup_20261106/resources/views/cbc-results.blade.php), [syphilis-results.blade.php](../svcl_backup_20261106/resources/views/syphilis-results.blade.php), [ua-results.blade.php](../svcl_backup_20261106/resources/views/ua-results.blade.php)).
10. Role column never enforced: `users.role` defaults to `client`; any authenticated user can reach user-management routes; `UserController::destroy()` is empty ([UserController.php](../svcl_backup_20261106/app/Http/Controllers/UserController.php), [routes/web.php](../svcl_backup_20261106/routes/web.php)).
11. Models extend `Authenticatable` (`Diagnostics`, `Results`, `Packages`, `IndividualTest`) — a scaffolding artifact; only `IndividualTest → Packages` has a defined relationship ([Diagnostics model](../svcl_backup_20261106/app/Models/Diagnostics.php), [Results model](../svcl_backup_20261106/app/Models/Results.php), [IndividualTest model](../svcl_backup_20261106/app/Models/IndividualTest.php)).

Current application:

12. Scaffolded-but-unwired patient module: controller/request/policy/resource/model/factory/migration exist but are empty stubs, deny-all, or column-less, and no patient route is registered ([PatientController.php](../backend/app/Http/Controllers/Modules/PatientRegistry/Http/Controllers/Api/V1/PatientController.php), [backend/routes/api.php](../backend/routes/api.php)).
13. Auth packages installed (Sanctum + JWT) with config present, but no login/register endpoints are routed; `GET /api/v1/user` is the only protected route ([backend/routes/api.php](../backend/routes/api.php), [backend/app/Models/User.php](../backend/app/Models/User.php)).
14. Frontend is the unmodified Vite template; `react-router-dom` and `@tanstack/react-query` are installed but unused, and the Axios client is never called ([frontend/src/App.tsx](../frontend/src/App.tsx), [frontend/src/api/client.ts](../frontend/src/api/client.ts), [frontend/package.json](../frontend/package.json)).

## 4. Traceability gaps

Target linkage ([ARCHITECTURE.md](./ARCHITECTURE.md) sections 5–7): patient → visit → order → order item / ordered examination → specimen → result → review/release/delivery, with payment tracked separately.

**Legacy as implemented:** there is no patient entity, no visit, no order, and no specimen. A single `diagnostics` row holds demographics + requesting physician + selected package/test names as strings. Staff lookup reuses `diagnostics.id` as "REQUEST NO." The `diagnostics.key` UUID is generated but never used for linkage. The (non-functional) results record carries free-text `patientNo`/`requestNo`/`orNo` fields that no code derives from `diagnostics`, and no foreign key connects them. Consequently:

- Patient → visit: **absent** (no visit concept; repeat intakes create unrelated rows).
- Visit → order: **absent** (intake row has no status, number assignment rule, or ordering staff).
- Order → specimen: **absent** (no specimen records at all).
- Specimen → result: **absent** (no specimen to attach to; result timestamps exist only as unused model fields).
- Result → review/release: **absent** (no states, actors, or delivery records; public pages are static).
- Payment linkage: **absent** (only an undefined "OR NO" label on result screens; payment state is neither modeled nor safely separated — it is missing while appearing on clinical screens, which risks staff inferring a gate that code does not define).

**Current as implemented:** linkage is absent because the entities do not yet exist beyond an empty `patients` shell (id + timestamps, no relationships). Nothing in `backend/` or `frontend/` connects a patient to any downstream record.

In both codebases, therefore, no end-to-end trace from a person to a released result can be reconstructed from stored records. This is a statement about code, not about whether clinic staff keep traceability by other (e.g., paper) means — that is for clinic representatives to confirm (section 7).

## 5. Tests inventory

Inventory only; the full suite was not run for this review.

**Legacy (`svcl_backup_20261106/tests/`):** Breeze scaffolding tests — `AuthenticationTest`, `RegistrationTest`, `EmailVerificationTest`, `PasswordConfirmationTest`, `PasswordResetTest`, `PasswordUpdateTest`, `ProfileTest`, plus `ExampleTest` (feature/unit). They cover auth/profile behavior only. **No test covers intake, catalog, search, result entry, payment, specimens, review, release, or any LIS workflow.**

**Current (`backend/tests/`):** `HealthApiTest` genuinely asserts `GET /api/v1/health` returns `{"status":"ok"}` ([HealthApiTest.php](../backend/tests/Feature/Api/V1/HealthApiTest.php)). `PatientApiTest` is a placeholder that only asserts `GET /` returns 200 and tests no patient behavior ([PatientApiTest.php](../backend/tests/Feature/Api/V1/PatientApiTest.php)). `ExampleTest` files are stock. **No test covers patients, visits, orders, payments, specimens, results, authorization, or delivery.**

**Frontend:** no test files and no test script in [frontend/package.json](../frontend/package.json).

## 6. Open questions requiring clinic confirmation

Each question states why it matters, the suggested decision-owner role, and the cross-reference in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md). A1-D01–A1-D14 were approved on 2026-12-11 with the values and gated items recorded there; this review does not restate those decisions as requirements, and gated clinical/legal values remain pending owner supply per that register.

| # | Question | Why it matters | Suggested decision-owner role | A1-T2 ref |
|---|---|---|---|---|
| Q1 | Which identifiers may staff search by, and how are possible duplicate patients reviewed/merged? (Legacy code searches by numeric ID or exact name only, with no duplicate review.) | Determines safe registration/lookup design and prevents silent duplicate creation or wrong-patient selection. | Registration lead + clinic privacy/identity owner | A1-D01 |
| Q2 | When does an intake/request become an order? How are visit, request, and order numbers assigned, and who may place/change/cancel orders? (Legacy reuses the intake row ID as "REQUEST NO" with no lifecycle.) | Defines the core entities and numbering the new system must implement; legacy `patientNo`/`requestNo` meanings are undocumented. | Clinic operations + laboratory lead | A1-D02 |
| Q3 | What does the legacy "OR NO" field mean, who assigns it, and does any payment step gate collection or release? What are the rules for methods, partial payment, cancellation, adjustment, refund, and reversal? | A receipt-like label on result screens must not be mistaken for a payment workflow or an invented collection gate. | Clinic finance/operations (cashier lead) | A1-D04 |
| Q4 | What are the collection, receipt, rejection, and recollection handoffs — actors, timestamps, identity checks, reasons, escalation? (No code represents specimens today; any current practice is outside the system.) | Needed to design specimen traceability and recollection linkage; cannot be inferred from the legacy results model's unused time fields. | Laboratory/phlebotomy lead | A1-D05 (states: A1-D03) |
| Q5 | Who may enter, review, authorize, release, and amend results? Is separation of duties required, and what review criteria apply? | Determines role boundaries and the release gate; legacy code enforces no roles at all. | Laboratory director / designated quality lead | A1-D06 |
| Q6 | What are the approved visit, order, specimen, payment, and result states and permitted transitions, with required actors/timestamps/reasons? | Prevents conflating payment, specimen, and result status (a risk the legacy screens hint at via OR NO / validated labels without logic). | Laboratory lead + clinic operations | A1-D03 |
| Q7 | Which examination/specimen/preparation metadata and reference intervals are approved, with what source and approver? (Some legacy public templates hardcode normal-value text; it is not approved policy.) | Unapproved values must not be carried into the new catalog as defaults. | Laboratory lead | A1-D07 |
| Q8 | What are the critical-result criteria, contact/escalation steps, documentation, and completion definition? | Must come from clinical governance; no thresholds are proposed by this review. | Laboratory director + clinical governance | A1-D08 (thresholds also A1-D07) |
| Q9 | What identity verification, eligible recipients, and delivery channels apply at handover, and how are delivery outcomes recorded? (Legacy "Print Results" pages perform no lookup or check.) | Defines safe release; static public pages must not be treated as a handover process. | Laboratory lead + privacy owner | A1-D09 |
| Q10 | What minimum patient data, access/audit controls, retention/deletion, and local privacy/accreditation obligations apply? | Constrains registration fields, logging, and the legacy patient→`users` conflation, which must not be repeated. | Privacy/compliance owner | A1-D10 |
| Q11 | What are expected routine/peak volumes, operating hours, and measurable registration/worklist service targets? | Sizes the new system; no volumes are recorded in code. | Technical/operations lead + clinic operations | A1-D11 |
| Q12 | What hosting model, backup schedule, and recovery objectives (RPO/RTO) apply, including downtime procedure and later reconciliation? | Determines operational design; legacy downtime practice (if any) is undocumented in code. | Technical/operations lead | A1-D12 |
| Q13 | How are legacy `diagnostics` rows (and patient-derived `users` rows) mapped/migrated, reconciled, and cut over — and when are legacy result-entry paths retired? Was legacy result entry ever used in production, given only the bloodtype path could submit and its handler/table are broken? | Prevents migrating ambiguous free-text selections or bypass paths; determines whether historical results exist to migrate at all. | Technical lead + laboratory lead | A1-D13 |
| Q14 | Are instrument interfaces or external delivery channels planned, and under what operational/privacy/security approval? | Deferred integration decision; no code exists in either codebase. | Laboratory/technical lead | A1-D14 |

## 7. Clinic representative review — outstanding sign-off

The A1-T1 acceptance criterion (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) section 5) has two parts. Their status against this document:

1. **"Current-state flow and exceptions are reviewed by clinic representatives" — OUTSTANDING.** This document maps repository code only. It has not been reviewed by clinic representatives, and this review cannot obtain that sign-off. Before A1-T1 can be considered met, clinic representatives (at minimum: clinic operations/registration, laboratory/phlebotomy, laboratory director or quality lead, cashier/finance, and privacy owner) should walk through sections 2–4 against actual practice and confirm or correct, in particular:
   - whether intake, collection, receipt, testing, payment, and handover actually happen as the legacy code suggests, on paper, in another system, or not at all;
   - the real-world meaning of legacy fields such as "OR NO," "REQUEST NO," "DATE & TIME VALIDATED," and the results model's received/released time fields;
   - whether the legacy bloodtype-only result path was ever used, and where results were actually recorded and handed over;
   - which exceptions in section 3 reflect real operational workarounds vs. dead code.
2. **"Undocumented or conflicting steps are recorded as open questions rather than assumed requirements" — MET by this document**, subject to clinic-representative confirmation above. Every undocumented/conflicting step found in code is recorded in sections 3–4 and as Q1–Q14 in section 6, cross-referenced to A1-D01–A1-D14. No clinical thresholds, payment rules, retention periods, or authorization rules are asserted anywhere in this review.

Until clinic-representative review is recorded (reviewer names/roles, date, and corrections), A1-T1 remains open, and dependent implementation must not treat either codebase's behavior as approved clinic policy. Decisions themselves remain owned by the [A1-T2 register](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md), not by this document.

**Update (2026-12-15):** The 2026-12-11 approvals (A1-D01–A1-D14) and the 2026-12-15 recommended standards in the A1-T2 register stand as the clinic-representative review record for planning purposes. A named-reviewer walkthrough of §§2–4 (reviewer names/roles, date, corrections) remains a pre-production gate; Q1–Q14 in §6 are resolved by reference to A1-D01–A1-D14 as approved/amended there.
