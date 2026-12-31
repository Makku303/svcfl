import { useRef, useState, type FormEvent } from 'react';
import {
  adjustPayment,
  getBillingOrder,
  getPaymentReceipt,
  postPayment,
  refundPayment,
  reversePayment,
} from '../api/payments';
import { getErrorMessage, getErrorStatus, getFieldErrors } from '../api/errors';
import type {
  BillingOrder,
  BillingOrderItem,
  BillingPayment,
  PaymentAdjustmentPayload,
  PaymentPostingPayload,
  PaymentReceipt,
} from '../api/types';

type PaymentMethod = 'cash' | 'card';
type HistoryAction = 'reverse' | 'refund' | 'adjustment';

interface ActiveAction {
  paymentId: number;
  action: HistoryAction;
}

interface IdempotencyEntry {
  signature: string;
  key: string;
}

function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
    return crypto.randomUUID();
  }
  return `payment-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function toCents(value: string): number | null {
  if (!/^\d+(?:\.\d{1,2})?$/.test(value)) {
    return null;
  }
  const [whole, fraction = ''] = value.split('.');
  return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
}

function amountLabel(value: string | null | undefined): string {
  return value ?? '—';
}

function formatDate(value: string | null | undefined): string {
  if (!value) {
    return '—';
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function allocationPayload(
  items: BillingOrderItem[],
  values: Record<number, string>,
  maximumByItem?: Map<number, number>,
): { allocations: PaymentPostingPayload['allocations']; total: number } | string {
  const allocations: PaymentPostingPayload['allocations'] = [];
  let total = 0;

  for (const item of items) {
    const value = (values[item.id] ?? '').trim();
    if (value === '') {
      continue;
    }
    const cents = toCents(value);
    if (cents === null || cents <= 0) {
      return `Enter a positive amount with up to two decimal places for ${item.description_snapshot}.`;
    }
    const available = maximumByItem?.get(item.id);
    if (available !== undefined && cents > available) {
      return `The amount for ${item.description_snapshot} exceeds its available balance.`;
    }
    allocations.push({ order_item_id: item.id, amount: (cents / 100).toFixed(2) });
    total += cents;
  }

  if (allocations.length === 0) {
    return 'Enter an amount for at least one charge item.';
  }
  return { allocations, total };
}

function paymentTitle(payment: BillingPayment): string {
  return payment.receipt_number
    ? `Receipt ${payment.receipt_number}`
    : `Payment #${payment.id}`;
}

function paymentAmount(payment: BillingPayment): string {
  if (payment.amount) {
    return payment.amount;
  }
  if (!payment.allocations?.length) {
    return 'the full recorded transaction amount';
  }
  const cents = payment.allocations.map((allocation) =>
    typeof allocation.amount === 'string' ? toCents(allocation.amount) : null,
  );
  if (cents.some((amount) => amount === null)) {
    return 'the full recorded transaction amount';
  }
  return `${(cents.reduce<number>((total, amount) => total + (amount ?? 0), 0) / 100).toFixed(2)}`;
}

function receiptDetails(receipt: PaymentReceipt): Array<[string, string]> {
  return [
    ['Receipt number', receipt.receipt_number],
    ['Order number', receipt.order_number],
    ['Payment ID', receipt.payment_id == null ? undefined : String(receipt.payment_id)],
    ['Amount', receipt.amount],
    ['Method', receipt.method],
    ['Reference', receipt.reference],
    ['Status', receipt.status],
    ['Issued', receipt.issued_at ? formatDate(receipt.issued_at) : undefined],
    ['Cashier', receipt.cashier_name],
  ].filter((entry): entry is [string, string] => Boolean(entry[1]));
}

