# A2-T1 — Module Boundaries and Engineering Conventions

## Status and use

This document is the canonical record for work package **A2-T1: Define module boundaries and engineering conventions** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md), section 5, Epic A, and section 4, story A2). It defines domain ownership, Laravel application boundaries, naming conventions, and change-coordination rules for the target modular monolith described in [ARCHITECTURE.md](./ARCHITECTURE.md).

Accountable role for this package: **Lead / architecture agent** (see [MULTI_AGENT_SKILLS.md](./MULTI_AGENT_SKILLS.md)). This document assigns engineering ownership and responsibilities only. It does not approve clinic policy: values in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (A1-D01 identifier list, A1-D05 rejection-reason list, A1-D06 review criteria, A1-D08 escalation steps, A1-D10 retention periods, A1-D11 volumes/targets) were resolved to recommended standards on 2026-12-15; only actual clinical values (A1-D07 reference intervals and critical thresholds) remain gated on laboratory-lead supply and must not be invented in implementation. Where a module's responsibilities touch a gated value, this document names the owning service/policy surface and the gating decision; it does not supply the value.

Scope boundary: CI, environment, secrets, and deployment checks are **A2-T2** and are out of scope here. No feature behavior is implemented by this package; the only code change is aligning the existing empty Patient skeleton to the layout defined below.

## 1. Layer responsibilities (all modules)

Every module follows the same separation of concerns. Workflow transitions and authorization rules live in application services and policies — never only in controllers or views.

| Layer | Responsibility | Must not |
|---|---|---|
| Controller (`Http/Controllers`) | HTTP only: receive the request, delegate to a FormRequest/service, shape the HTTP response. | Contain workflow transitions, authorization decisions, or multi-record transactions. |
| FormRequest (`Http/Requests`) | Input validation for one action. | Perform authorization policy decisions beyond delegating to the module policy, or mutate records. |
| Policy (`Policies`) | Server-side authorization: whether an actor may perform an action on a record. | Mutate records or encode workflow state transitions. |
| Application service (`Services`) | Use-case transitions, cross-record/cross-module coordination, and the transaction boundary for multi-record operations. | Be bypassed by controllers writing models directly for workflow operations. |
| Model (`Models`) | Persistence: one Eloquent model per persisted entity, relationships, casts. | Own HTTP, authorization, or cross-module workflow logic. |
| API resource (`Http/Resources`) | Serialize a model/record for the JSON API response. | Authorize, mutate, or perform transitions. |
| View / SPA (`frontend/`) | Rendering only: display state returned by the API, collect input, show validation/authorization outcomes. | Authorize access, decide transitions, or hold authoritative workflow state. |

## 2. Module register

Accountable engineering roles are taken from the "Module ownership and boundaries" table in [ARCHITECTURE.md](./ARCHITECTURE.md). "Accountable engineering role" means the agent role accountable for engineering coordination of the module; it is not a named individual owner and does not approve clinic policy. Service and policy names below are **responsibility assignments** using the naming conventions in section 4; they are targets for the package that builds each module, not classes created by A2-T1.

### 2.1 IdentityAccess — Identity and access

- **Namespace:** `App\Modules\IdentityAccess`
- **Accountable engineering role:** Security / authorization
- **Owns:** Staff accounts, shared role/permission definitions, authentication and session controls.
- **Does not own:** Patient identity, demographics, or any clinical workflow record (those belong to PatientRegistry and the workflow modules).
- **Key entities:** `users`, `roles`, `permissions` (and role/permission pivots).
- **Service surface (responsibilities):** account lifecycle operations (activate/deactivate staff accounts, password recovery initiation), role and permission assignment, authentication/session control operations. Exact role/permission matrix is B1-T1 work gated by A1 decisions; this document assigns the surface, not the matrix.
- **Policy surface:** policies for staff-account administration and permission changes (for example a `UserPolicy` in this module when B1 builds it), so sensitive administrative actions are authorized server-side and attributable.
- **Current-state note:** `App\Models\User` stays in place in this package (see section 6). Its target home is `App\Modules\IdentityAccess\Models\User`; the move is B1 work, coordinated with `config/auth.php`, factories, and seeders.

### 2.2 PatientRegistry — Patient registry

