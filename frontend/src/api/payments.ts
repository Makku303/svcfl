import { api } from './client';
import type {
  BillingOrder,
  PaymentAdjustmentPayload,
  PaymentPostingPayload,
  PaymentReceipt,
  PaymentReversalPayload,
} from './types';

interface BillingOrderResponse {
  billing: BillingOrder;
}

interface ReceiptResponse {
  receipt: PaymentReceipt;
}

export async function getBillingOrder(orderNumber: string): Promise<BillingOrder> {
  const { data } = await api.get<BillingOrderResponse>('/billing/orders', {
    params: { order_number: orderNumber },
  });
  return data.billing;
}

export async function postPayment(
  orderNumber: string,
  payload: PaymentPostingPayload,
): Promise<void> {
  await api.post(`/orders/${encodeURIComponent(orderNumber)}/payments`, payload);
}

export async function reversePayment(
  paymentId: number,
  payload: PaymentReversalPayload,
): Promise<void> {
  await api.post(`/payments/${paymentId}/reverse`, payload);
}

export async function refundPayment(
  paymentId: number,
  payload: PaymentAdjustmentPayload,
): Promise<void> {
  await api.post(`/payments/${paymentId}/refund`, payload);
}

export async function adjustPayment(
  paymentId: number,
  payload: PaymentAdjustmentPayload,
): Promise<void> {
  await api.post(`/payments/${paymentId}/adjustment`, payload);
}

export async function getPaymentReceipt(paymentId: number): Promise<PaymentReceipt> {
  const { data } = await api.get<ReceiptResponse>(`/payments/${paymentId}/receipt`);
  return data.receipt;
}
