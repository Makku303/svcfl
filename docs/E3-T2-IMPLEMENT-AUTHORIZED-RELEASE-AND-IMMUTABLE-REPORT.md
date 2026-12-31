# E3-T2 - Implement authorized release and immutable report

Work package **E3-T2** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic E). Accountable roles: **Workflow / backend** and **Data-model**.

## Acceptance criteria

> Release is possible only for eligible authorized results; report snapshot cannot be silently changed; retries do not create duplicate releases.

## Implementation

- Added an append-only `result_releases` record with a unique release reference, per-result release number, actor, timestamp, and JSON report base.
- The workflow checks server-side release permission, authorized result state and provenance, complete/valid result data, and completed work-item status. Payment is not used as a release gate.
- Result locking serializes release attempts. Replaying a released result reuses its existing release record; a unique `(result_id, release_number)` constraint prevents duplicate release sequence entries.
- Audit history records release actor through the audit service and includes only release identifiers, never result values.
- Release snapshots and their parent results cannot be deleted; Eloquent updates and deletes of release snapshots are rejected.

The snapshot is a versioned internal persistence base, not an approved final report field specification. Patient identity fields, report presentation, and download access remain gated by E3-T1 owner decisions. No release, report-rendering, download, or delivery endpoint is exposed by this package.

## Role boundaries and integration

The workflow/backend and data-model responsibilities were applied directly; separate role delegates were not started. The release service integrates with E2 authorization, the existing `release_results` permission, result status, ordered-examination state, and audit recorder. E3-T3 delivery tracking and E3-T5 end-to-end validation remain separate work.

## Verification

- `php artisan test tests/Feature/Modules/Results` — **37 passed** (145 assertions).
- `php artisan test --filter=test_result_lifecycle_is_audited_without_clinical_values` — **1 passed** (18 assertions).
- `vendor/bin/pint --test` on changed PHP files — **passed**.

## Outstanding gates

- E3-T1 exact report contents and in-system download access model need laboratory and privacy-owner confirmation.
- Do not expose or activate release until identity verification, audit, delivery-failure behavior, and the full end-to-end gate in [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §6 are satisfied.