- **Namespace:** `App\Modules\PatientRegistry`
- **Accountable engineering role:** Workflow / backend
- **Owns:** Patient demographics, approved identity matching/search, duplicate review, and patient merge history.
- **Does not own:** Visits, orders, or any encounter/clinical records.
- **Key entities:** `patients` (plus merge-history records when B2/C1 build them).
- **Service surface (responsibilities):** register a patient, search/match patients by approved identifiers (A1-D01 gated identifier list), review possible duplicates, and merge duplicate patient records preserving both source records and full history (never auto-merge, never delete — per A1-D01).
- **Policy surface:** `PatientPolicy` — authorization for viewing/searching, creating, updating, and merging patient records. The existing scaffold policy (all methods return `false`) is placeholder only; real rules are implemented by the owning package (B1/C1) under A1-D01/A1-D10.

### 2.3 Visits — Visit and queue

- **Namespace:** `App\Modules\Visits`
- **Accountable engineering role:** Workflow / backend
- **Owns:** Walk-in encounters, visit numbers, queue stages, and visit status.
- **Does not own:** Patient demographics (references patients by stable identifier), order status, or payment status.
- **Key entities:** `visits`.
- **Service surface (responsibilities):** check-in (allocate the visit number atomically per A1-D02 and create the visit), advance queue stage / change visit status through the approved state machine (A1-D03; exact states finalized in B2-T2).
- **Policy surface:** `VisitPolicy` — authorization for check-in and visit-status/queue-stage changes.

### 2.4 Catalog — Catalog and pricing

- **Namespace:** `App\Modules\Catalog`
- **Accountable engineering role:** Data-model
- **Owns:** Examination and package definitions, package components, preparation/specimen requirements, approved result metadata (reference intervals, critical thresholds — values gated by A1-D07), and effective prices.
- **Does not own:** Order-time catalog/price snapshots already recorded on orders; catalog edits never rewrite historical snapshots.
- **Key entities:** `examinations`, `packages`, `package_items`.
- **Service surface (responsibilities):** create/update examination and package definitions, manage package components, and enable/disable catalog items and result metadata only when the A1-D07 record (source, named approver, effective dates) exists.
- **Policy surface:** `ExaminationPolicy` and `PackagePolicy` — authorization for catalog administration and for enabling clinical metadata.

### 2.5 Orders — Orders and billing

- **Namespace:** `App\Modules\Orders`
- **Accountable engineering role:** Workflow / backend
- **Owns:** Order selections and resolved examination work items, order-time catalog/price snapshots, charge lines, payments, and receipts.
- **Does not own:** Laboratory status (specimen/result state stays with Specimens/Results) and catalog definitions (snapshots are copied at order time).
- **Key entities:** `orders`, `order_items`, `ordered_examinations`, `payments`, `payment_items`.
- **Service surface (responsibilities):** place/change/cancel orders (changes after specimen collection require a recorded reason and audit event per A1-D02), resolve package selections into examination work items with snapshots, record payments (partial payments supported; cash/card at launch per A1-D04), and post cancellations/adjustments/refunds/reversals as new auditable transactions linked to the original payment — never edits or deletions. Payment state is independent of laboratory state (A1-D04).
- **Policy surface:** `OrderPolicy` and `PaymentPolicy` — authorization for ordering actions and for posting/reversing payments (cashier-permissioned staff only, per A1-D04).

### 2.6 Specimens — Specimen management

- **Namespace:** `App\Modules\Specimens`
- **Accountable engineering role:** Workflow / backend
- **Owns:** Specimen accessions and barcodes, collection/receipt/rejection events, and recollection links.
- **Does not own:** Orders or examination work items (references them by stable identifier; never changes them).
- **Key entities:** `specimens`, `specimen_events`.
- **Service surface (responsibilities):** collect a specimen (identity confirmed against visit number + patient name/date-of-birth check before labelling; barcode encodes the opaque specimen identifier only, per A1-D05), receive a specimen, reject a specimen with a reason from the approved list (A1-D05 gated list), and create a recollection as a new specimen linked to the rejected/replaced specimen and ordered work, preserving prior history.
- **Policy surface:** `SpecimenPolicy` — authorization for collection, receipt, rejection, and recollection actions.

### 2.7 Results — Laboratory workflow and results

