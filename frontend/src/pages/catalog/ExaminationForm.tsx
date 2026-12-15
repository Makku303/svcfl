import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getErrorMessage, getFieldErrors } from '../../api/errors';
import type {
  ClinicalMetadataApprovalDetails,
  CreateExaminationPayload,
  Examination,
  GatedClinicalField,
  UpdateExaminationPayload,
} from '../../api/types';
import {
  emptyApprovalValues,
  fieldError,
  fromLocalInputValue,
  type ApprovalFieldValues,
} from './catalog-utils';
import { ErrorSummary } from './catalog-shared';
import ClinicalMetadataApprovalFields from './ClinicalMetadataApprovalFields';

interface ExaminationFormProps {
  idPrefix: string;
  examination?: Examination;
  canEnableClinicalMetadata: boolean;
  onSubmit: (
    payload: CreateExaminationPayload | UpdateExaminationPayload,
  ) => Promise<unknown>;
  onDone: () => void;
}

const GATED_FIELDS: GatedClinicalField[] = [
  'specimen_type',
  'preparation_instructions',
  'reference_range',
  'critical_threshold',
];

function approvalDetails(
  values: ApprovalFieldValues,
): ClinicalMetadataApprovalDetails {
  return {
    source: values.source.trim(),
    approver_role_label: values.approverRoleLabel.trim(),
    effective_from: fromLocalInputValue(values.effectiveFrom),
    effective_to: fromLocalInputValue(values.effectiveTo),
  };
}

export default function ExaminationForm({
  idPrefix,
  examination,
  canEnableClinicalMetadata,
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
  const [referenceRange, setReferenceRange] = useState(
    examination?.reference_range ?? '',
  );
  const [criticalThreshold, setCriticalThreshold] = useState(
    examination?.critical_threshold ?? '',
  );
  const [unitPrice, setUnitPrice] = useState('');
  const [unit, setUnit] = useState(examination?.unit ?? '');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [isActive, setIsActive] = useState(examination?.is_active ?? true);
  const [approvals, setApprovals] = useState<
    Record<GatedClinicalField, ApprovalFieldValues>
  >({
    specimen_type: emptyApprovalValues,
    preparation_instructions: emptyApprovalValues,
    reference_range: emptyApprovalValues,
    critical_threshold: emptyApprovalValues,
  });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const gatedValues: Record<GatedClinicalField, string> = {
    specimen_type: specimenType,
    preparation_instructions: preparation,
    reference_range: referenceRange,
    critical_threshold: criticalThreshold,
  };

  // A gated field needs approval details when its value is new or
  // changed (non-empty and different from the stored value).
  // Clearing a field or leaving it unchanged needs no approval.
  const needsApproval = (field: GatedClinicalField): boolean => {
    const next = gatedValues[field].trim() || null;
    if (next === null) {
      return false;
    }
    const current = examination?.[field] ?? null;
    return next !== current;
  };

  const changedGatedFields = GATED_FIELDS.filter(needsApproval);

  // Stored gated values that are not yet approved (grandfathered
  // pending_review / expired approvals) — surfaced so staff see the
  // current approval state before editing.
  const unapprovedStoredFields = examination
    ? GATED_FIELDS.filter(
        (field) =>
          (examination[field] ?? null) !== null &&
          examination.clinical_metadata_status[field] !== 'approved',
      )
    : [];

  function approvalPayload(): Partial<
    Record<GatedClinicalField, ClinicalMetadataApprovalDetails>
  > {
    const payload: Partial<
      Record<GatedClinicalField, ClinicalMetadataApprovalDetails>
    > = {};
    for (const field of changedGatedFields) {
      payload[field] = approvalDetails(approvals[field]);
    }
    return payload;
  }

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
        reference_range: referenceRange.trim() || null,
        critical_threshold: criticalThreshold.trim() || null,
        unit_price: unitPrice.trim(),
        unit: unit.trim() || null,
        is_active: isActive,
        effective_from: fromLocalInputValue(effectiveFrom),
        clinical_metadata_approvals: approvalPayload(),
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
    if ((referenceRange.trim() || null) !== (examination?.reference_range ?? null)) {
      payload.reference_range = referenceRange.trim() || null;
    }
    if ((criticalThreshold.trim() || null) !== (examination?.critical_threshold ?? null)) {
      payload.critical_threshold = criticalThreshold.trim() || null;
    }
    if (unitPrice.trim() !== '') payload.unit_price = unitPrice.trim();
    if ((unit.trim() || null) !== (examination?.unit ?? null)) {
      payload.unit = unit.trim() || null;
    }
    if (isActive !== (examination?.is_active ?? true)) payload.is_active = isActive;
    if (changedGatedFields.length > 0) {
      payload.clinical_metadata_approvals = approvalPayload();
    }
    mutation.mutate(payload);
  }

  const codeError = fieldError(errors, 'code');
  const nameError = fieldError(errors, 'name');
  const descriptionError = fieldError(errors, 'description');
  const specimenError = fieldError(errors, 'specimen_type');
  const preparationError = fieldError(errors, 'preparation_instructions');
  const referenceRangeError = fieldError(errors, 'reference_range');
  const criticalThresholdError = fieldError(errors, 'critical_threshold');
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
          <label htmlFor={`${idPrefix}-reference-range`}>Reference range</label>
          <textarea
            id={`${idPrefix}-reference-range`}
            rows={2}
            value={referenceRange}
            onChange={(e) => setReferenceRange(e.target.value)}
            aria-describedby={referenceRangeError ? `${idPrefix}-reference-range-error` : undefined}
          />
          {referenceRangeError ? (
            <p className="field__error" id={`${idPrefix}-reference-range-error`}>{referenceRangeError}</p>
          ) : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-critical-threshold`}>Critical threshold</label>
          <input
            id={`${idPrefix}-critical-threshold`}
            type="text"
            value={criticalThreshold}
            onChange={(e) => setCriticalThreshold(e.target.value)}
            aria-describedby={criticalThresholdError ? `${idPrefix}-critical-threshold-error` : undefined}
          />
          {criticalThresholdError ? (
            <p className="field__error" id={`${idPrefix}-critical-threshold-error`}>{criticalThresholdError}</p>
          ) : null}
        </div>
      </div>
      {unapprovedStoredFields.length > 0 ? (
        <div className="alert" role="note">
          <p>
            Not yet approved: {unapprovedStoredFields.join(', ')} (
            {unapprovedStoredFields
              .map((field) => examination?.clinical_metadata_status[field])
              .join(', ')}
            ). These stored values remain readable but are not treated as
            approved until an approval is recorded.
          </p>
        </div>
      ) : null}
      {changedGatedFields.length > 0 ? (
        <div className="alert" role="note">
          <p>
            Clinical metadata approval required (C2-T3, A1-D07): entering or
            changing specimen type, preparation instructions, reference
            range, or critical threshold requires the
            enable_clinical_metadata permission and an approval record
            (source, approver role, effective dates) for each changed field.
            {!canEnableClinicalMetadata
              ? ' Your account does not hold enable_clinical_metadata, so the server will reject these changes.'
              : ''}
          </p>
          {changedGatedFields.map((field) => (
            <ClinicalMetadataApprovalFields
              key={field}
              idPrefix={`${idPrefix}-approval-${field}`}
              field={field}
              values={approvals[field]}
              onChange={(values) =>
                setApprovals((prev) => ({ ...prev, [field]: values }))
              }
              errors={errors}
              errorKeyPrefix={`clinical_metadata_approvals.${field}`}
            />
          ))}
        </div>
      ) : null}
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
