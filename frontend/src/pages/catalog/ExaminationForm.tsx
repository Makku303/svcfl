import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getErrorMessage, getFieldErrors } from '../../api/errors';
import type {
  CreateExaminationPayload,
  Examination,
  UpdateExaminationPayload,
} from '../../api/types';
import { fieldError, fromLocalInputValue } from './catalog-utils';
import { ErrorSummary } from './catalog-shared';

interface ExaminationFormProps {
  idPrefix: string;
  examination?: Examination;
  onSubmit: (
    payload: CreateExaminationPayload | UpdateExaminationPayload,
  ) => Promise<unknown>;
  onDone: () => void;
}

export default function ExaminationForm({
  idPrefix,
  examination,
  onSubmit,
  onDone,
}: ExaminationFormProps) {
  const queryClient = useQueryClient();
  const isEdit = Boolean(examination);

  const [code, setCode] = useState(examination?.code ?? '');
  const [name, setName] = useState(examination?.name ?? '');
  const [description, setDescription] = useState(examination?.description ?? '');
  const [specimenType, setSpecimenType] = useState(examination?.specimen_type ?? '');
  const [preparation, setPreparation] = useState(
    examination?.preparation_instructions ?? '',
  );
  const [unitPrice, setUnitPrice] = useState('');
  const [unit, setUnit] = useState(examination?.unit ?? '');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [isActive, setIsActive] = useState(examination?.is_active ?? true);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: (payload: CreateExaminationPayload | UpdateExaminationPayload) =>
      onSubmit(payload),
    onSuccess: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['catalog-examinations'] }),
        ...(examination
          ? [queryClient.invalidateQueries({ queryKey: ['catalog-examination', examination.id] })]
          : []),
      ]);
      onDone();
    },
    onError: (err) => {
      setErrors(getFieldErrors(err));
      setErrorMessage(getErrorMessage(err));
    },
  });

  function handleSubmit(event: FormEvent) {
    event.preventDefault();
    if (mutation.isPending) {
      return;
    }
    setErrorMessage(null);
    setErrors({});

    if (!isEdit) {
      const payload: CreateExaminationPayload = {
        code: code.trim(),
        name: name.trim(),
        description: description.trim() || null,
        specimen_type: specimenType.trim() || null,
        preparation_instructions: preparation.trim() || null,
        unit_price: unitPrice.trim(),
        unit: unit.trim() || null,
        is_active: isActive,
        effective_from: fromLocalInputValue(effectiveFrom),
      };
      mutation.mutate(payload);
      return;
    }

    const payload: UpdateExaminationPayload = {};
    if (code.trim() !== (examination?.code ?? '')) payload.code = code.trim();
    if (name.trim() !== (examination?.name ?? '')) payload.name = name.trim();
    if ((description.trim() || null) !== (examination?.description ?? null)) {
      payload.description = description.trim() || null;
    }
    if ((specimenType.trim() || null) !== (examination?.specimen_type ?? null)) {
      payload.specimen_type = specimenType.trim() || null;
    }
    if ((preparation.trim() || null) !== (examination?.preparation_instructions ?? null)) {
      payload.preparation_instructions = preparation.trim() || null;
    }
    if (unitPrice.trim() !== '') payload.unit_price = unitPrice.trim();
    if ((unit.trim() || null) !== (examination?.unit ?? null)) {
      payload.unit = unit.trim() || null;
    }
    if (isActive !== (examination?.is_active ?? true)) payload.is_active = isActive;
    mutation.mutate(payload);
  }

  const codeError = fieldError(errors, 'code');
  const nameError = fieldError(errors, 'name');
  const descriptionError = fieldError(errors, 'description');
  const specimenError = fieldError(errors, 'specimen_type');
  const preparationError = fieldError(errors, 'preparation_instructions');
  const priceError = fieldError(errors, 'unit_price');
  const unitError = fieldError(errors, 'unit');
  const effectiveFromError = fieldError(errors, 'effective_from');
  const isActiveError = fieldError(errors, 'is_active');

  return (
    <form onSubmit={handleSubmit} noValidate>
      <ErrorSummary
        id={`${idPrefix}-error-summary`}
        message={errorMessage}
        fieldErrors={errors}
      />
      <div className="field-row">
        <div className="field">
          <label htmlFor={`${idPrefix}-code`}>Code</label>
          <input
            id={`${idPrefix}-code`}
            type="text"
            value={code}
            onChange={(e) => setCode(e.target.value)}
            aria-describedby={codeError ? `${idPrefix}-code-error` : undefined}
          />
          {codeError ? (
            <p className="field__error" id={`${idPrefix}-code-error`}>{codeError}</p>
          ) : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-name`}>Name</label>
          <input
            id={`${idPrefix}-name`}
            type="text"
            value={name}
            onChange={(e) => setName(e.target.value)}
            aria-describedby={nameError ? `${idPrefix}-name-error` : undefined}
          />
          {nameError ? (
            <p className="field__error" id={`${idPrefix}-name-error`}>{nameError}</p>
          ) : null}
        </div>
      </div>
      <div className="field">
        <label htmlFor={`${idPrefix}-description`}>Description</label>
        <textarea
          id={`${idPrefix}-description`}
          rows={2}
          value={description}
          onChange={(e) => setDescription(e.target.value)}
          aria-describedby={descriptionError ? `${idPrefix}-description-error` : undefined}
        />
        {descriptionError ? (
          <p className="field__error" id={`${idPrefix}-description-error`}>{descriptionError}</p>
        ) : null}
      </div>
      <div className="field-row">
        <div className="field">
          <label htmlFor={`${idPrefix}-specimen`}>Specimen type</label>
          <input
            id={`${idPrefix}-specimen`}
            type="text"
            value={specimenType}
            onChange={(e) => setSpecimenType(e.target.value)}
            aria-describedby={specimenError ? `${idPrefix}-specimen-error` : undefined}
          />
          {specimenError ? (
            <p className="field__error" id={`${idPrefix}-specimen-error`}>{specimenError}</p>
          ) : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-unit`}>Unit</label>
          <input
            id={`${idPrefix}-unit`}
            type="text"
            value={unit}
            onChange={(e) => setUnit(e.target.value)}
            aria-describedby={unitError ? `${idPrefix}-unit-error` : undefined}
          />
          {unitError ? (
            <p className="field__error" id={`${idPrefix}-unit-error`}>{unitError}</p>
          ) : null}
        </div>
      </div>
      <div className="field">
        <label htmlFor={`${idPrefix}-preparation`}>Preparation instructions</label>
        <textarea
          id={`${idPrefix}-preparation`}
          rows={3}
          value={preparation}
          onChange={(e) => setPreparation(e.target.value)}
          aria-describedby={preparationError ? `${idPrefix}-preparation-error` : undefined}
        />
        {preparationError ? (
          <p className="field__error" id={`${idPrefix}-preparation-error`}>{preparationError}</p>
        ) : null}
      </div>
      <div className="field-row">
        <div className="field">
          <label htmlFor={`${idPrefix}-price`}>
            {isEdit ? 'New unit price (optional)' : 'Unit price'}
          </label>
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
            <p className="field__error" id={`${idPrefix}-price-error`}>{priceError}</p>
          ) : null}
          {isEdit ? (
            <p className="field__hint">
              Leave blank to keep the current price. A price entered here is recorded
              as a new price effective now.
            </p>
          ) : null}
        </div>
        {!isEdit ? (
          <div className="field">
            <label htmlFor={`${idPrefix}-effective-from`}>Effective from (optional)</label>
            <input
              id={`${idPrefix}-effective-from`}
              type="datetime-local"
              value={effectiveFrom}
              onChange={(e) => setEffectiveFrom(e.target.value)}
              aria-describedby={effectiveFromError ? `${idPrefix}-effective-from-error` : undefined}
            />
            {effectiveFromError ? (
              <p className="field__error" id={`${idPrefix}-effective-from-error`}>{effectiveFromError}</p>
            ) : null}
          </div>
        ) : null}
      </div>
      <div className="field">
        <label className="checkbox-label">
          <input
            type="checkbox"
            checked={isActive}
            onChange={(e) => setIsActive(e.target.checked)}
            aria-describedby={isActiveError ? `${idPrefix}-active-error` : undefined}
          />{' '}
          Active (can be newly ordered when priced)
        </label>
        {isActiveError ? (
          <p className="field__error" id={`${idPrefix}-active-error`}>{isActiveError}</p>
        ) : null}
      </div>
      <div className="button-row">
        <button type="submit" className="btn btn--primary" disabled={mutation.isPending}>
          {mutation.isPending
            ? 'Saving…'
            : isEdit
              ? 'Save changes'
              : 'Create examination'}
        </button>
        <button
          type="button"
          className="btn btn--secondary"
          onClick={onDone}
          disabled={mutation.isPending}
        >
          Cancel
        </button>
      </div>
    </form>
  );
}