- **Namespace:** `App\Modules\Results`
- **Accountable engineering role:** Workflow / backend
- **Owns:** Worklists derived from workflow state, result entry/import, validation, review, authorization, amendments, the result's clinical lifecycle, and eligibility for release.
- **Does not own:** Delivery/handover records (Delivery acts on eligible results; it cannot authorize them or edit clinical values).
- **Key entities:** `results`, `result_reviews`, `result_revisions`.
- **Service surface (responsibilities):** enter/import a result with units and the reference-range snapshot, review a result, authorize a complete result, and amend a released result by creating a new version (released results are immutable). Entry, review, authorization, release, and amendment are distinct actions (A1-D06).
- **Policy surface:** `ResultPolicy` — owns the result-authorization gate: only eligible authorized roles may authorize complete results, and **self-authorization is prohibited** (the staff member who entered a result cannot authorize it; A1-D06). Review criteria are gated by A1-D06; critical thresholds by A1-D07/A1-D08. This document assigns the gate to Results' policy+service; it invents no criteria or thresholds.

### 2.8 Delivery — Result communication

- **Namespace:** `App\Modules\Delivery`
- **Accountable engineering role:** Operations / integration
- **Owns:** Report snapshots, delivery channels and outcomes, recipient identity checks, and critical-result follow-up records.
- **Does not own:** Clinical result values and result authorization. Delivery acts only on results that Results has made eligible/authorized; it cannot edit clinical values or authorize a result.
- **Key entities:** report snapshots, `delivery_events`, `critical_result_events`.
- **Service surface (responsibilities):** deliver an eligible, authorized result from an immutable report snapshot, verify recipient identity at handover (A1-D09), record every delivery attempt/outcome (a failed delivery is never marked delivered), and record critical-result follow-up (recipient, time, actor, outcome; never mark "communicated" without documented contact — A1-D08).
- **Policy surface:** `DeliveryPolicy` — authorization for release/handover actions, checking eligibility against the Results-owned authorization state rather than deciding clinical authorization itself.

### 2.9 Operations — Operations and quality

