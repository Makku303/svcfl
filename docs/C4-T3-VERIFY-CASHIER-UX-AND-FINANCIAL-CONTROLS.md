# C4-T3 - Verify cashier UX and financial controls

Work package **C4-T3** (see [DEVELOPMENT_PLAN.md](./DEVELOPMENT_PLAN.md) section 5, Epic C).

## Accountable roles

- **Frontend / workflow UX agent:** verified the cashier route, exact-order lookup, partial-payment and reconciliation views, actionable validation states, reversal confirmation, receipt display, and duplicate-submission handling.
- **Security / authorization agent:** verified server-side `PaymentPolicy` enforcement for posting and reversal/refund/adjustment capabilities, inactive and role-less account denials, and privacy-aware reference handling.
- **QA / test agent:** verified focused payment API, policy, model, and service behavior including partial payments, duplicate retries, cross-record mismatch, failed transactions, reversals, refunds, and adjustments.

The orchestrator followed the assigned roles directly because no separate delegated agent was available. No work outside the C4-T3 scope was added.

## Subtask scope

- Cashier permissions.
- Audit, idempotency, and reconciliation behavior.
- Partial-payment and failed-transaction tests.
- Reversal and refund controls.

## Implementation evidence

### Frontend

- [CashierPage.tsx](../frontend/src/pages/CashierPage.tsx) provides exact order-number lookup, charge and balance reconciliation, partial allocation entry, cash/card selection, receipt viewing, and linked reversal/refund/adjustment actions.
- The cashier route requires the `post_payments` permission in [App.tsx](../frontend/src/App.tsx).
- The UI requires a reason and reference for consequential history actions and requires explicit confirmation for a full reversal.
- Duplicate posting and linked adjustments/refunds reuse the same idempotency key only when the operation signature is unchanged.
- Validation, server validation, failed-transaction, network uncertainty, success, and receipt states are surfaced to staff.

### Security and authorization

- [PaymentPolicy.php](../backend/app/Modules/Orders/Policies/PaymentPolicy.php) restricts lookup/posting to `PostPayments` and reversals/refunds/adjustments to `ReversePayments`.
- [ManagePaymentWorkflowService.php](../backend/app/Modules/Orders/Services/ManagePaymentWorkflowService.php) applies the policy through Laravel gates for every payment use case, rather than relying on frontend visibility.
- Sensitive legacy card-like references are stored for compatibility only where required, redacted from API responses, and rejected for new transactions.
- Audit events retain actor, action, entity, amount, allocation, and reason data while avoiding sensitive reference values.

### Financial controls

- Partial payments allocate positive amounts to charge items and leave the unpaid balance visible.
- Posting and linked adjustments/refunds use database idempotency keys scoped to the cashier and payload hash checks.
- Full reversals create a distinct negative transaction linked to the original payment and keep append-only history.
- Refunds and adjustments create linked negative transactions and cannot exceed the original paid allocations.
- Transaction and audit writes share database transactions; failed writes roll back together.

## Acceptance criteria verdict

| Criterion | Verdict | Evidence |
|---|---|---|
| Only authorized cashiers can post or reverse permitted transactions | Verified | The `cashier` role has `post_payments` and `reverse_payments`; policy tests deny administrator, registration, collection, inactive, and role-less accounts. |
| Reversals/refunds are new auditable records | Verified | Refund/reversal/adjustment transactions link to originals, retain negative allocations, and emit audit events instead of deleting or overwriting originals. |
| Tests cover partial payment | Verified | API and service tests cover exact charge allocation and remaining balances. |
| Tests cover duplicate posting | Verified | API and service tests verify retries return the original payment, create no duplicate audit, and reject changed payloads for the same key. |
| Tests cover failed transactions | Verified | API and service tests verify overpayments, cross-order allocations, invalid references, audit rollback, and no partial payment/allocation records. |

## Verification results

Backend:

- `php artisan test --filter='Payment(ApiWorkflow|Policy|ModelSchema)|ManagePaymentWorkflowService'`
- Result: **35 passed, 220 assertions**.

Frontend:

- `npm run build`
- Result: **passed**; Vite production build completed.
- `npm run lint`
- Result: **passed**.

## Outstanding items

- Assign named clinic finance/operations and approval-role owners before production activation.
- Review UI behavior in a browser against the application's available authentication and navigation state; this package has not replaced backend policy or test verification with browser automation.
