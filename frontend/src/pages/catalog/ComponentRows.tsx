import type { Examination } from '../../api/types';
import { newComponentRow, type ComponentRow } from './component-rows';

interface ComponentRowsProps {
  idPrefix: string;
  rows: ComponentRow[];
  examinations: Examination[];
  onChange: (rows: ComponentRow[]) => void;
  errors: Record<string, string[]>;
}

export default function ComponentRows({
  idPrefix,
  rows,
  examinations,
  onChange,
  errors,
}: ComponentRowsProps) {
  const activeExaminations = examinations.filter((exam) => exam.is_active);

  function updateRow(key: string, patch: Partial<ComponentRow>) {
    onChange(rows.map((row) => (row.key === key ? { ...row, ...patch } : row)));
  }

  function removeRow(key: string) {
    onChange(rows.filter((row) => row.key !== key));
  }

  function addRow() {
    onChange([...rows, newComponentRow()]);
  }

  const componentsError = errors.components?.[0];

  return (
    <fieldset className="field-group">
      <legend>Components</legend>
      <p className="muted">
        Only active examinations can be selected. The server validates the final
        composition.
      </p>
      {componentsError ? (
        <p className="field__error" id={`${idPrefix}-components-error`}>
          {componentsError}
        </p>
      ) : null}
      {rows.map((row, index) => {
        const examError = errors[`components.${index}.examination_id`]?.[0];
        const qtyError = errors[`components.${index}.quantity`]?.[0];
        const selectedElsewhere = new Set(
          rows
            .filter((r) => r.key !== row.key && r.examinationId !== '')
            .map((r) => r.examinationId),
        );
        return (
          <div className="component-row" key={row.key}>
            <div className="field">
              <label htmlFor={`${idPrefix}-comp-${row.key}-exam`}>
                Examination {index + 1}
              </label>
              <select
                id={`${idPrefix}-comp-${row.key}-exam`}
                value={row.examinationId}
                onChange={(e) => updateRow(row.key, { examinationId: e.target.value })}
                aria-describedby={examError ? `${idPrefix}-comp-${row.key}-exam-error` : undefined}
              >
                <option value="">Select an examination…</option>
                {activeExaminations.map((exam) => (
                  <option
                    key={exam.id}
                    value={String(exam.id)}
                    disabled={selectedElsewhere.has(String(exam.id))}
                  >
                    {exam.code} — {exam.name}
                  </option>
                ))}
              </select>
              {examError ? (
                <p className="field__error" id={`${idPrefix}-comp-${row.key}-exam-error`}>
                  {examError}
                </p>
              ) : null}
            </div>
            <div className="field field--quantity">
              <label htmlFor={`${idPrefix}-comp-${row.key}-qty`}>Quantity</label>
              <input
                id={`${idPrefix}-comp-${row.key}-qty`}
                type="number"
                min="1"
                step="1"
                inputMode="numeric"
                value={row.quantity}
                onChange={(e) => updateRow(row.key, { quantity: e.target.value })}
                aria-describedby={qtyError ? `${idPrefix}-comp-${row.key}-qty-error` : undefined}
              />
              {qtyError ? (
                <p className="field__error" id={`${idPrefix}-comp-${row.key}-qty-error`}>
                  {qtyError}
                </p>
              ) : null}
            </div>
            <button
              type="button"
              className="btn btn--secondary"
              onClick={() => removeRow(row.key)}
              disabled={rows.length <= 1}
              aria-label={`Remove component row ${index + 1}`}
            >
              Remove
            </button>
          </div>
        );
      })}
      <button type="button" className="btn btn--secondary" onClick={addRow}>
        Add component
      </button>
    </fieldset>
  );
}
