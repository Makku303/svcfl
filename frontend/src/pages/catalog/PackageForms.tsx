import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getErrorMessage, getFieldErrors } from '../../api/errors';
import type {
  CatalogPackage,
  CreatePackagePayload,
  CreatePackageVersionPayload,
  Examination,
  PackageComponentPayload,
  UpdatePackagePayload,
} from '../../api/types';
import ComponentRows from './ComponentRows';
import { newComponentRow, type ComponentRow } from './component-rows';
import {
  fieldError,
  fromLocalInputValue,
  toLocalInputValue,
} from './catalog-utils';
import { ErrorSummary } from './catalog-shared';

function rowsToPayload(rows: ComponentRow[]): PackageComponentPayload[] {
  return rows
    .filter((row) => row.examinationId !== '')
    .map((row) => ({
      examination_id: Number(row.examinationId),
      quantity: row.quantity.trim() === '' ? 1 : Number(row.quantity),
    }));
}

interface PackageCreateFormProps {
  idPrefix: string;
  examinations: Examination[];
  onSubmit: (payload: CreatePackagePayload) => Promise<unknown>;
  onDone: () => void;
}

export function PackageCreateForm({
  idPrefix,
  examinations,
  onSubmit,
  onDone,
}: PackageCreateFormProps) {
  const queryClient = useQueryClient();
  const [code, setCode] = useState('');
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [unitPrice, setUnitPrice] = useState('');
  const [isActive, setIsActive] = useState(true);
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [effectiveTo, setEffectiveTo] = useState('');
  const [versionFrom, setVersionFrom] = useState('');
  const [versionTo, setVersionTo] = useState('');
  const [rows, setRows] = useState<ComponentRow[]>(() => [newComponentRow()]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: (payload: CreatePackagePayload) => onSubmit(payload),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['catalog-packages'] });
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
    mutation.mutate({
      code: code.trim(),
      name: name.trim(),
      description: description.trim() || null,
      unit_price: unitPrice.trim(),
      is_active: isActive,
      effective_from: fromLocalInputValue(effectiveFrom),
      effective_to: fromLocalInputValue(effectiveTo),
      version_effective_from: fromLocalInputValue(versionFrom),
      version_effective_to: fromLocalInputValue(versionTo),
      components: rowsToPayload(rows),
    });
  }

  const codeError = fieldError(errors, 'code');
  const nameError = fieldError(errors, 'name');
  const descriptionError = fieldError(errors, 'description');
  const priceError = fieldError(errors, 'unit_price');
  const fromError = fieldError(errors, 'effective_from');
  const toError = fieldError(errors, 'effective_to');
  const versionFromError = fieldError(errors, 'version_effective_from');
  const versionToError = fieldError(errors, 'version_effective_to');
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
          {codeError ? <p className="field__error" id={`${idPrefix}-code-error`}>{codeError}</p> : null}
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
          {nameError ? <p className="field__error" id={`${idPrefix}-name-error`}>{nameError}</p> : null}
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
          {priceError ? <p className="field__error" id={`${idPrefix}-price-error`}>{priceError}</p> : null}
        </div>
        <div className="field">
          <label className="checkbox-label">
            <input
              type="checkbox"
              checked={isActive}
              onChange={(e) => setIsActive(e.target.checked)}
              aria-describedby={isActiveError ? `${idPrefix}-active-error` : undefined}
            />{' '}
            Active (can be newly ordered when in window and priced)
          </label>
          {isActiveError ? (
            <p className="field__error" id={`${idPrefix}-active-error`}>{isActiveError}</p>
          ) : null}
        </div>
      </div>

      <fieldset className="field-group">
        <legend>Saleable window</legend>
        <div className="field-row">
          <div className="field">
            <label htmlFor={`${idPrefix}-from`}>Saleable from (optional)</label>
            <input
              id={`${idPrefix}-from`}
              type="datetime-local"
              value={effectiveFrom}
              onChange={(e) => setEffectiveFrom(e.target.value)}
              aria-describedby={fromError ? `${idPrefix}-from-error` : undefined}
            />
            {fromError ? <p className="field__error" id={`${idPrefix}-from-error`}>{fromError}</p> : null}
          </div>
          <div className="field">
            <label htmlFor={`${idPrefix}-to`}>Saleable to (optional)</label>
            <input
              id={`${idPrefix}-to`}
              type="datetime-local"
              value={effectiveTo}
              onChange={(e) => setEffectiveTo(e.target.value)}
              aria-describedby={toError ? `${idPrefix}-to-error` : undefined}
            />
            {toError ? <p className="field__error" id={`${idPrefix}-to-error`}>{toError}</p> : null}
          </div>
        </div>
      </fieldset>

      <fieldset className="field-group">
        <legend>First version window (optional)</legend>
        <p className="muted">
          The first composition version must sit inside the saleable window.
        </p>
        <div className="field-row">
          <div className="field">
            <label htmlFor={`${idPrefix}-vfrom`}>Version effective from</label>
            <input
              id={`${idPrefix}-vfrom`}
              type="datetime-local"
              value={versionFrom}
              onChange={(e) => setVersionFrom(e.target.value)}
              aria-describedby={versionFromError ? `${idPrefix}-vfrom-error` : undefined}
            />
            {versionFromError ? (
              <p className="field__error" id={`${idPrefix}-vfrom-error`}>{versionFromError}</p>
            ) : null}
          </div>
          <div className="field">
            <label htmlFor={`${idPrefix}-vto`}>Version effective to</label>
            <input
              id={`${idPrefix}-vto`}
              type="datetime-local"
              value={versionTo}
              onChange={(e) => setVersionTo(e.target.value)}
              aria-describedby={versionToError ? `${idPrefix}-vto-error` : undefined}
            />
            {versionToError ? (
              <p className="field__error" id={`${idPrefix}-vto-error`}>{versionToError}</p>
            ) : null}
          </div>
        </div>
      </fieldset>

      <ComponentRows
        idPrefix={idPrefix}
        rows={rows}
        examinations={examinations}
        onChange={setRows}
        errors={errors}
      />

      <div className="button-row">
        <button type="submit" className="btn btn--primary" disabled={mutation.isPending}>
          {mutation.isPending ? 'Creating…' : 'Create package'}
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

