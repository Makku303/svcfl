import type { GatedClinicalField } from '../../api/types';
import { fieldError, type ApprovalFieldValues } from './catalog-utils';

interface ClinicalMetadataApprovalFieldsProps {
  idPrefix: string;
  field: GatedClinicalField;
  values: ApprovalFieldValues;
  onChange: (values: ApprovalFieldValues) => void;
  errors: Record<string, string[]>;
  /** Validation key prefix: nested payload key or standalone approve key. */
  errorKeyPrefix: string;
}

/**
 * Approval detail inputs for one gated clinical metadata field
 * (C2-T3, A1-D07). Entering or changing a gated value requires
 * these details plus the enable_clinical_metadata permission;
 * the server enforces both.
 */
export default function ClinicalMetadataApprovalFields({
  idPrefix,
  field,
  values,
  onChange,
  errors,
  errorKeyPrefix,
}: ClinicalMetadataApprovalFieldsProps) {
  const sourceError = fieldError(errors, `${errorKeyPrefix}.source`);
  const roleError = fieldError(errors, `${errorKeyPrefix}.approver_role_label`);
  const fromError = fieldError(errors, `${errorKeyPrefix}.effective_from`);
  const toError = fieldError(errors, `${errorKeyPrefix}.effective_to`);

  return (
    <fieldset>
      <legend>Approval for {field.replaceAll('_', ' ')}</legend>
      <div className="field-row">
        <div className="field">
          <label htmlFor={`${idPrefix}-source`}>Approval source</label>
          <input
            id={`${idPrefix}-source`}
            type="text"
            value={values.source}
            onChange={(e) => onChange({ ...values, source: e.target.value })}
            aria-describedby={sourceError ? `${idPrefix}-source-error` : undefined}
          />
          {sourceError ? (
            <p className="field__error" id={`${idPrefix}-source-error`}>{sourceError}</p>
          ) : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-approver-role`}>Approver role</label>
          <select
            id={`${idPrefix}-approver-role`}
            value={values.approverRoleLabel}
            onChange={(e) =>
              onChange({ ...values, approverRoleLabel: e.target.value })
            }
            aria-describedby={roleError ? `${idPrefix}-approver-role-error` : undefined}
          >
            <option value="">Select approver role…</option>
            <option value="Laboratory Lead">Laboratory Lead</option>
            <option value="Clinical Governance Lead">
              Clinical Governance Lead (interim)
            </option>
            <option value="Medical Director">Medical Director (interim)</option>
            <option value="Designated Product Owner">
              Designated Product Owner with documented clinical delegation
              (interim)
            </option>
          </select>
          {roleError ? (
            <p className="field__error" id={`${idPrefix}-approver-role-error`}>{roleError}</p>
          ) : null}
        </div>
      </div>
      <div className="field-row">
        <div className="field">
          <label htmlFor={`${idPrefix}-effective-from`}>Approval effective from</label>
          <input
            id={`${idPrefix}-effective-from`}
            type="datetime-local"
            value={values.effectiveFrom}
            onChange={(e) =>
              onChange({ ...values, effectiveFrom: e.target.value })
            }
            aria-describedby={fromError ? `${idPrefix}-effective-from-error` : undefined}
          />
          {fromError ? (
            <p className="field__error" id={`${idPrefix}-effective-from-error`}>{fromError}</p>
          ) : null}
        </div>
        <div className="field">
          <label htmlFor={`${idPrefix}-effective-to`}>Approval effective to (optional)</label>
          <input
            id={`${idPrefix}-effective-to`}
            type="datetime-local"
            value={values.effectiveTo}
            onChange={(e) =>
              onChange({ ...values, effectiveTo: e.target.value })
            }
            aria-describedby={toError ? `${idPrefix}-effective-to-error` : undefined}
          />
          {toError ? (
            <p className="field__error" id={`${idPrefix}-effective-to-error`}>{toError}</p>
          ) : null}
        </div>
      </div>
    </fieldset>
  );
}
