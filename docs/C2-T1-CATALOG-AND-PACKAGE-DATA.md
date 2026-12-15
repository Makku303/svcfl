# C2-T1 — Catalog and package data

Work package **C2-T1** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic C). Accountable roles: **Data-model agent** and **Workflow / backend agent**. Policy sources: **A1-D07** (clinical metadata gate) and the **B1-T1** role/permission matrix in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) and [B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md). Module boundary: [A2-T1-MODULE-BOUNDARIES-AND-CONVENTIONS.md](./A2-T1-MODULE-BOUNDARIES-AND-CONVENTIONS.md) §2.4 (Catalog).

## Acceptance criteria (plan §5, C2-T1)

> Individual examinations and packages remain distinct; invalid package composition is rejected; catalog edits do not mutate historical order snapshots.

## Design

Examinations and packages are **distinct, separately priced** catalog entries (ARCHITECTURE §6): an examination is individually saleable; a package is a saleable bundle whose components resolve into examination work items at order time (C3). This package builds the catalog data layer and its administration API on top of the B2-T1 schema; it does not place orders.

### Prices are effective-dated records

- `examination_price_records` / `package_price_records` (migration `2026_12_15_000500`): append-only price history with `unit_price`, `effective_from`, `effective_to`, and `recorded_by`. The price applicable at a time is the latest record whose `effective_from` is at or before that time and whose `effective_to`, when set, is after it (`Examination::priceAt()` / `Package::priceAt()`).
- `examinations.unit_price` / `packages.unit_price` remain the **current-price cache**, kept in sync by `ManageCatalogService` whenever a record effective now is written. Legacy-imported rows (0.00, no price records) resolve to the cache value, so existing data keeps working unchanged.
- Price records are never edited or deleted through the service: a price change is a new record. Future-dated records do not change the current price.

### Package composition is versioned

- `package_versions` (migration `2026_12_15_000500`): `version_number` (unique per package), effective window, `created_by`. `package_items.package_version_id` ties each component row to its version; legacy rows keep NULL (unversioned composition).
- Creating a package writes version 1 with its components. Composition changes create a **new version** (`createPackageVersion`); prior versions are never edited, so orders that resolved an earlier version keep their meaning.
- A version window must sit **inside** the package saleable window (`packages.effective_from/effective_to` from B2-T1).
- Uniqueness moved from `unique(package_id, examination_id)` (B2-T1) to `unique(package_version_id, examination_id)` (migration `2026_12_15_000501`) so the same examination can appear in successive versions. For NULL-version legacy rows, SQLite/MySQL treat NULLs as distinct in unique indexes, so per-package uniqueness there is enforced by `ManageCatalogService::resolveComponents`.

### Orderability

`isOrderableAt($at)` is the single "can be newly ordered" predicate (used by C3 later):

- Examination: active, and a covering price record exists when price history has been recorded (legacy rows fall back to the cache).
- Package: active, inside its saleable window, covering price record when history exists, and — when versions exist — a version covers `$at` with at least one component; unversioned legacy packages fall back to their `package_items`.

Inactive or expired entries therefore cannot be newly ordered, while historical orders remain readable from their snapshots.

### Historical stability

Orders copy description, price, and component provenance at order time (`order_items` snapshots, `ordered_examinations` with `package_id`/`package_item_id` — B2-T1, consumed by C3). This service never writes to those tables. `CatalogSnapshotStabilityTest` proves that later price changes, new versions, renames, and deactivation leave historical snapshots untouched.

### Clinical metadata gate (A1-D07)

`reference_range` and `critical_threshold` remain nullable generic metadata columns. No clinical values are seeded, defaulted, or enabled here; approved values with source/approver/effective dates are the **C2-T3** gate (clinical workflow reviewer). Specimen type and preparation instructions are plain catalog fields on the examination.

## Endpoints

All under `auth:sanctum` + `active_account`, authorization enforced server-side by `ExaminationPolicy`/`PackagePolicy` via `ManageCatalogService`. Administration requires `manage_catalog` (**catalog_administrator only**, B1-T1 matrix); browsing requires `manage_catalog` or `place_orders`. There are no delete endpoints: deactivation is the retirement path.