interface PackageEditFormProps {
  idPrefix: string;
  pkg: CatalogPackage;
  onSubmit: (payload: UpdatePackagePayload) => Promise<unknown>;
  onDone: () => void;
}

export function PackageEditForm({ idPrefix, pkg, onSubmit, onDone }: PackageEditFormProps) {
  const queryClient = useQueryClient();
  const [code, setCode] = useState(pkg.code);
  const [name, setName] = useState(pkg.name);
  const [description, setDescription] = useState(pkg.description ?? '');
  const [unitPrice, setUnitPrice] = useState('');
  const [isActive, setIsActive] = useState(pkg.is_active);
  const [effectiveFrom, setEffectiveFrom] = useState(toLocalInputValue(pkg.effective_from));
  const [effectiveTo, setEffectiveTo] = useState(toLocalInputValue(pkg.effective_to));
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: (payload: UpdatePackagePayload) => onSubmit(payload),
    onSuccess: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['catalog-packages'] }),
        queryClient.invalidateQueries({ queryKey: ['catalog-package', pkg.id] }),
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
    const payload: UpdatePackagePayload = {};
    if (code.trim() !== pkg.code) payload.code = code.trim();
    if (name.trim() !== pkg.name) payload.name = name.trim();
    if ((description.trim() || null) !== (pkg.description ?? null)) {
      payload.description = description.trim() || null;
    }
    if (unitPrice.trim() !== '') payload.unit_price = unitPrice.trim();
    if (isActive !== pkg.is_active) payload.is_active = isActive;
    const fromIso = fromLocalInputValue(effectiveFrom);
    const toIso = fromLocalInputValue(effectiveTo);
    if (fromIso !== (pkg.effective_from ?? null)) payload.effective_from = fromIso;
    if (toIso !== (pkg.effective_to ?? null)) payload.effective_to = toIso;
    mutation.mutate(payload);
  }

  const codeError = fieldError(errors, 'code');
  const nameError = fieldError(errors, 'name');
  const descriptionError = fieldError(errors, 'description');
  const priceError = fieldError(errors, 'unit_price');
  const fromError = fieldError(errors, 'effective_from');
  const toError = fieldError(errors, 'effective_to');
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
          {codeError ? <p className="field__error" id={`${idPrefix}-code-error`}>{codeError}</p> : null}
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
          {nameError ? <p className="field__error" id={`${idPrefix}-name-error`}>{nameError}</p> : null}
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
          <label htmlFor={`${idPrefix}-price`}>New unit price (optional)</label>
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
          {priceError ? <p className="field__error" id={`${idPrefix}-price-error`}>{priceError}</p> : null}
          <p className="field__hint">
            Leave blank to keep the current price. A price entered here is recorded
            as a new price effective now.
          </p>
        </div>
        <div className="field">
          <label className="checkbox-label">
            <input
              type="checkbox"
              checked={isActive}
              onChange={(e) => setIsActive(e.target.checked)}
              aria-describedby={isActiveError ? `${idPrefix}-active-error` : undefined}
            />{' '}
            Active
          </label>
          {isActiveError ? (
            <p className="field__error" id={`${idPrefix}-active-error`}>{isActiveError}</p>
          ) : null}
        </div>
      </div>
      <fieldset className="field-group">
        <legend>Saleable window</legend>
        <div className="field-row">
          <div className="field">
            <label htmlFor={`${idPrefix}-from`}>Saleable from</label>
            <input
              id={`${idPrefix}-from`}
              type="datetime-local"
              value={effectiveFrom}
              onChange={(e) => setEffectiveFrom(e.target.value)}
              aria-describedby={fromError ? `${idPrefix}-from-error` : undefined}
            />
            {fromError ? <p className="field__error" id={`${idPrefix}-from-error`}>{fromError}</p> : null}
          </div>
          <div className="field">
            <label htmlFor={`${idPrefix}-to`}>Saleable to</label>
            <input
              id={`${idPrefix}-to`}
              type="datetime-local"
              value={effectiveTo}
              onChange={(e) => setEffectiveTo(e.target.value)}
              aria-describedby={toError ? `${idPrefix}-to-error` : undefined}
            />
            {toError ? <p className="field__error" id={`${idPrefix}-to-error`}>{toError}</p> : null}
          </div>
        </div>
      </fieldset>
      <div className="button-row">
        <button type="submit" className="btn btn--primary" disabled={mutation.isPending}>
          {mutation.isPending ? 'Saving…' : 'Save changes'}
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

