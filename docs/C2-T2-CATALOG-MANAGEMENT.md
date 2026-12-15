# C2-T2 — Build and verify catalog management

Work package **C2-T2** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic C). Accountable roles: **Frontend / workflow UX agent** and **QA / test agent**. Prerequisite: **C2-T1** catalog and package data API ([C2-T1-CATALOG-AND-PACKAGE-DATA.md](./C2-T1-CATALOG-AND-PACKAGE-DATA.md)). Policy sources: **A1-D07** (clinical metadata gate) in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) and the **B1-T1** role/permission matrix in [B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md](./B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md).

## Acceptance criteria (plan §5, C2-T2)

> Authorized users can manage approved catalog data; inactive/expired items cannot be newly selected; tests prove effective-date and historical stability behavior.

## Delegation record

Per the development-plan orchestrator skill, work was divided by the accountable roles with disjoint file ownership:

- **Frontend / workflow UX** owned `frontend/**`: catalog screens, permission-gated controls, specimen/preparation/result-metadata presentation, price/version history views.
- **QA / test** owned a new backend verification test file: criterion-by-criterion coverage mapping against the C2-T1 suite plus gap tests for the behavior the screens depend on.

The frontend delegate failed with a provider error after producing its work; the orchestrator reviewed the partial implementation, completed the role directly (two integration fixes below), and re-ran all checks. No separate delegation occurred for the completion fixes.

## Frontend (React SPA)

Route **`/catalog`**, gated by `ProtectedRoute` any-of permissions `manage_catalog` or `place_orders` (mirrors the server-side browse policy). A **Catalog** link appears in the header only for users who can browse. UI gating is usability only — the backend enforces authorization on every endpoint and 403s are surfaced to the user.

### Examinations

- List table: code, name, current price, orderable-status badge with a text reason, and a details toggle. Client-side search by code/name.
- Create form (`manage_catalog` only): code, name, description, specimen type, preparation instructions, unit price, unit, optional effective-from, active flag. Per-field server errors under inputs (`aria-describedby`) plus an alert summary; input preserved on recoverable errors; submit disabled while pending.
- Detail view: definition summary (including specimen type and preparation instructions), orderable badge/reason, price history table (price, effective window, recorded-by), record-new-price form (effective-dated, `datetime-local` converted to ISO), edit form (changed fields only; a new unit price appends an effective-dated record), and deactivate/reactivate behind an explicit two-step confirmation (no `window.confirm`).
- Result metadata (`reference_range`, `critical_threshold`) is shown **read-only** with a "pending approval" note: approved clinical values await laboratory-lead approval under **C2-T3** (A1-D07). No entry/edit fields are offered and no values are defaulted.

### Packages

- List table: code, name, current price, saleable window, orderable-status badge/reason, details toggle; client-side search.
- Create form (`manage_catalog` only): definition fields, saleable window, optional first-version window, and dynamic component rows (examination picker limited to active examinations, quantity per row, add/remove row, duplicate selection disabled client-side as usability only — the server validates composition).
- Detail view: definition summary, versions list (version number, effective window, creator, components with examination code/name and quantity), price history, record-price form, edit-definition form, create-new-version form (copy states prior versions are preserved and changes affect future orders only), and confirmed deactivate/reactivate.

### Orderable status presentation

Selectability is gated on the server-computed `is_orderable_now`, never on price alone. Badges carry text reasons: *Orderable*, *Inactive — cannot be newly ordered*, *No current price in effect*, *Not yet effective*, *Expired*, *No current version in effect*. QA found that `price_at_now` falls back to the `unit_price` cache when no price record covers now, which can look valid while the entry is not orderable; the screens therefore label such values "(no price in effect)" via `currentPriceDisplay` instead of presenting them as a current price.

### Permissions UX

Browse-only users (`place_orders` without `manage_catalog`) see read-only lists/details with an explicit notice that administration requires the `catalog_administrator` permission; no create/edit/price/version/deactivate controls are rendered. Users with neither permission see the route denied state.

### Accessibility

Semantic tables with captions and scoped headers, labelled native controls, visible focus (existing CSS), status conveyed by text (not color alone), loading/empty/error/unauthorized states, focus moved to detail headings on selection, and recoverable-error input preservation — following the C1-T2 check-in patterns.

## Tests

- `CatalogManagementVerificationTest` (18 tests, new) — list/show payloads expose orderability, price, and history correctly for inactive, expired, not-yet-effective, and future-priced entries (examinations and packages, including future-only version and version-gap cases); browse-only staff denied on **every** mutating endpoint for both entry types (403, no writes/audits) while still able to view single inactive entries; cashier browse/view denial; unauthenticated denial; double-reactivation rejection; package `priceAt` past/current/future resolution; `currentVersionAt` gap handling; version-window-outside-package-window rejection (both directions, create and version endpoints); package price-window validation; price-recording, package-update, and reactivation audits; standalone examination snapshot stability after price/rename/deactivation edits.
- Existing C2-T1 suites (`CatalogExaminationApiTest`, `CatalogPackageApiTest`, `CatalogSnapshotStabilityTest`, `CatalogModelTest`) cover the remaining happy paths, composition validation, effective-date resolution, and historical snapshot stability.

Results (this environment):

- Backend: `php artisan test --filter=Catalog` → **73 passed (412 assertions)**; full suite `php artisan test` → **367 passed (1867 assertions)**.
- Frontend: `npm run build` (tsc strict + vite) and `npm run lint` both pass.

## Acceptance-criteria verdicts

| Criterion | Verdict | Evidence |
|---|---|---|
| Authorized users can manage approved catalog data | Verified (API + screens built against it) | C2-T1 happy-path/audit tests; new audit tests; screens expose create/edit/price/version/deactivate/reactivate to `manage_catalog` only. |
| Inactive/expired items cannot be newly selected | Verified at catalog layer | `is_orderable_now=false` proven in list/show payloads for inactive, expired, not-yet-effective, future-priced, and version-gap entries; screens badge these as not orderable with reasons. End-to-end order-selection blocking is C3 (no order endpoint yet). |
| Tests prove effective-date behavior | Verified | `priceAt`/`currentVersionAt` resolution across past/current/future/gap cases; future prices do not change current price; window validation both directions. |
| Tests prove historical stability | Verified | `CatalogSnapshotStabilityTest` (package price/version/rename/deactivation) plus new standalone-examination snapshot test. |

## Out of scope / outstanding

- **C2-T3** (clinical workflow reviewer) gates approved specimen/preparation text and result-metadata values (reference intervals, critical thresholds) with approver/source records. Until then those fields stay null/generic and read-only in the UI — no values are invented here (A1-D07).
- **C3** (order placement) consumes `is_orderable_now`/`priceAt()`/`currentVersionAt()` to block selection of inactive/expired entries end-to-end and snapshot them onto order lines.
- Browser-level Sanctum cookie flow was not exercised end-to-end in this environment (same limitation noted in C1-T2); the HTTP surface is covered by feature tests and the SPA uses the B1-T2 axios session transport unchanged. A manual browser pass (login → catalog browse as ordering staff → administer as catalog administrator) is recommended before release.
- Overlapping price/version windows resolve by latest `effective_from`/`version_number` with no overlap rejection. **Resolved 2026-12-15** (recommended standard): overlapping windows are rejected at entry (422) in a C2 follow-up; latest-`effective_from` resolution remains the read fallback for legacy/imported rows only.
- Migrated legacy catalog rows carry 0.00 prices and no price history (B3-T2 §8); a catalog administrator prices them through these screens before they are treated as sellable entries (B3-T3 Q5).
