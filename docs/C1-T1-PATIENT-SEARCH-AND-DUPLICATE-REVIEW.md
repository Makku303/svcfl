# C1-T1 — Patient search and duplicate review

Work package **C1-T1** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic C). Accountable roles: **Workflow / backend agent** and **Security / authorization agent**. Policy source: **A1-D01** in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md) (approved 2026-12-11; exact identifier list confirmed by the user for this build on 2026-12-15).

## Acceptance criteria (plan §5, C1-T1)

> Search uses only approved identifiers; candidate records are not silently merged; merge/review is permission-checked, auditable, and preserves history.

## Approved identifiers (A1-D01, confirmed 2026-12-15)

Search accepts exactly one mode per call:

| Mode | Input | Match |
|---|---|---|
| System patient ID | `patient_id` | Exact `patients.id` |
| Visit number | `visit_number` | Patient checked in under that visit |
| Exact name + DOB candidate check | `first_name` + `last_name` + `date_of_birth` (all required) | Exact structured name parts and DOB |

No other field is searchable. Phone, email, address, and partial-name queries are rejected (422) rather than silently widened. Merged duplicates are excluded from results; they resolve through their surviving record.

## Endpoints

All under `auth:sanctum` + `active_account`, authorization enforced server-side by `PatientPolicy` via `ManagePatientRegistryService`:

| Endpoint | Permission | Behavior |
|---|---|---|
| `GET /api/v1/patients/search` | `search_patients` (registration_lead, registration_staff) | Minimized candidates: `id`, `first_name`, `last_name`, `date_of_birth`, `contact_phone_last4`. Full phone/email/address are never returned. |
| `POST /api/v1/patients` | `register_patients` | Creates a new patient; returns the patient plus exact name+DOB `candidates` for staff review. Candidates are never auto-merged. Audited (`patient.registered`, ids only). |
| `POST /api/v1/patients/{patient}/merge` | `merge_patients` (**registration_lead only**) | Body: `target_patient_id` (surviving record) + required `reason`. Transactional: writes `patient_merges` history, sets source `merged_into_patient_id`/`merged_at`, emits `patient.merged` audit (ids + reason only). |

## Merge semantics (A1-D01)

- **Never auto-merge.** Registration always creates a new record; possible duplicates surface as candidates for a human decision.
- **Permission-checked:** only `registration_lead` holds `merge_patients` (B1-T1 matrix). Registration staff and all other roles receive 403.
- **Auditable:** one append-only `patient_merges` row (source, target, actor, reason, timestamp) plus one `audit_events` row in the same transaction. Payloads carry ids and the staff reason only — never demographics.
- **History-preserving:** neither record is deleted; visits stay attached to the patient they were created under. The source gains a `merged_into_patient_id` pointer to the survivor. `patient_merges` rows are append-only (model guard throws on update/delete).
- **Guards:** self-merge, merging an already-merged source, and merging into an already-merged target are all denied (403). A merged record is read-only (`PatientPolicy::update` denies it).

## Schema

Migration `2026_12_15_000300_add_patient_merge_history.php` (PatientRegistry-owned):

- `patients.merged_into_patient_id` (nullable FK → `patients`, restrictOnDelete) + `merged_at`, indexed.
- `patient_merges`: `source_patient_id`, `target_patient_id`, `merged_by`, `reason`, timestamps; both patient FKs and the user FK restrict deletion.

## Tests

- `PatientSearchTest` — each approved identifier mode, minimized output (no full phone/email/address), rejection of unapproved identifiers, unauthorized/inactive/unauthenticated denial, merged-duplicate exclusion.
- `PatientRegistrationTest` — creation, candidate surfacing without merging, audit without demographics, unauthorized denial, validation.
- `PatientMergeTest` — lead-only merge, history preservation (both rows + visit linkage), audit contents, reason requirement, self/already-merged guards, append-only history, policy unit checks.

Full backend suite: **262 passed (1227 assertions)**.

## Out of scope / outstanding

- **C1-T2** (visit creation, visit-number generation, check-in UX) is a separate work package; this package only reads visits for the visit-number search mode.
- **C1-T3** (privacy/edge-case verification by security + QA) remains separate; the tests above cover C1-T1's own criteria, not the full C1-T3 matrix (e.g. visit-number collisions belong to C1-T2).
- No frontend screen is included: the plan assigns check-in/visit-summary screens to C1-T2 (frontend/workflow UX). The API returns minimized candidates ready for that UI.
- Search audit: A1-D01 requires auditable merge/review; routine searches are not individually audit-logged (consistent with B3-T1's sensitive-change scope). **Resolved 2026-12-15** (recommended standard): routine searches stay unlogged; registration, merge, and check-in remain audited. Revisit only on privacy-owner direction.