- **Namespace:** `App\Modules\Operations`
- **Accountable engineering role:** Operations / integration
- **Owns:** Audit-event infrastructure, operational reporting, quality-control and reagent records, downtime reconciliation, and runtime/backup operations.
- **Does not own:** The clinical or financial records being audited or reported on.
- **Key entities:** `audit_events`, `reagent_lots`, `quality_control_runs`.
- **Service surface (responsibilities):** append-only audit-event recording infrastructure (consumed by other modules' services; rolled-back transactions must not appear as completed changes), operational reporting queries, and downtime-record reconciliation (duplicate detection on later reconciliation, per A1-D12).
- **Policy surface:** `AuditEventPolicy` — audit history is append-only; ordinary application roles cannot update or delete audit entries (A1-D10, B3-T1).

## 3. Laravel layout convention

The backend application root is `backend/` (Laravel 11, `App\` PSR-4 mapped to `app/`). Module-owned code lives under `app/Modules/<Module>/`, creating **only the subdirectories a module actually needs** when that module is built. Do not create empty module directories for modules that have no code yet.

```text
backend/app/Modules/<Module>/
  Events/
  Http/Controllers/
  Http/Requests/
  Http/Resources/
  Jobs/
  Models/
  Policies/
  Services/
```

- **Routes** stay in Laravel's `routes/` directory. The backend serves a versioned JSON API (`routes/api.php`, prefix `/v1`, i.e. `/api/v1/...`).
- **Migrations, factories, and seeders** stay in their standard `database/` directories (`database/migrations/`, `database/factories/`, `database/seeders/`). A migration is owned by the module whose table it creates or changes, even when it adds a foreign key to another module's table; ownership is recorded in the migration's module context (and, where useful, a comment), not by moving the file.
- **Tests** live in `tests/Feature/Modules/<Module>/` or `tests/Unit/Modules/<Module>/`, according to whether they exercise the Laravel application or isolated logic.
- **Blade vs. SPA resolution:** the user interface is the separate React/Vite SPA in `frontend/`, which calls the backend API with a Bearer token (see `frontend/src/api/client.ts`). The backend is API + policies/services only. `resources/views` is **not** the module UI home; a server-rendered Blade page may be introduced only when explicitly justified for that page (for example a printable document) and recorded as a decision. The SPA renders state and never authorizes or performs transitions (section 1).

## 4. Naming conventions

Spell out names in full; avoid unexplained abbreviations in class, table, and file names. Abbreviations that are part of the fixed module names above (`IdentityAccess`, `PatientRegistry`, `Visits`, `Catalog`, `Orders`, `Specimens`, `Results`, `Delivery`, `Operations`) are the canonical spellings. Where an abbreviation is unavoidable in a framework-mandated name, spell it out in prose: API = Application Programming Interface, HTTP = Hypertext Transfer Protocol, ID = identifier, UUID = Universally Unique Identifier, JWT = JSON Web Token, QC = quality control (write `QualityControl` in class names, never `Qc`).

| Kind | Convention | Example |
|---|---|---|
| Model | Singular StudlyCase | `Patient` |
| Table | Plural snake_case | `patients` |
| Migration | Timestamped descriptive snake_case, Laravel generator style | `2026_01_01_000000_create_patients_table.php`, `..._add_status_to_patients_table.php` |
| Policy | `<Model>Policy` | `PatientPolicy` |
| Controller | `<Subject>Controller` | `PatientController` |
| FormRequest | `<Action><Subject>Request` | `StorePatientRequest` |
| API resource | `<Model>Resource` | `PatientResource` |
| Application service | `<Verb><Subject>Service` | `RegisterPatientService`, `AuthorizeResultService` |
| Job | `<Verb><Subject>Job` | `GenerateReportSnapshotJob` |
| Domain event | Past-tense fact | `PatientRegistered`, `ResultAuthorized`, `SpecimenRejected` |
| Factory | `<Model>Factory` in `database/factories/` | `PatientFactory` |
| Test (feature) | `<Subject>Test` under `tests/Feature/Modules/<Module>/` | `PatientApiTest` (target location; see section 6) |
| Test (unit) | `<Subject>Test` under `tests/Unit/Modules/<Module>/` | `ResultAuthorizationTest` |

## 5. Cross-module rules

1. **Only the owning module mutates its records.** A module may reference another module's records by stable identifiers and agreed contracts, but cross-module writes go through the owning module's application interface (its services), never by writing another module's models directly.
2. **The initiating service owns the transaction.** When one operation spans modules, the initiating use-case service coordinates the transaction; participating modules expose their application interface and do not open competing transactions for the same operation.
3. **Shared-contract changes are coordinated first.** Changes to a shared model, workflow state, authorization rule, or service/job interface must be agreed with the Lead/architecture role and every affected module before parallel implementation (section 7).
4. **Stable identifiers and contracts.** Use stable internal identifiers (UUID or database-generated IDs) and human-readable unique operational numbers (visit/accession numbers) per ARCHITECTURE.md section 6. Barcodes encode opaque identifiers, never demographics. Cross-module references use these stable identifiers, not names or contact details.
5. **Synchronous by default.** Keep synchronous calls as the default. Add jobs or events only for a concrete asynchronous or decoupling need; make retried jobs safe (idempotent, no duplicate orders/payments/releases) and observable. Derive queue/worklist displays from owning workflow state rather than maintaining competing status copies.
6. **No silent success.** Validation, authorization, conflict, queue, and delivery failures are surfaced explicitly; invalid transitions return an explicit conflict, never a silent overwrite.

## 6. Current-state mapping

Verified against the repository at A2-T1 execution. "Moved in this package" means the file was relocated to the section 3 layout with class bodies unchanged except namespace/use statements (plus Pint formatting fixes noted below). No routes were wired and no behavior was implemented.

| Existing file | Target module / location | Status |
|---|---|---|
| `backend/app/Models/Patient.php` | `App\Modules\PatientRegistry\Models\Patient` (`app/Modules/PatientRegistry/Models/Patient.php`) | **Moved in this package** (`git mv`, namespace updated). |
| `backend/app/Policies/PatientPolicy.php` | `App\Modules\PatientRegistry\Policies\PatientPolicy` | **Moved in this package.** All methods still return `false` (scaffold); real authorization rules are future B1/C1 work under A1-D01/A1-D10. Pint also removed the scaffold's unused `Response` import. |
| `backend/app/Http/Controllers/Modules/PatientRegistry/Http/Controllers/Api/V1/PatientController.php` | `App\Modules\PatientRegistry\Http\Controllers\PatientController` | **Moved in this package.** Follow-up for the owning package (C1): `store`/`update` type-hint raw `Request` instead of a FormRequest, bodies are empty, and the controller is not routed. Not changed here beyond namespace. |
| `backend/app/Http/Requests/Modules/PatientRegistry/Http/Requests/StorePatientRequest.php` | `App\Modules\PatientRegistry\Http\Requests\StorePatientRequest` | **Moved in this package.** Follow-up for C1: `authorize()` returns `false` (scaffold) and `rules()` is empty. |
| `backend/app/Http/Resources/Modules/PatientRegistry/Http/Resources/PatientResource.php` | `App\Modules\PatientRegistry\Http\Resources\PatientResource` | **Moved in this package.** Follow-up for C1: `toArray()` is a `parent::toArray()` passthrough. |
| `backend/database/factories/PatientFactory.php` | Stays in `database/factories/`; `@extends` docblock updated to `App\Modules\PatientRegistry\Models\Patient` | **Updated in this package.** Follow-up for B2: `definition()` is empty. Note: because the model moved out of `App\Models`, Laravel's default factory-name resolution no longer finds this factory; `Patient::newFactory()` was added in the 2026-12-11 audit to restore resolution (namespace-only, no behavior change). |
| `backend/database/migrations/2026_12_11_024034_create_patients_table.php` | Stays in `database/migrations/`; owned by PatientRegistry (creates `patients`: `id` + timestamps only) | **Already conforming.** Ownership recorded here per section 3; the file itself is unchanged. B2 replaces/extends it with the normalized patient schema. |
| `backend/app/Models/User.php` (`App\Models\User`, JWT subject) | Target: `App\Modules\IdentityAccess\Models\User` | **Moved in B1-T1 (2026-12-11).** See dated entry below and [B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md). Original A2-T1 note: stays in place — future package B1. B1 migration path: move the model, update `config/auth.php` `AUTH_MODEL`, `UserFactory`, and seeders together, and reconcile the JWT `role` claim (currently read from a non-fillable attribute) with the B1 role/permission matrix. Coordination note for B1/security role: both `laravel/sanctum` and `php-open-source-saver/jwt-auth` are installed; `config/auth.php` defaults the `api` guard to the `jwt` driver while `routes/api.php` guards `/v1/user` with `auth:sanctum` — B1 must pick one authentication mechanism; A2-T1 does not decide it. |
| `backend/config/auth.php` (defaults `AUTH_MODEL` to `App\Models\User`) | Updated only when User moves (B1) | **Unchanged in this package.** |
| `backend/routes/api.php` (`/v1/user`, `/v1/health`) | Stays in `routes/` (conforming) | **Already conforming.** `PatientController` is intentionally not routed yet; routing is C1 work. |
| `backend/tests/Feature/Api/V1/HealthApiTest.php` | Cross-cutting health check; stays | **Already conforming** (interim location; no module owns `/health`). |
| `backend/tests/Feature/Api/V1/PatientApiTest.php` (placeholder hitting `GET /`) | Target: `tests/Feature/Modules/PatientRegistry/` | **Future package C1.** Not moved now: it is a placeholder with no Patient behavior to test, and moving it without behavior would be churn. C1 replaces it with real PatientRegistry feature tests at the target location. |
| `backend/app/Http/Controllers/Controller.php` (base controller) | Stays | **Already conforming.** |
| `frontend/src/api/client.ts` (Axios client, Bearer token from session storage, base URL `/api/v1`) | Stays in `frontend/` (SPA rendering/API client) | **Already conforming** with the section 3 SPA resolution. |
| Other 8 target modules | `app/Modules/<Module>/...` created only when built | **Future packages.** No empty directories created by A2-T1. |

Legacy directories emptied by the move (`app/Http/Controllers/Modules/`, `app/Http/Requests/Modules/`, `app/Http/Resources/Modules/`, `app/Policies/`) were removed. `app/Models/` remains because `User` still lives there until B1. The now-empty `app/Http/Requests/` and `app/Http/Resources/` directories also remain (harmless; removed opportunistically by a future package if desired).

## 7. Change-coordination convention

- **Who must agree:** any change to a shared entity/model, a workflow state or transition, an authorization rule (policy/permission), or a service/job/event interface requires agreement from the **Lead/architecture role** and from every affected module's accountable engineering role (section 2) **before** parallel implementation starts. The initiating module does not unilaterally change a shared contract.
- **Where decisions are recorded:**
  - Clinic policy and service decisions (values, thresholds, retention, authorization rules): [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md). Only A1-D07 clinical values remain gated there; this document invents none.
  - Engineering conventions (module boundaries, naming, layout, cross-module rules): this document. Amend it with a dated entry rather than silently replacing a convention.
  - Module-specific implementation decisions: recorded by the owning package in its work-package record, referencing this document and the A1-T2 register where policy is involved.
- **Coordination notes surfaced by A2-T1 (not decided here):**
  - Security/authorization (B1): single authentication mechanism (Sanctum vs. JWT), `User` relocation to IdentityAccess, and the role/permission matrix.
  - Data-model (B2): Patient factory definition, normalized entity migrations, and final state lists (B2-T2, per A1-D03).
  - QA/test (A2-T2/C1): CI/test gates are A2-T2 scope; real PatientRegistry tests replace the placeholder at the target test location in C1.
  - Clinical workflow reviewer / clinic stakeholders: A1-D07 clinical values (gated) and pre-production confirmation of the provisional A1-D10/A1-D11/A1-D12 standards.

## 8. Acceptance-criteria verification

A2-T1 criteria (DEVELOPMENT_PLAN.md section 5): *"Each target module has an owner and documented boundary; workflow and authorization rules are assigned to application services/policies rather than controllers or views."*

| Criterion element | Evidence |
|---|---|
| Each of the 9 target modules has an owner | Section 2 register: accountable engineering role per module (from ARCHITECTURE.md "Module ownership and boundaries"), consistent with MULTI_AGENT_SKILLS.md roles. |
| Each module has a documented boundary | Section 2 per-module owns / does-not-own, key entities, and cross-module prohibitions; section 5 rules 1–2. |
| Workflow rules assigned to application services | Section 1 layer table; section 2 service surface per module (transitions/transactions owned by services). |
| Authorization rules assigned to policies | Section 1 layer table; section 2 policy surface per module (including Results' authorization gate and Delivery's non-authorizing role). |
| Controllers/views do not own rules | Section 1 "must not" column; section 3 SPA resolution (frontend renders only). |
| Naming/ownership conventions for migrations, policies, services, jobs, events, tests (story A2 subtask) | Section 4 naming table; section 3 layout (migrations/factories/seeders in `database/`, tests in `tests/{Feature,Unit}/Modules/<Module>/`). |
| Target modules fit existing namespaces/models (story A2 subtask) | Section 6 current-state mapping; Patient skeleton moved to `app/Modules/PatientRegistry/` in this package; `User` target boundary documented with B1 migration path, model not moved. |
| No invented clinic policy | "Status and use" above; gated A1-T2 values referenced by ID only, never supplied. |

## Decision history

- **2026-12-11:** A2-T1 established. Module register, Laravel layout (including Blade-vs-SPA resolution), naming conventions, cross-module rules, current-state mapping, and change-coordination convention recorded. Patient skeleton aligned to `app/Modules/PatientRegistry/` (namespace-only move, behavior unchanged); `User` left in place for B1.
- **2026-12-11 (audit):** A2-T1 record audited against the repository. No convention changed. Corrections: patients-migration ownership recorded in section 6; Sanctum/JWT coordination note completed (both packages installed, `api` guard defaults to `jwt`); empty `app/Http/Requests|Resources/` directories noted. Code alignment: `Patient::newFactory()` added so `Patient::factory()` resolves `Database\Factories\PatientFactory` after the model move (verified broken before, working after; no behavior change).
- **2026-12-11 (B1-T1 completion):** The `User` relocation prescribed in §2.1/§6 is complete. `App\Models\User` moved to `App\Modules\IdentityAccess\Models\User` (JWT subject removed, Sanctum `HasApiTokens` added); `config/auth.php` `AUTH_MODEL` default and `api` guard driver (`sanctum`) updated; `UserFactory` (`@extends` docblock, explicit `$model`, role/status defaults), `DatabaseSeeder` (calls `RolePermissionSeeder`; Test User seeded as active administrator), and `PatientPolicy` import updated together. The Sanctum-vs-JWT coordination note in §7 is resolved: **Sanctum replaces JWT** (user-directed 2026-12-11; `config/jwt.php` and JWT env references removed, composer package removal deferred to a follow-up). Role/permission matrix, account lifecycle service/policy, and unresolved policy decisions are recorded in [B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md). No convention in this document changed; §6 row updated by dated entry only.
