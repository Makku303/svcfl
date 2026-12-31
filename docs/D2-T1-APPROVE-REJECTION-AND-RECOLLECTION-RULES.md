# D2-T1 - Approve rejection and recollection rules

Work package **D2-T1** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic D). Accountable role: **Clinical workflow reviewer**. Policy source: **A1-D05** in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md).

## Acceptance criteria (plan §5, D2-T1)

> Laboratory leadership approves rejection/recollection states and reason requirements; rejected specimens cannot be treated as valid specimens.

Subtask scope: *Allowed rejection reasons, transitions, and recollection policy.*

## Delegation and integration record

The development-plan orchestrator followed the assigned role directly because D2-T1 has only the Clinical workflow reviewer role:

- **Clinical workflow reviewer:** reviewed specimen collection, receipt, rejection, recollection, and preserved history against A1-D05. The role identified no additional clinic-specific value to invent and did not replace laboratory leadership approval.
- No implementation files or shared contracts were edited for this policy package. State enforcement and reason validation remain implementation contracts for D2-T2; recollection worklist behavior remains D2-T3.

## Approved specimen rejection and recollection rules

| Decision | Approved rule |
|---|---|
| Collection/receipt/identity | Collection and receipt are separate attributable events. Staff confirm identity against the visit number plus patient name/DOB before labeling; the barcode remains opaque and contains no demographics. |
| Rejection reason | Rejection requires a reason from the approved coded list: `insufficient_quantity`, `hemolyzed`, `clotted`, `wrong_container`, `mislabeled_or_unlabeled`, `contaminated`, `expired_or_improper_transport`, `patient_mismatch`, or `other`. The `other` code requires free-text detail. |
| Rejection attribution | A rejection records the specimen, acting staff member, timestamp, reason code, and optional/required detail according to the reason. |
| Allowed pre-rejection states | Awaiting collection, collected, received, and in-process specimens may be rejected. A specimen is not rejected merely by changing a label or worklist view; it requires the explicit rejection action. |
| Recollection-required state | Collected, received, and in-process specimens may enter `recollection_required`. The state requires a reason and timestamp and remains actionable until a replacement specimen is created. |
| Rejected state | `rejected` is terminal for that specimen record. It may not be collected, received, processed, completed, or otherwise treated as valid. |
| Recollection | Recollection creates a new specimen in `awaiting_collection`, linked to the rejected/replaced specimen and to the same ordered examination/work item. The original specimen and event history remain visible and immutable. |
| Allowed replacement source | Recollection may only create a replacement from `rejected` or `recollection_required`. Recollection from another state is an invalid transition. |
| Duplicate recollection | A replacement specimen may not be created from an invalid or duplicate action. Recollection must be repeat-safe and must not overwrite or erase the prior specimen chain. |
| Authorization | Staff must hold the specimen rejection/recollection permission for their permitted action. A missing permission or invalid transition is rejected explicitly; no unauthorized fallback is allowed. |
| Approval owner | Laboratory/phlebotomy leadership owns the rule set and reason list. The named individual remains TBD and must be assigned by clinic/technical leadership before production activation. |

## State and transition contract

The permitted specimen transitions are:

- `awaiting_collection` -> `collected` or `rejected`
- `collected` -> `received`, `rejected`, or `recollection_required`
- `received` -> `in_process`, `rejected`, or `recollection_required`
- `in_process` -> `completed`, `rejected`, or `recollection_required`
- `recollection_required` -> `rejected`
- `rejected` -> no valid transitions
- `completed` -> no valid transitions

This contract preserves separate specimen states: a rejected or recollection-required specimen does not silently become a valid collected/received specimen. A replacement starts as a new awaiting-collection specimen and references the prior specimen.

## Architecture and implementation contract

- **A1-D05 is the canonical rejection/recollection policy source.**
- **D2-T2** owns persistent rejection events, reason-code/detail validation, actor/time attribution, replacement linkage, transition guards, duplicate protection, and history preservation.
- **D2-T3** owns staff worklist visibility and explicit permission/invalid-transition/duplicate errors.
- Rejection and recollection actions must remain inside transaction-backed workflow services. Direct status updates or UI-only transitions are not valid workflow paths.
- Rejection/recollection reason changes require a recorded laboratory policy decision; code must not silently substitute a new reason list.

## Acceptance-criteria verdict

| Criterion | Verdict | Evidence |
|---|---|---|
| Laboratory leadership approves rejection/recollection states | Verified for role-level policy | A1-D05 records laboratory/phlebotomy leadership approval evidence dated 2026-12-11 and a rejection-reason standard approved 2026-12-15. |
| Reason requirements are approved | Verified for policy; implemented in D2-T2 | Rejection/recollection enforce the approved coded list and require detail for `other`; actor, timestamp, and reason are persisted in append-only specimen events. |
| Rejected specimens cannot be treated as valid | Verified in current state model | `rejected` is terminal and has no allowed transitions. Existing workflow guards reject collection or other transitions from a rejected specimen. |

## Outstanding policy/operations items

- Assign a named laboratory/phlebotomy decision owner before production.
- D2-T2 now stores coded reasons, preserves event history, links each replacement to the same ordered work item, and rejects duplicate replacement creation.
- D2-T3 must expose recollection-required work in staff workflows and surface unauthorized, invalid, and duplicate actions.
