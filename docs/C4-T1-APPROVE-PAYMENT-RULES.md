# C4-T1 — Approve payment rules

Work package **C4-T1** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) §5, Epic C). Accountable roles: **Clinical workflow reviewer** and **Lead / architecture agent**. Policy source: **A1-D04** in [A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md](./A1-T2-POLICY-AND-SERVICE-DECISION-REGISTER.md).

## Acceptance criteria (plan §5, C4-T1)

> Finance/clinic owners approve documented rules and who may perform them; payment gating does not get inferred from laboratory status.

Subtask scope: *Payment method, receipt, partial payment, adjustment, refund/reversal, and collection gating decisions.*

## Delegation and integration record

The development-plan orchestrator followed the assigned roles directly because no separate delegation was required:

- **Clinical workflow reviewer:** reviewed the payment decisions for workflow separation, collection/release gating, and the need for explicit stakeholder approval. No clinic-specific policy was invented beyond A1-D04.
- **Lead / architecture agent:** checked the rule set against the architecture, existing workflow-state model, ownership boundaries, and downstream C4-T2/C4-T3 implementation scope.
- No implementation files or shared contracts were edited for this policy package. C4-T1 records approved decisions and leaves posting, receipt generation, and UI implementation to C4-T2/C4-T3.

## Approved payment rules

| Decision | Approved rule |
|---|---|
| Payment/laboratory separation | Payment status remains distinct from order, specimen, and result status. Laboratory state does not imply payment state and payment state does not imply laboratory state. |
| Collection gating | Collection may proceed before payment is complete. No collection gate is inferred from partial or unpaid payment status. |
| Release gating | No separate payment gate is inferred from payment or laboratory status. Release remains governed by explicit result authorization/release policy; a visit balance may be shown at close. Any future payment-based release gate requires a new recorded policy decision before E3 implementation. |
| Launch methods | Cash and card are accepted at launch. A method and reference are retained with the payment transaction. Other methods require finance/operations owner approval before enablement. |
| Receipts | Each payment transaction receives a system-generated unique receipt number. Legacy `OR NO` values are legacy references only and must not be reused as receipt numbers. |
| Partial payment | Partial payments are supported and the unpaid balance remains visible for visit/charge reconciliation. |
| Cancellation, adjustment, refund, and reversal | Cancellations, adjustments, refunds, and reversals are represented as new auditable transactions linked to the original payment. Original payment and audit records are not edited or deleted to conceal them. |
| Posting and reversal authority | Posting and reversing permitted transactions are restricted to cashier-permissioned staff. Cashier permissions, audit attribution, and failure behavior are implemented and verified in C4-T3. |
| Approval owner | Clinic finance/operations owns payment rule changes and performer authorization. Named individuals remain TBD and must be assigned by the clinic/technical team before production activation. |

## Architecture and implementation contract

- **A1-D04 is the canonical payment-policy source.** C4-T2 must consume it rather than infer policies from order, specimen, or result state.
- **C4-T2** owns payment/payment-item persistence, transactional posting, receipt/reference uniqueness, and receipt output data.
- **C4-T3** owns cashier permissions, audit/idempotency/reconciliation behavior, partial-payment and failed-transaction UX, and reversal/refund controls.
- Payment records must capture the related charge item(s), cashier, time, method, reference, amount, and resulting status.
- Repeated posting requests must remain idempotent; reversals/refunds must create linked new records rather than mutate or delete originals.
- The implementation must surface validation, authorization, duplicate, and transaction failures explicitly.

## Acceptance-criteria verdict

| Criterion | Verdict | Evidence |
|---|---|---|
| Finance/clinic owners approve documented rules | Verified | A1-D04 records the finance/operations owner role and approval evidence dated 2026-12-11. The approved values cover methods, receipts, partial payments, adjustments/refunds/reversals, authority, and collection/release gating. |
| Who may perform payment actions is documented | Verified for role-level launch policy | Only cashier-permissioned staff may post or reverse permitted transactions. Named individuals remain TBD under the register; this does not add an unapproved role or permission. |
| Payment gating is not inferred from laboratory status | Verified | A1-D04/A1-D03 require payment and laboratory state to remain independent; collection may proceed before payment completion and no payment gate is inferred for release. |

## Outstanding policy/operations items

- Assign named individuals for the clinic finance/operations decision owner and approve-role owner before production.
- Confirm any payment method beyond cash/card before enabling it.
- Confirm whether a future release gate is desired; the launch standard is no payment gate on result release.
- C4-T2 and C4-T3 must implement and test the documented transactions and controls.
