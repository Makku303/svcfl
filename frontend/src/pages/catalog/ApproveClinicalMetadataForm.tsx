import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { getErrorMessage, getFieldErrors } from '../../api/errors';
import type {
  ApproveClinicalMetadataPayload,
  Examination,
  GatedClinicalField,
} from '../../api/types';
import {
  emptyApprovalValues,
  fieldError,
  fromLocalInputValue,
  type ApprovalFieldValues,
} from './catalog-utils';
import { ErrorSummary } from './catalog-shared';
import ClinicalMetadataApprovalFields from './ClinicalMetadataApprovalFields';

interface ApproveClinicalMetadataFormProps {
  examination: Examination;
  onSubmit: (payload: ApproveClinicalMetadataPayload) => Promise<unknown>;
}

/**
 * Approve-in-place form (C2-T3 "grandfather but review"): records
 * an approval for the examination's current value of one gated
 * field without changing the value. Requires the
 * enable_clinical_metadata permission (enforced server-side).
 */
const FIELD_LABELS: Record<GatedClinicalField, string> = {
  specimen_type: 'Specimen type',
  preparation_instructions: 'Preparation instructions',
  reference_range: 'Reference range',
  critical_threshold: 'Critical threshold',
};

export default function ApproveClinicalMetadataForm({
  examination,
  onSubmit,
}: ApproveClinicalMetadataFormProps) {
  const queryClient = useQueryClient();
  const approvableFields = (
    Object.keys(FIELD_LABELS) as GatedClinicalField[]
  ).filter(
    (candidate) =>
      examination[candidate] !== null &&
      examination[candidate] !== '' &&
      examination.clinical_metadata_status[candidate] !== 'approved',
  );
  const [field, setField] = useState<GatedClinicalField>(
    approvableFields[0] ?? 'specimen_type',
  );
  const [values, setValues] = useState<ApprovalFieldValues>(emptyApprovalValues);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  const mutation = useMutation({
    mutationFn: (payload: ApproveClinicalMetadataPayload) => onSubmit(payload),
    onSuccess: async () => {
      setSuccessMessage(
        `Approval recorded for ${field.replaceAll('_', ' ')} on ${examination.code}.`,
      );
      setErrors({});
      setErrorMessage(null);
      setValues(emptyApprovalValues);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['catalog-examinations'] }),
        queryClient.invalidateQueries({
          queryKey: ['catalog-examination', examination.id],
        }),
      ]);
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
      field,
      source: values.source.trim(),
      approver_role_label: values.approverRoleLabel.trim(),
      effective_from: fromLocalInputValue(values.effectiveFrom),
      effective_to: fromLocalInputValue(values.effectiveTo),
    });
  }

  const fieldErrorMessage = fieldError(errors, 'field');

  if (approvableFields.length === 0) {
    return (
      <div>
        <h4>Approve current clinical metadata value</h4>
        <p className="muted">
          No stored clinical metadata value is awaiting approval on this
          examination.
        </p>
      </div>
    );
  }

  return (
    <form onSubmit={handleSubmit} noValidate>
      <h4>Approve current clinical metadata value</h4>
      <p className="muted">
        Records an approval for the value already stored on this examination
        (grandfathered values pending review). The value itself is not
        changed.
      </p>
      <p>
        Current value for {FIELD_LABELS[field]}:{' '}
        <strong>{examination[field]}</strong> (
        {examination.clinical_metadata_status[field]})
      </p>
      <ErrorSummary
        id={`approve-${examination.id}-error-summary`}
        message={errorMessage}
        fieldErrors={errors}
      />
      {successMessage ? (
        <div className="alert alert--success" role="status">
          {successMessage}
        </div>
      ) : null}
      <div className="field">
        <label htmlFor={`approve-${examination.id}-field`}>Field to approve</label>
        <select
          id={`approve-${examination.id}-field`}
          value={field}
          onChange={(e) => setField(e.target.value as GatedClinicalField)}
          aria-describedby={fieldErrorMessage ? `approve-${examination.id}-field-error` : undefined}
        >
          {approvableFields.map((candidate) => (
            <option key={candidate} value={candidate}>
              {FIELD_LABELS[candidate]} —{' '}
              {examination.clinical_metadata_status[candidate]}
            </option>
          ))}
        </select>
        {fieldErrorMessage ? (
          <p className="field__error" id={`approve-${examination.id}-field-error`}>
            {fieldErrorMessage}
          </p>
        ) : null}
      </div>
      <ClinicalMetadataApprovalFields
        idPrefix={`approve-${examination.id}`}
        field={field}
        values={values}
        onChange={setValues}
        errors={errors}
        errorKeyPrefix="clinical_metadata_approval"
      />
      <button type="submit" className="btn btn--primary" disabled={mutation.isPending}>
        {mutation.isPending ? 'Recording…' : 'Record approval'}
      </button>
    </form>
  );
}
