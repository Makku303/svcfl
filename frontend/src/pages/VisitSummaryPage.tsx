import { Link, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { getVisit } from '../api/visits';
import { getErrorMessage, getErrorStatus } from '../api/errors';

function formatDateTime(value: string | null): string {
  if (!value) {
    return '—';
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function historyDetailText(details: unknown): string | null {
  if (details === null || typeof details !== 'object') {
    return null;
  }
  const record = details as Record<string, unknown>;
  const parts: string[] = [];
  if (typeof record.previous_status === 'string' && typeof record.new_status === 'string') {
    parts.push(`${record.previous_status} → ${record.new_status}`);
  }
  if (typeof record.reason === 'string' && record.reason !== '') {
    parts.push(`Reason: ${record.reason}`);
  }
  return parts.length > 0 ? parts.join(' · ') : null;
}

export default function VisitSummaryPage() {
  const { visitId } = useParams<{ visitId: string }>();

  const { data: visit, isLoading, error } = useQuery({
    queryKey: ['visit', visitId],
    queryFn: () => getVisit(visitId ?? ''),
    enabled: Boolean(visitId),
  });

  if (isLoading) {
    return (
      <main className="page">
        <p role="status">Loading visit…</p>
      </main>
    );
  }

  if (error || !visit) {
    const status = error ? getErrorStatus(error) : null;
    return (
      <main className="page">
        <div className="alert alert--error" role="alert">
          <h1>{status === 404 ? 'Visit not found' : 'Could not load visit'}</h1>
          <p>{error ? getErrorMessage(error) : 'No visit was returned by the server.'}</p>
        </div>
        <p>
          <Link to="/check-in">Check in another patient</Link>
        </p>
      </main>
    );
  }

  const patientName = [visit.patient?.first_name, visit.patient?.last_name]
    .filter(Boolean)
    .join(' ');

  return (
    <main className="page">
      <p className="visit-number-label">Visit number</p>
      <h1 className="visit-number">{visit.visit_number}</h1>

      <p>
        <span className="status-badge">
          Status: <strong>{visit.status_label}</strong>
        </span>
      </p>

      <dl className="summary-grid">
        <div>
          <dt>Patient</dt>
          <dd>
            {patientName === '' ? '(no name recorded)' : patientName}
            {visit.patient?.date_of_birth ? ` · DOB ${visit.patient.date_of_birth}` : ''}
            {visit.patient_id ? ` · Patient ID ${visit.patient_id}` : ''}
          </dd>
        </div>
        <div>
          <dt>Checked in</dt>
          <dd>{formatDateTime(visit.checked_in_at)}</dd>
        </div>
        <div>
          <dt>Registered by</dt>
          <dd>{visit.registered_by_name ?? '—'}</dd>
        </div>
        {visit.completed_at ? (
          <div>
            <dt>Completed</dt>
            <dd>{formatDateTime(visit.completed_at)}</dd>
          </div>
        ) : null}
        {visit.cancelled_at ? (
          <div>
            <dt>Cancelled</dt>
            <dd>
              {formatDateTime(visit.cancelled_at)}
              {visit.cancellation_reason ? ` — ${visit.cancellation_reason}` : ''}
            </dd>
          </div>
        ) : null}
      </dl>

      <section aria-labelledby="history-heading">
        <h2 id="history-heading">Status history</h2>
        {visit.status_history && visit.status_history.length > 0 ? (
          <ol className="history-list">
            {visit.status_history.map((entry) => {
              const detail = historyDetailText(entry.details);
              return (
                <li key={entry.id} className="history-entry">
                  <span className="history-entry__status">{entry.status_label}</span>
                  <span className="history-entry__meta">
                    {formatDateTime(entry.occurred_at)}
                    {entry.actor_id !== null ? ` · Staff #${entry.actor_id}` : ''}
                  </span>
                  {detail ? <span className="history-entry__detail">{detail}</span> : null}
                </li>
              );
            })}
          </ol>
        ) : (
          <p className="muted">No status history recorded for this visit.</p>
        )}
      </section>

      <p>
        <Link to="/check-in">Check in another patient</Link>
      </p>
    </main>
  );
}
