import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import {
  deactivateExamination,
  getExamination,
  reactivateExamination,
  recordExaminationPrice,
  updateExamination,
} from '../../api/catalog';
import { getErrorMessage, getErrorStatus } from '../../api/errors';
import type { Examination } from '../../api/types';
import ExaminationForm from './ExaminationForm';
import PriceHistory from './PriceHistory';
import RecordPriceForm from './RecordPriceForm';
import ToggleActiveControl from './ToggleActiveControl';
import {
  currentPriceDisplay,
  examinationOrderableReason,
  formatDateTime,
  formatPrice,
} from './catalog-utils';
import { OrderableBadge } from './catalog-shared';

interface ExaminationDetailProps {
  examinationId: number;
  canManage: boolean;
  onClose: () => void;
}

export default function ExaminationDetail({
  examinationId,
  canManage,
  onClose,
}: ExaminationDetailProps) {
  const [editing, setEditing] = useState(false);

  const { data: examination, isLoading, error } = useQuery({
    queryKey: ['catalog-examination', examinationId],
    queryFn: () => getExamination(examinationId),
  });

  if (isLoading) {
    return (
      <section aria-labelledby={`exam-detail-${examinationId}-heading`}>
        <h3 id={`exam-detail-${examinationId}-heading`} tabIndex={-1}>
          Examination details
        </h3>
        <p role="status">Loading examination…</p>
      </section>
    );
  }

  if (error || !examination) {
    const status = error ? getErrorStatus(error) : null;
    return (
      <section aria-labelledby={`exam-detail-${examinationId}-heading`}>
        <h3 id={`exam-detail-${examinationId}-heading`} tabIndex={-1}>
          Examination details
        </h3>
        <div className="alert alert--error" role="alert">
          <p>{status === 404 ? 'Examination not found.' : error ? getErrorMessage(error) : 'No examination was returned by the server.'}</p>
        </div>
        <button type="button" className="btn btn--secondary" onClick={onClose}>
          Close details
        </button>
      </section>
    );
  }

  const exam: Examination = examination;

  return (
    <section aria-labelledby={`exam-detail-${exam.id}-heading`}>
      <h3 id={`exam-detail-${exam.id}-heading`} tabIndex={-1}>
        {exam.code} — {exam.name}
      </h3>
      <p>
        <OrderableBadge
          orderable={exam.is_orderable_now}
          reason={examinationOrderableReason(exam)}
        />{' '}
        <span className="muted">
          {exam.is_active ? 'Active' : 'Inactive'} · Current price{' '}
          {currentPriceDisplay(exam)}
          {exam.unit ? ` per ${exam.unit}` : ''}
        </span>
      </p>

      <dl className="summary-grid">
        <div>
          <dt>Code</dt>
          <dd>{exam.code}</dd>
        </div>
        <div>
          <dt>Name</dt>
          <dd>{exam.name}</dd>
        </div>
        {exam.description ? (
          <div>
            <dt>Description</dt>
            <dd>{exam.description}</dd>
          </div>
        ) : null}
        <div>
          <dt>Specimen type</dt>
          <dd>{exam.specimen_type ?? '—'}</dd>
        </div>
        <div>
          <dt>Preparation instructions</dt>
          <dd>{exam.preparation_instructions ?? '—'}</dd>
        </div>
        <div>
          <dt>Unit</dt>
          <dd>{exam.unit ?? '—'}</dd>
        </div>
        <div>
          <dt>Current price (cache)</dt>
          <dd>{formatPrice(exam.unit_price)}</dd>
        </div>
        <div>
          <dt>Price in effect now</dt>
          <dd>{currentPriceDisplay(exam)}</dd>
        </div>
      </dl>

      <div className="alert" role="note">
        <h4>Result metadata — pending approval</h4>
        <dl className="summary-grid summary-grid--compact">
          <div>
            <dt>Reference range</dt>
            <dd>{exam.reference_range ?? 'Not recorded'}</dd>
          </div>
          <div>
            <dt>Critical threshold</dt>
            <dd>{exam.critical_threshold ?? 'Not recorded'}</dd>
          </div>
        </dl>
        <p>
          Approved clinical values are pending laboratory-lead approval (C2-T3).
          These values are shown read-only and cannot be entered or edited here
          until that approval is recorded.
        </p>
      </div>

      <h4>Price history</h4>
      <PriceHistory
        records={exam.price_records}
        caption={`Price history for examination ${exam.code}`}
      />

      {canManage ? (
        <>
          <RecordPriceForm
            idPrefix={`exam-${exam.id}`}
            heading="Record a new price"
            onSubmit={(payload) => recordExaminationPrice(exam.id, payload)}
            invalidateKeys={[
              ['catalog-examinations'],
              ['catalog-examination', exam.id],
            ]}
            onSuccessMessage={`New price recorded for ${exam.code}.`}
          />

          {editing ? (
            <div>
              <h4>Edit examination</h4>
              <ExaminationForm
                idPrefix={`exam-edit-${exam.id}`}
                examination={exam}
                onSubmit={(payload) => updateExamination(exam.id, payload)}
                onDone={() => setEditing(false)}
              />
            </div>
          ) : (
            <p>
              <button
                type="button"
                className="btn btn--secondary"
                onClick={() => setEditing(true)}
              >
                Edit examination
              </button>
            </p>
          )}

          <ToggleActiveControl
            idPrefix={`exam-${exam.id}`}
            label={`examination ${exam.code}`}
            isActive={exam.is_active}
            onToggle={() =>
              exam.is_active
                ? deactivateExamination(exam.id)
                : reactivateExamination(exam.id)
            }
            invalidateKeys={[
              ['catalog-examinations'],
              ['catalog-examination', exam.id],
            ]}
            deactivateCopy="Deactivating prevents this examination from being newly ordered. Existing orders and history are preserved."
            reactivateCopy="Reactivating allows this examination to be newly ordered again when a current price is in effect."
          />
        </>
      ) : (
        <p className="muted">
          Catalog administration requires the catalog_administrator permission.
          You have read-only access.
        </p>
      )}

      <p>
        <button type="button" className="btn btn--secondary" onClick={onClose}>
          Close details
        </button>
      </p>
      <p className="muted">
        Created {formatDateTime(exam.created_at)} · Updated{' '}
        {formatDateTime(exam.updated_at)}
      </p>
    </section>
  );
}