| Endpoint | Permission | Behavior |
|---|---|---|
| `GET /api/v1/catalog/examinations` | browse | Examinations with price history, `price_at_now`, `is_orderable_now`. |
| `POST /api/v1/catalog/examinations` | `manage_catalog` | Creates the examination + initial price record (effective `effective_from` or now). Audited (`examination.created`). |
| `GET /api/v1/catalog/examinations/{examination}` | browse | One examination with price history. |
| `PUT /api/v1/catalog/examinations/{examination}` | `manage_catalog` | Definition fields; a `unit_price` appends a new price record effective now. Audited (`examination.updated`, changed fields only). |
| `POST /api/v1/catalog/examinations/{examination}/prices` | `manage_catalog` | Appends an effective-dated price record. Audited (`examination.price_recorded`). |
| `POST /api/v1/catalog/examinations/{examination}/deactivate` / `reactivate` | `manage_catalog` | Sets `is_active` false/true; double-toggle rejected (422). Audited. |
| `GET /api/v1/catalog/packages` | browse | Packages with price history, versions + components, `price_at_now`, `is_orderable_now`. |
| `POST /api/v1/catalog/packages` | `manage_catalog` | Creates package + initial price record + version 1 from `components`. Audited (`package.created`). |
| `GET /api/v1/catalog/packages/{package}` | browse | One package with history and versions. |
| `PUT /api/v1/catalog/packages/{package}` | `manage_catalog` | Definition fields incl. saleable window; `unit_price` appends a price record. Audited (`package.updated`). |
| `POST /api/v1/catalog/packages/{package}/prices` | `manage_catalog` | Appends an effective-dated price record. Audited (`package.price_recorded`). |
| `POST /api/v1/catalog/packages/{package}/versions` | `manage_catalog` | New composition version (next `version_number`) with effective window inside the package window. Audited (`package.version_created`). |
| `POST /api/v1/catalog/packages/{package}/deactivate` / `reactivate` | `manage_catalog` | Sets `is_active` false/true; double-toggle rejected (422). Audited. |

## Validation (invalid package composition is rejected)

Enforced in `ManageCatalogService::resolveComponents` (422 with field-level errors, nothing written):

- Empty composition (`components` required, min 1).
- Duplicate examination within one version.
- Unknown examination id.
- Inactive examination as a component.
- Non-positive quantity.

Also enforced: unique `code` per entry type, non-negative prices, sane effective windows (`effective_to` after `effective_from`), version windows inside the package window. Database backstops (SQLite triggers / MySQL CHECK constraints, B2-T3 precedent): non-negative prices and sane windows on the new tables and on `examinations`/`packages`.

## Schema

Migrations `2026_12_15_000500_add_catalog_pricing_and_package_versions.php` and `2026_12_15_000501_version_package_item_uniqueness.php` (Catalog-owned):

- `examination_price_records`: `examination_id` (FK restrict), `unit_price`, `effective_from`, `effective_to` nullable, `recorded_by` (FK restrict), timestamps; index `(examination_id, effective_from)`.
- `package_price_records`: same shape for packages.
- `package_versions`: `package_id` (FK restrict), `version_number`, `effective_from`/`effective_to` nullable, `created_by` (FK restrict), timestamps; `unique(package_id, version_number)`, index `(package_id, effective_from)`.
- `package_items.package_version_id` (nullable FK → `package_versions`, restrictOnDelete); uniqueness now `unique(package_version_id, examination_id)`.
- `packages_orderable_index` on `(is_active, effective_from, effective_to)`.

## Tests

- `CatalogExaminationApiTest` — creation with initial price record, audit contents, duplicate code, negative price, required fields, unauthorized/unauthenticated denial, browse-vs-administer permissions, update + price append, future price does not change current price, `priceAt` resolution, window validation, deactivate/reactivate (+ double-toggle rejection), legacy cache fallback, future-only price not orderable.
- `CatalogPackageApiTest` — creation with components + version 1, audit, empty/duplicate/unknown/inactive/non-positive-quantity composition rejection, duplicate code, bad saleable window, unauthorized denial, browse permissions, new version increments and preserves prior version, version window outside package window rejected, `currentVersionAt` resolution, future price, expired package not orderable but readable, deactivate/reactivate, update price append, legacy unversioned orderability, component-less package not orderable.
- `CatalogSnapshotStabilityTest` — historical order snapshots unchanged after price/version/rename/deactivation edits; examinations and packages remain distinct entries.
- `CatalogModelTest` (B2-T1, updated) — duplicate-component rule is now version-scoped.

Full backend suite: **349 passed (1709 assertions)**.

## Out of scope / outstanding

- **C2-T2** (frontend catalog screens, permissions UX, history views) is a separate work package; this package delivers the API the screens will use.
- **C2-T3** (clinical workflow reviewer) gates approved specimen/preparation text and result metadata values (reference intervals, critical thresholds) with approver/source records. Until then those fields stay null/generic — no values are invented here (A1-D07).
- **C3** (order placement) consumes `priceAt()` / `isOrderableAt()` / `currentVersionAt()` and snapshots them onto order lines; overlap handling and idempotent submission belong there.
- Migrated legacy catalog rows carry 0.00 prices and no price history (B3-T2 §8); a catalog administrator prices them through this API before they are treated as sellable entries (B3-T3 Q5).
