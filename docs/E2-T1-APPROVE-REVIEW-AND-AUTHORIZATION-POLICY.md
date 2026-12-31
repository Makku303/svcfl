# E2-T1 - Approve review and authorization policy

Work package **E2-T1** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic E). Accountable role: **Clinical workflow reviewer**. Policy source: **A1-D06** in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md).

## Acceptance criteria (plan §5, E2-T1)

> Laboratory leadership approves criteria and roles, including an explicit decision on separation of duty; unapproved criteria are not hard-coded.

Subtask scope: *Reviewer eligibility, review criteria, reasons, separation-of-duty decision.*

## Delegation and integration record

The development-plan orchestrator followed the assigned role directly because E2-T1 has only the Clinical workflow reviewer role:

- **Clinical workflow reviewer:** reviewed result entry, review, authorization, and amendment ownership against A1-D06 and the existing result workflow. The role identified no additional laboratory-specific reviewer eligibility or review criterion to invent.
- No implementation behavior was changed for this policy package. E2-T2 owns the review history, authorization gate, transition service, idempotency, and audit implementation; E2-T3 owns reviewer UX and controls.

## Approved reviewer and authorization policy

| Decision | Approved rule |
|---|---|
| Distinct actions | Entry, review, authorization, release, and amendment are distinct actions with separate permissions. |
| Eligible reviewer | A reviewer must hold `review_results` and may use the `result_reviewer` role for review decisions. |
| Eligible authorizer | An authorizer must hold `authorize_results` and use the `result_authorizer` role. Examination-type sub-scoping is not enabled at launch. |
| Separation of duty | **Self-authorization is prohibited.** The staff member who entered a result cannot authorize it. No exception applies at launch; a future exception requires a new recorded policy decision. |
| Complete-result gate | Authorization requires a value, approved clinical metadata or an explicit missing-metadata state, a valid validation status, an entered-work-item state, and no unresolved entry flag. |
| Review criteria | Before authorization, the reviewer verifies: the value is present and plausible for the examination/unit; approved reference metadata is present or explicitly flagged missing; specimen/work-item state is valid; unresolved entry flags are addressed; and the decision plus any required reason is recorded. |
| Approved decision | An approved decision records the result, reviewer/authorizer, timestamp, and `approved` decision. A missing result value or missing approved metadata is not authorized. |
| Requested changes | A reviewer requesting changes must provide a reason. The result moves to `needs_review`, the change request is append-only, and the entrant or an authorized staff member may resubmit for review. |
| Repeated authorization | A repeated authorization request has an explicit conflict or idempotency outcome; it must not create a duplicate approval or overwrite prior review history. |
| Amendment authority | Amendment authority remains separate. `amend_results` is assigned only to `result_authorizer`; entrant self-amendment is prohibited by analogy to self-authorization. Amendment also requires re-authorization by a non-entrant before re-release. |
| Approval owner | Laboratory director or designated quality lead owns reviewer eligibility and review criteria. Named individuals remain TBD and must be assigned by clinic/technical leadership before production activation. |

## State and review contract

The launch review contract is:

- `draft` -> `entered` on submission.
- `entered` may move to `needs_review` when a reviewer requests changes.
- `needs_review` may move back to `entered` on resubmission.
- `entered` may move to `authorized` only by an eligible authorizer who is not the entrant and only after the complete-result guards pass.
- Authorization records actor, time, and an append-only review decision.
- `authorized` may move to `released`; result review history remains append-only and attributable.

The policy does not permit direct authorization from `draft`, authorization of a missing/invalid/incomplete result, or a released result to be silently changed.

## Architecture and implementation contract

- **A1-D06 is the canonical review/authorization-policy source.** E2-T2 must consume this policy rather than infer it from UI visibility or caller-supplied role data.
- Authorization must be enforced on the server through the existing permission and actor checks.
- Separation of duty is based on the persisted entrant and authenticated actor; UI hiding is not a substitute.
- Complete-result criteria must be enforced before authorization and release. Exact reference ranges and critical clinical values remain gated under A1-D07 and must not be invented.
- Review decisions must remain append-only and retain result, reviewer/authorizer, decision, reason where required, and timestamp.
- Audit events must remain distinct from clinical review history and must not log unnecessary patient or clinical value details.
- Repeated authorization, invalid transitions, missing metadata, unauthorized actors, and incomplete results must return explicit safe outcomes.

## Acceptance-criteria verdict

| Criterion | Verdict | Evidence |
|---|---|---|
| Laboratory leadership approves criteria and roles | Verified for role-level policy | A1-D06 records laboratory director/designated quality-lead ownership and approval evidence; the eligible authorizer, reviewer, and amendment roles are defined in the role/permission matrix. |
| Separation-of-duty decision is explicit | Verified | A1-D06 prohibits self-authorization without launch exceptions. The workflow service separately requires the authorizing actor not to be the entrant. |
| Unapproved criteria are not hard-coded | Verified | The review checklist is documented here and in A1-D06. Clinical reference intervals and thresholds remain under A1-D07 and are not invented or substituted. |

## Outstanding policy/operations items

- Assign a named laboratory director or designated quality lead before production activation.
- Confirm that the approved role matrix is provisioned to named accounts before activation.
- E2-T2 must implement and test complete-result, duplicate, invalid-transition, and attribution behavior.
- E2-T3 must present the information needed for the approved review checklist and display denied/incomplete cases clearly.
