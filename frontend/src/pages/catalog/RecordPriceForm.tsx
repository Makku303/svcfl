import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getErrorMessage, getFieldErrors } from '../../api/errors';
import type { RecordPricePayload } from '../../api/types';
import { fieldError, fromLocalInputValue } from './catalog-utils';
import { ErrorSummary } from './catalog-shared';

interface RecordPriceFormProps {
  idPrefix: string;
  heading: string;
  onSubmit: (payload: RecordPricePayload) => Promise<unknown>;
  invalidateKeys: (string | number)[][];
  onSuccessMessage: string;
}

export default function RecordPriceForm({
  idPrefix,
  heading,
  onSubmit,
  invalidateKeys,
  onSuccessMessage,
}: RecordPriceFormProps) {
  const queryClient = useQueryClient();
  const [unitPrice, setUnitPrice] = useState('');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [effectiveTo, setEffectiveTo] = useState('');
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: (payload: RecordPricePayload) => onSubmit(payload),
    onSuccess: async () => {
      setSuccessMessage(onSuccessMessage);
      setErrors({});
      setErrorMessage(null);
      setUnitPrice('');
      setEffectiveFrom('');
      setEffectiveTo('');
      await Promise.all(
        invalidateKeys.map((key) => queryClient.invalidateQueries({ queryKey: key })),
      );
    },
    onError: (err) => {
      setErrors(getFieldErrors(err));
      setErrorMessage(getErrorMessage(err));
      setSuccessMessage(null);
    },
  });

  function handleSubmit(event: FormEvent) {
    event.preventDefault();
    if (mutation.isPending) {
      return;
    }
    setErrorMessage(null);
    setErrors({});
    setSuccessMessage(null);
    mutation.mutate({
      unit_price: unitPrice.trim(),
      effective_from: fromLocalInputValue(effectiveFrom),
      effective_to: fromLocalInputValue(effectiveTo),
    });
  }

  const priceError = fieldError(errors, 'unit_price');
  const fromError = fieldError(errors, 'effective_from');
  const toError = fieldError(errors, 'effective_to');

  return (
    <form onSubmit={handleSubmit} noValidate>
      <h4>{heading}</h4>
      <ErrorSummary
        id={`${idPrefix}-price-error-summary`}
        message={errorMessage}
        fieldErrors={errors}
      />
      {successMessage ? (
        <div className="alert alert--success" role="status">
          {successMessage}
        </div>
      ) : null}
      <div className="field-row">
        <div className="field">
          <label htmlFor={`${idPrefix}-price`}>Unit price</label>
          <input
            id={`${idPrefix}-price`}
            type="number"
            min="0"
            step="0.01"
            inputMode="decimal"
            value={unitPrice}
            onChange={(e) => setUnitPrice(e.target.value)}
            aria-describedby={priceError ? `${idPrefix}-price-error` : undefined}
          />
          {priceError ? (
            <p className="field__error" id={`${idPrefix}-price-error`}>
              {priceError}
            </p>
          ) : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-price-from`}>Effective from (optional)</label>
          <input
            id={`${idPrefix}-price-from`}
            type="datetime-local"
            value={effectiveFrom}
            onChange={(e) => setEffectiveFrom(e.target.value)}
            aria-describedby={fromError ? `${idPrefix}-price-from-error` : undefined}
          />
          {fromError ? (
            <p className="field__error" id={`${idPrefix}-price-from-error`}>
              {fromError}
            </p>
          ) : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-price-to`}>Effective to (optional)</label>
          <input
            id={`${idPrefix}-price-to`}
            type="datetime-local"
            value={effectiveTo}
            onChange={(e) => setEffectiveTo(e.target.value)}
            aria-describedby={toError ? `${idPrefix}-price-to-error` : undefined}
          />
          {toError ? (
            <p className="field__error" id={`${idPrefix}-price-to-error`}>
              {toError}
            </p>
          ) : null}
        </div>
      </div>
      <button type="submit" className="btn btn--primary" disabled={mutation.isPending}>
        {mutation.isPending ? 'Recording…' : 'Record price'}
      </button>
    </form>
  );
}