interface PackageVersionFormProps {
  idPrefix: string;
  packageId: number;
  examinations: Examination[];
  onSubmit: (payload: CreatePackageVersionPayload) => Promise<unknown>;
  onDone: () => void;
}

export function PackageVersionForm({
  idPrefix,
  packageId,
  examinations,
  onSubmit,
  onDone,
}: PackageVersionFormProps) {
  const queryClient = useQueryClient();
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [effectiveTo, setEffectiveTo] = useState('');
  const [rows, setRows] = useState<ComponentRow[]>(() => [newComponentRow()]);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: (payload: CreatePackageVersionPayload) => onSubmit(payload),
    onSuccess: async () => {
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['catalog-packages'] }),
        queryClient.invalidateQueries({ queryKey: ['catalog-package', packageId] }),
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
    mutation.mutate({
      effective_from: fromLocalInputValue(effectiveFrom),
      effective_to: fromLocalInputValue(effectiveTo),
      components: rowsToPayload(rows),
    });
  }

  const fromError = fieldError(errors, 'effective_from');
  const toError = fieldError(errors, 'effective_to');

  return (
    <form onSubmit={handleSubmit} noValidate>
      <p className="muted">
        Creating a new version preserves prior versions. Composition changes
        affect future orders only; historical orders keep the version they
        resolved at order time.
      </p>
      <ErrorSummary
        id={`${idPrefix}-error-summary`}
        message={errorMessage}
        fieldErrors={errors}
      />
      <div className="field-row">
        <div className="field">
          <label htmlFor={`${idPrefix}-vfrom`}>Version effective from (optional)</label>
          <input
            id={`${idPrefix}-vfrom`}
            type="datetime-local"
            value={effectiveFrom}
            onChange={(e) => setEffectiveFrom(e.target.value)}
            aria-describedby={fromError ? `${idPrefix}-vfrom-error` : undefined}
          />
          {fromError ? <p className="field__error" id={`${idPrefix}-vfrom-error`}>{fromError}</p> : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-vto`}>Version effective to (optional)</label>
          <input
            id={`${idPrefix}-vto`}
            type="datetime-local"
            value={effectiveTo}
            onChange={(e) => setEffectiveTo(e.target.value)}
            aria-describedby={toError ? `${idPrefix}-vto-error` : undefined}
          />
          {toError ? <p className="field__error" id={`${idPrefix}-vto-error`}>{toError}</p> : null}
        </div>
      </div>
      <ComponentRows
        idPrefix={idPrefix}
        rows={rows}
        examinations={examinations}
        onChange={setRows}
        errors={errors}
      />
      <div className="button-row">
        <button type="submit" className="btn btn--primary" disabled={mutation.isPending}>
          {mutation.isPending ? 'Creating…' : 'Create new version'}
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
