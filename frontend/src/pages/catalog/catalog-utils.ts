import type { CatalogPackage, Examination } from '../../api/types';

export function formatDateTime(value: string | null | undefined): string {
  if (!value) {
    return '—';
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

export function formatPrice(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') {
    return '—';
  }
  const num = Number(value);
  return Number.isNaN(num) ? value : num.toFixed(2);
}

/**
 * Price to present as "current" in lists/details. The API's
 * price_at_now falls back to the unit_price cache when no price
 * record covers now (e.g. future-only or expired prices), which
 * can look valid while is_orderable_now is false (QA finding,
 * C2-T2). When the entry is not orderable because no price is in
 * effect, show the cache value explicitly labeled as not in
 * effect instead of presenting it as the current price.
 */
export function currentPriceDisplay(
  entry: Examination | CatalogPackage,
): string {
  if (entry.is_orderable_now) {
    return formatPrice(entry.price_at_now);
  }
  if (!entry.is_active) {
    return formatPrice(entry.price_at_now);
  }
  if (entry.price_records && entry.price_records.length > 0) {
    return `${formatPrice(entry.unit_price)} (no price in effect)`;
  }
  return formatPrice(entry.price_at_now);
}

/** Convert an ISO timestamp to a datetime-local input value (local time). */
export function toLocalInputValue(value: string | null | undefined): string {
  if (!value) {
    return '';
  }
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** Convert a datetime-local input value to ISO, or null when empty. */
export function fromLocalInputValue(value: string): string | null {
  if (!value) {
    return null;
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

export function examinationOrderableReason(exam: Examination): string {
  if (exam.is_orderable_now) {
    return 'Orderable';
  }
  if (!exam.is_active) {
    return 'Inactive — cannot be newly ordered';
  }
  return 'No current price in effect — cannot be newly ordered';
}

export function packageOrderableReason(pkg: CatalogPackage): string {
  if (pkg.is_orderable_now) {
    return 'Orderable';
  }
  if (!pkg.is_active) {
    return 'Inactive — cannot be newly ordered';
  }
  const now = Date.now();
  if (pkg.effective_from && new Date(pkg.effective_from).getTime() > now) {
    return 'Not yet effective — cannot be newly ordered';
  }
  if (pkg.effective_to && new Date(pkg.effective_to).getTime() <= now) {
    return 'Expired — cannot be newly ordered';
  }
  if (pkg.price_at_now === null || pkg.price_at_now === undefined) {
    return 'No current price in effect — cannot be newly ordered';
  }
  // Active, in window, priced — but no covering version/components.
  return 'No current version in effect — cannot be newly ordered';
}

export function fieldError(
  errors: Record<string, string[]>,
  key: string,
): string | undefined {
  return errors[key]?.[0];
}

/** Approval detail input values for one gated clinical field (C2-T3). */
export interface ApprovalFieldValues {
  source: string;
  approverRoleLabel: string;
  effectiveFrom: string;
  effectiveTo: string;
}

export const emptyApprovalValues: ApprovalFieldValues = {
  source: '',
  approverRoleLabel: '',
  effectiveFrom: '',
  effectiveTo: '',
};