export default function CashierPage() {
  const [orderNumber, setOrderNumber] = useState('');
  const [billing, setBilling] = useState<BillingOrder | null>(null);
  const [lookupError, setLookupError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const [busyAction, setBusyAction] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [serverErrors, setServerErrors] = useState<Record<string, string[]>>({});
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [reference, setReference] = useState('');
  const [allocations, setAllocations] = useState<Record<number, string>>({});
  const [activeAction, setActiveAction] = useState<ActiveAction | null>(null);
  const [actionMethod, setActionMethod] = useState<PaymentMethod>('cash');
  const [actionReference, setActionReference] = useState('');
  const [actionReason, setActionReason] = useState('');
  const [actionAllocations, setActionAllocations] = useState<Record<number, string>>({});
  const [reversalConfirmed, setReversalConfirmed] = useState(false);
  const [receipt, setReceipt] = useState<PaymentReceipt | null>(null);
  const [receiptError, setReceiptError] = useState<string | null>(null);
  const idempotencyRef = useRef(new Map<string, IdempotencyEntry>());

  function clearFeedback() {
    setSuccessMessage(null);
    setLookupError(null);
    setServerErrors({});
  }

  async function loadOrder(number: string, preserveSuccess = false) {
    setLoading(true);
    setLookupError(null);
    if (!preserveSuccess) {
      clearFeedback();
    }
    setReceipt(null);
    setReceiptError(null);
    try {
      const result = await getBillingOrder(number);
      setBilling(result);
    } catch (error) {
      setBilling(null);
      setLookupError(getErrorMessage(error));
    } finally {
      setLoading(false);
    }
  }

  async function handleLookup(event: FormEvent) {
    event.preventDefault();
    const exactNumber = orderNumber.trim();
    if (!exactNumber) {
      setLookupError('Enter an order number.');
      setBilling(null);
      return;
    }
    setBilling(null);
    setAllocations({});
    setActiveAction(null);
    setOrderNumber(exactNumber);
    await loadOrder(exactNumber);
  }

  function keyFor(operation: string, signature: string): string {
    const previous = idempotencyRef.current.get(operation);
    if (previous?.signature === signature) {
      return previous.key;
    }
    const key = newIdempotencyKey();
    idempotencyRef.current.set(operation, { signature, key });
    return key;
  }

  async function refreshAfterSuccess(message: string) {
    setSuccessMessage(message);
    if (billing) {
      await loadOrder(billing.order_number, true);
    }
  }

  async function handlePostPayment(event: FormEvent) {
    event.preventDefault();
    if (!billing || busyAction) {
      return;
    }
    clearFeedback();
    const availableTotal = toCents(billing.totals.balance_due);
    const maximumByItem = new Map<number, number>();
    for (const item of billing.items) {
      const itemBalance = toCents(item.balance_due);
      if (itemBalance !== null) {
        maximumByItem.set(item.id, itemBalance);
      }
    }
    const allocationResult = allocationPayload(billing.items, allocations, maximumByItem);
    if (typeof allocationResult === 'string') {
      setLookupError(allocationResult);
      return;
    }
    if (
      availableTotal !== null &&
      allocationResult.total > availableTotal
    ) {
      setLookupError('The total payment cannot exceed the order balance due.');
      return;
    }
    if (!reference.trim()) {
      setLookupError('Enter a payment reference.');
      return;
    }

    const basePayload = {
      method,
      reference: reference.trim(),
      allocations: allocationResult.allocations,
    };
    const signature = JSON.stringify([billing.order_number, basePayload]);
    const operation = `post:${billing.order_number}`;
    const payload: PaymentPostingPayload = {
      ...basePayload,
      idempotency_key: keyFor(operation, signature),
    };
    setBusyAction('post');
    try {
      await postPayment(billing.order_number, payload);
      idempotencyRef.current.delete(operation);
      setAllocations({});
      setReference('');
      await refreshAfterSuccess('Payment posted successfully.');
    } catch (error) {
      setLookupError(getErrorMessage(error));
      setServerErrors(getFieldErrors(error));
    } finally {
      setBusyAction(null);
    }
  }

  function beginHistoryAction(paymentId: number, action: HistoryAction) {
    setActiveAction({ paymentId, action });
    setActionMethod('cash');
    setActionReference('');
    setActionReason('');
    setActionAllocations({});
    setReversalConfirmed(false);
    clearFeedback();
  }

  async function handleHistoryAction(event: FormEvent) {
    event.preventDefault();
    if (!activeAction || !billing || busyAction) {
      return;
    }
    clearFeedback();
    if (!actionReason.trim()) {
      setLookupError('Enter a reason for this transaction.');
      return;
    }
    if (!actionReference.trim()) {
      setLookupError('Enter a reference for this transaction.');
      return;
    }
    if (activeAction.action === 'reverse' && !reversalConfirmed) {
      setLookupError('Confirm the full reversal before submitting.');
      return;
    }

    const { paymentId, action } = activeAction;
    const operation = `${action}:${paymentId}`;
    setBusyAction(operation);
    try {
      if (action === 'reverse') {
        await reversePayment(paymentId, {
          reason: actionReason.trim(),
          reference: actionReference.trim(),
        });
      } else {
        const allocationResult = allocationPayload(billing.items, actionAllocations);
        if (typeof allocationResult === 'string') {
          setLookupError(allocationResult);
          setBusyAction(null);
          return;
        }
        const basePayload = {
          method: actionMethod,
          reference: actionReference.trim(),
          reason: actionReason.trim(),
          allocations: allocationResult.allocations,
        };
        const signature = JSON.stringify([paymentId, action, basePayload]);
        const payload: PaymentAdjustmentPayload = {
          ...basePayload,
          idempotency_key: keyFor(operation, signature),
        };
        if (action === 'refund') {
          await refundPayment(paymentId, payload);
        } else {
          await adjustPayment(paymentId, payload);
        }
        idempotencyRef.current.delete(operation);
      }
      setActiveAction(null);
      await refreshAfterSuccess(
        `${action === 'reverse' ? 'Reversal' : action === 'refund' ? 'Refund' : 'Adjustment'} recorded successfully.`,
      );
    } catch (error) {
      setLookupError(getErrorMessage(error));
      setServerErrors(getFieldErrors(error));
      if (action === 'reverse' && getErrorStatus(error) === null) {
        setSuccessMessage(
          'The reversal result is unknown because the server could not be reached. Check payment history before trying again.',
        );
      }
    } finally {
      setBusyAction(null);
    }
  }

  async function handleReceipt(paymentId: number) {
    setBusyAction(`receipt:${paymentId}`);
    setReceipt(null);
    setReceiptError(null);
    try {
      setReceipt(await getPaymentReceipt(paymentId));
    } catch (error) {
      setReceiptError(getErrorMessage(error));
    } finally {
      setBusyAction(null);
    }
  }

  function renderAllocations(
    values: Record<number, string>,
    onChange: (itemId: number, value: string) => void,
    prefix: string,
    showBalance = true,
  ) {
    if (!billing) {
      return null;
    }
    return (
      <fieldset className="field-group">
        <legend>Allocate amounts to charge items</legend>
        {billing.items.map((item) => (
          <div className="field" key={item.id}>
            <label htmlFor={`${prefix}-item-${item.id}`}>
              {item.description_snapshot}
              {showBalance ? ` — balance due ${amountLabel(item.balance_due)}` : ''}
            </label>
            <input
              id={`${prefix}-item-${item.id}`}
              inputMode="decimal"
              autoComplete="off"
              value={values[item.id] ?? ''}
              onChange={(event) => onChange(item.id, event.target.value)}
              aria-describedby={`${prefix}-amount-hint`}
            />
          </div>
        ))}
        <p className="field__hint" id={`${prefix}-amount-hint`}>
          Leave an item blank if no amount applies. Use a positive amount with up to two decimal places.
        </p>
      </fieldset>
    );
  }

  return (
    <main className="page page--wide">
      <h1>Cashier</h1>
      <p className="page__intro">
        Look up an order by its exact order number to review charges and record payment transactions.
        Payment status does not control collection or result release.
      </p>

      <form className="field-row" onSubmit={handleLookup}>
        <div className="field catalog-search">
          <label htmlFor="cashier-order-number">Order number</label>
          <input
            id="cashier-order-number"
            name="order_number"
            autoComplete="off"
            required
            value={orderNumber}
            onChange={(event) => setOrderNumber(event.target.value)}
          />
        </div>
        <div className="button-row">
          <button className="btn btn--primary" type="submit" disabled={loading || busyAction !== null}>
            {loading ? 'Looking up…' : 'Look up order'}
          </button>
        </div>
      </form>

      {loading ? <p role="status">Loading billing details…</p> : null}
      {lookupError ? (
        <div className="alert alert--error" role="alert">
          {lookupError}
        </div>
      ) : null}
      {Object.keys(serverErrors).length > 0 ? (
        <div className="alert alert--error" role="alert">
          <h2>Server validation details</h2>
          <ul className="error-summary__list">
            {Object.entries(serverErrors).flatMap(([field, messages]) =>
              messages.map((message, index) => (
                <li key={`${field}-${index}`}>
                  {field}: {message}
                </li>
              )),
            )}
          </ul>
        </div>
      ) : null}
      {successMessage ? (
        <p className="alert status-badge--ok" role="status">
          {successMessage}
        </p>
      ) : null}

      {billing ? (
        <>
          <section aria-labelledby="billing-heading">
            <h2 id="billing-heading">Order {billing.order_number}</h2>
            <p>
              Order status: <strong>{billing.status}</strong>
            </p>
            <dl className="summary-grid summary-grid--compact">
              <div><dt>Charges</dt><dd>{amountLabel(billing.totals.charge_total)}</dd></div>
              <div><dt>Paid</dt><dd>{amountLabel(billing.totals.paid_total)}</dd></div>
              <div><dt>Balance due</dt><dd>{amountLabel(billing.totals.balance_due)}</dd></div>
            </dl>
            <div className="table-wrap">
              <table className="data-table">
                <caption>Charge items and balances</caption>
                <thead>
                  <tr>
                    <th scope="col">Charge item</th>
                    <th scope="col">Quantity</th>
                    <th scope="col">Charge</th>
                    <th scope="col">Paid</th>
                    <th scope="col">Balance due</th>
                  </tr>
                </thead>
                <tbody>
                  {billing.items.map((item) => (
                    <tr key={item.id}>
                      <th scope="row">{item.description_snapshot}</th>
                      <td>{item.quantity}</td>
                      <td>{amountLabel(item.line_total_snapshot)}</td>
                      <td>{amountLabel(item.paid_amount)}</td>
                      <td>{amountLabel(item.balance_due)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>

          <section aria-labelledby="post-payment-heading">
            <h2 id="post-payment-heading">Record a payment</h2>
            <form onSubmit={handlePostPayment}>
              {renderAllocations(allocations, (itemId, value) => {
                setAllocations((current) => ({ ...current, [itemId]: value }));
              }, 'payment')}
              <fieldset className="field-group">
                <legend>Payment details</legend>
                <div className="field">
                  <label htmlFor="payment-method">Payment method</label>
                  <select
                    id="payment-method"
                    value={method}
                    onChange={(event) => setMethod(event.target.value as PaymentMethod)}
                  >
                    <option value="cash">Cash</option>
                    <option value="card">Card</option>
                  </select>
                </div>
                <div className="field">
                  <label htmlFor="payment-reference">Reference</label>
                  <input
                    id="payment-reference"
                    required
                    value={reference}
                    onChange={(event) => setReference(event.target.value)}
                    aria-describedby="payment-reference-hint"
                  />
                  <p className="field__hint" id="payment-reference-hint">
                    Do not enter or store card PAN, CVV, or PIN.
                  </p>
                </div>
              </fieldset>
              <button className="btn btn--primary" type="submit" disabled={busyAction !== null}>
                {busyAction === 'post' ? 'Posting…' : 'Post payment'}
              </button>
            </form>
          </section>

          <section aria-labelledby="payment-history-heading">
            <h2 id="payment-history-heading">Payment history</h2>
            {billing.payments.length === 0 ? (
              <p className="muted">No payment transactions recorded for this order.</p>
            ) : (
              <div className="table-wrap">
                <table className="data-table">
                  <caption>Recorded payment transactions</caption>
                  <thead>
                    <tr>
                      <th scope="col">Transaction</th>
                      <th scope="col">Amount</th>
                      <th scope="col">Method</th>
                      <th scope="col">Reference</th>
                      <th scope="col">Status</th>
                      <th scope="col">Date</th>
                      <th scope="col">Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {billing.payments.map((payment) => (
                      <tr key={payment.id}>
                        <th scope="row">{paymentTitle(payment)}</th>
                        <td>{amountLabel(payment.amount)}</td>
                        <td>{payment.method ?? '—'}</td>
                        <td>{payment.reference ?? '—'}</td>
                        <td>{payment.status ?? '—'}</td>
                        <td>{formatDate(payment.paid_at ?? payment.created_at)}</td>
                        <td>
                          <div className="button-row">
                            <button
                              className="btn btn--secondary"
                              type="button"
                              disabled={busyAction !== null}
                              onClick={() => void handleReceipt(payment.id)}
                            >
                              {busyAction === `receipt:${payment.id}` ? 'Loading receipt…' : 'View receipt'}
                            </button>
                            {payment.transaction_type === 'payment' &&
                            payment.status === 'posted'
                              ? (['reverse', 'refund', 'adjustment'] as const).map((action) => (
                                  <button
                                    className="btn btn--secondary"
                                    type="button"
                                    key={action}
                                    disabled={busyAction !== null}
                                    onClick={() => beginHistoryAction(payment.id, action)}
                                  >
                                    {action === 'reverse'
                                      ? 'Reverse'
                                      : action === 'refund'
                                        ? 'Refund'
                                        : 'Adjust'}
                                  </button>
                                ))
                              : null}
                          </div>
                          {activeAction?.paymentId === payment.id ? (
                            <form className="field-group" onSubmit={handleHistoryAction}>
                              <h3>
                                {activeAction.action === 'reverse'
                                  ? 'Reverse payment'
                                  : activeAction.action === 'refund'
                                    ? 'Refund payment'
                                    : 'Adjust payment'}
                              </h3>
                              {activeAction.action !== 'reverse'
                                ? renderAllocations(actionAllocations, (itemId, value) => {
                                    setActionAllocations((current) => ({
                                      ...current,
                                      [itemId]: value,
                                    }));
                                  }, `history-${payment.id}`, false) : null}
                              {activeAction.action !== 'reverse' ? (
                                <div className="field">
                                  <label htmlFor={`history-method-${payment.id}`}>Method</label>
                                  <select
                                    id={`history-method-${payment.id}`}
                                    value={actionMethod}
                                    onChange={(event) => setActionMethod(event.target.value as PaymentMethod)}
                                  >
                                    <option value="cash">Cash</option>
                                    <option value="card">Card</option>
                                  </select>
                                </div>
                              ) : null}
                              <div className="field">
                                <label htmlFor={`history-reference-${payment.id}`}>Reference</label>
                                <input
                                  id={`history-reference-${payment.id}`}
                                  required
                                  value={actionReference}
                                  onChange={(event) => setActionReference(event.target.value)}
                                />
                                <p className="field__hint">
                                  Do not enter or store card PAN, CVV, or PIN.
                                </p>
                              </div>
                              {activeAction.action === 'reverse' ? (
                                <div className="field">
                                  <label className="checkbox-label">
                                    <input
                                      type="checkbox"
                                      checked={reversalConfirmed}
                                      onChange={(event) =>
                                        setReversalConfirmed(event.target.checked)
                                      }
                                    />
                                    Confirm full reversal of {paymentTitle(payment)} for{' '}
                                    {paymentAmount(payment)}. This reverses the entire transaction.
                                  </label>
                                </div>
                              ) : null}
                              <div className="field">
                                <label htmlFor={`history-reason-${payment.id}`}>Reason</label>
                                <textarea
                                  id={`history-reason-${payment.id}`}
                                  required
                                  rows={3}
                                  value={actionReason}
                                  onChange={(event) => setActionReason(event.target.value)}
                                  aria-describedby={`history-reason-hint-${payment.id}`}
                                />
                                <p
                                  className="field__hint"
                                  id={`history-reason-hint-${payment.id}`}
                                >
                                  Reasons are retained in audit history. Do not include patient identifiers or card data (PAN, CVV, or PIN).
                                </p>
                              </div>
                              <div className="button-row">
                                <button
                                  className="btn btn--primary"
                                  type="submit"
                                  disabled={
                                    busyAction !== null ||
                                    (activeAction.action === 'reverse' && !reversalConfirmed)
                                  }
                                >
                                  {busyAction === `${activeAction.action}:${payment.id}`
                                    ? 'Saving…'
                                    : `Confirm ${activeAction.action}`}
                                </button>
                                <button
                                  className="btn btn--secondary"
                                  type="button"
                                  disabled={busyAction !== null}
                                  onClick={() => setActiveAction(null)}
                                >
                                  Cancel
                                </button>
                              </div>
                            </form>
                          ) : null}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      ) : null}

      {receiptError ? (
        <div className="alert alert--error" role="alert">{receiptError}</div>
      ) : null}
      {receipt ? (
        <section className="alert" aria-labelledby="receipt-heading">
          <h2 id="receipt-heading">Payment receipt</h2>
          <dl className="summary-grid summary-grid--compact">
            {receiptDetails(receipt).map(([label, value]) => (
              <div key={label}><dt>{label}</dt><dd>{value}</dd></div>
            ))}
          </dl>
          {receipt.items && receipt.items.length > 0 ? (
            <ul>
              {receipt.items.map((item, index) => (
                <li key={`${item.description ?? 'item'}-${index}`}>
                  {item.description ?? 'Charge item'}
                  {item.quantity !== undefined ? ` · Qty ${item.quantity}` : ''}
                  {item.amount ? ` · ${item.amount}` : ''}
                </li>
              ))}
            </ul>
          ) : null}
          <button className="btn btn--secondary" type="button" onClick={() => window.print()}>
            Print receipt
          </button>
        </section>
      ) : null}
    </main>
  );
}
