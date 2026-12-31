import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  authorizeResult,
  getResultReviews,
  listReviewableResults,
  requestResultChanges,
} from '../api/results';
import { getErrorMessage, getFieldErrors } from '../api/errors';
import type { ResultEntry } from '../api/types';
import { hasPermission, useAuth } from '../auth/useAuth';

function formatDateTime(value: string | null | undefined): string {
  if (!value) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function enteredById(result: ResultEntry): number | null {
  if (typeof result.entered_by === 'number') return result.entered_by;
  return result.entered_by?.id ?? null;
}

function examinationName(result: ResultEntry): string {
  return result.ordered_examination?.examination?.name
    ?? result.ordered_examination?.description_snapshot
    ?? `Ordered examination #${result.ordered_examination_id}`;
}

export default function ReviewerPage() {
  const { user } = useAuth();
  const queryClient = useQueryClient();
  const detailHeadingRef = useRef<HTMLHeadingElement>(null);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [reason, setReason] = useState('');
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionSuccess, setActionSuccess] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});

  const worklist = useQuery({
    queryKey: ['reviewable-results'],
    queryFn: listReviewableResults,
  });
  const selected = worklist.data?.find((result) => result.id === selectedId) ?? null;
  const reviews = useQuery({
    queryKey: ['result-reviews', selectedId],
    queryFn: () => getResultReviews(selectedId as number),
    enabled: selectedId !== null,
  });

  useEffect(() => {
    if (selectedId !== null) detailHeadingRef.current?.focus();
  }, [selectedId]);

  function clearActionMessages() {
    setActionError(null);
    setActionSuccess(null);
    setFieldErrors({});
  }

  const changesMutation = useMutation({
    mutationFn: () => {
      if (selectedId === null) throw new Error('Select a result first.');
      return requestResultChanges(selectedId, reason);
    },
    onSuccess: (result) => {
      clearActionMessages();
      setReason('');
      setActionSuccess(`Changes requested. Result ${result.id} is now marked needs review.`);
      void queryClient.invalidateQueries({ queryKey: ['reviewable-results'] });
      void queryClient.invalidateQueries({ queryKey: ['result-reviews', selectedId] });
    },
    onError: (error) => {
      setFieldErrors(getFieldErrors(error));
      setActionError(getErrorMessage(error));
      setActionSuccess(null);
    },
  });

  const authorizeMutation = useMutation({
    mutationFn: () => {
      if (selectedId === null) throw new Error('Select a result first.');
      return authorizeResult(selectedId);
    },
    onSuccess: (result) => {
      clearActionMessages();
      setActionSuccess(`Result ${result.id} was authorized. It is not released.`);
      setSelectedId(null);
      void queryClient.invalidateQueries({ queryKey: ['reviewable-results'] });
    },
    onError: (error) => {
      setFieldErrors(getFieldErrors(error));
      setActionError(getErrorMessage(error));
      setActionSuccess(null);
    },
  });

  function submitChangeRequest(event: FormEvent) {
    event.preventDefault();
    clearActionMessages();
    if (reason.trim() === '') {
      setFieldErrors({ reason: ['Provide a reason for the requested changes.'] });
      return;
    }
    changesMutation.mutate();
  }

  const canReview = hasPermission(user, 'review_results');
  const canAuthorize = hasPermission(user, 'authorize_results');

  return (
    <main className="page page--wide">
      <h1>Result review</h1>
      <p className="page__intro">
        Review the submitted result and provenance before requesting changes or authorization.
        Authorization is controlled by the server and does not release the result.
      </p>

      {actionSuccess ? <div className="alert alert--success" role="status">{actionSuccess}</div> : null}
      {actionError ? <div className="alert alert--error" role="alert">{actionError}</div> : null}

      {worklist.isLoading ? (
        <p role="status">Loading result review worklist…</p>
      ) : worklist.error ? (
        <div className="alert alert--error" role="alert">
          <p>{getErrorMessage(worklist.error)}</p>
        </div>
      ) : worklist.data?.length === 0 ? (
        <p className="muted">No entered or needs-review results are waiting.</p>
      ) : (
        <ul className="candidate-list" aria-label="Results awaiting review">
          {worklist.data?.map((result) => (
            <li key={result.id}>
              <button
                type="button"
                className="candidate"
                aria-pressed={selectedId === result.id}
                onClick={() => {
                  clearActionMessages();
                  setReason('');
                  setSelectedId(result.id);
                }}
              >
                <span className="candidate__name">
                  Result #{result.id} · {examinationName(result)}
                </span>
                <span className="candidate__meta">
                  Status: {result.status} · Value: {result.value ?? '(missing)'}
                  {result.validation_status ? ` · Validation: ${result.validation_status}` : ''}
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}

      {selected ? (
        <section className="confirm-box" aria-labelledby="review-detail-heading">
          <h2 id="review-detail-heading" ref={detailHeadingRef} tabIndex={-1}>
            Review result #{selected.id}
          </h2>
          <dl className="summary-grid">
            <div>
              <dt>Examination</dt>
              <dd>{examinationName(selected)}</dd>
            </div>
            <div>
              <dt>Ordered work item</dt>
              <dd>#{selected.ordered_examination_id}</dd>
            </div>
            <div>
              <dt>Value</dt>
              <dd>{selected.value ?? '(missing)'}</dd>
            </div>
            {selected.unit ? (
              <div><dt>Unit</dt><dd>{selected.unit}</dd></div>
            ) : null}
            {selected.flag ? (
              <div><dt>Flag</dt><dd>{selected.flag}</dd></div>
            ) : null}
            <div>
              <dt>Status</dt>
              <dd>{selected.status}</dd>
            </div>
            <div>
              <dt>Validation</dt>
              <dd>{selected.validation_status}</dd>
            </div>
            <div>
              <dt>Entered by</dt>
              <dd>{typeof selected.entered_by === 'object' ? selected.entered_by?.name : `Staff #${selected.entered_by}`}</dd>
            </div>
            <div>
              <dt>Entered at</dt>
              <dd>{formatDateTime(selected.entered_at)}</dd>
            </div>
            <div>
              <dt>Entry source</dt>
              <dd>{selected.entry_source}</dd>
            </div>
          </dl>

          {selected.validation_flags.length > 0 ? (
            <section aria-labelledby="validation-heading">
              <h3 id="validation-heading">Validation and incomplete-result flags</h3>
              <ul>
                {selected.validation_flags.map((flag) => (
                  <li key={`${flag.code}-${flag.field}`}>
                    <strong>{flag.field}:</strong> {flag.message}
                  </li>
                ))}
              </ul>
            </section>
          ) : (
            <p className="muted">No validation flags are recorded.</p>
          )}

          {Object.keys(selected.clinical_metadata_snapshot).length > 0 ? (
            <section aria-labelledby="metadata-heading">
              <h3 id="metadata-heading">Provenance snapshot</h3>
              <dl className="summary-grid">
                {Object.entries(selected.clinical_metadata_snapshot).map(([field, details]) => (
                  <div key={field}>
                    <dt>{field}</dt>
                    <dd>
                      {typeof details === 'object' && details !== null
                        ? ((details as Record<string, unknown>).value as string) ?? JSON.stringify(details)
                        : String(details)}
                    </dd>
                  </div>
                ))}
              </dl>
            </section>
          ) : (
            <p className="field__error">
              Approved clinical metadata is missing. This result cannot be authorized.
            </p>
          )}

          <section aria-labelledby="review-history-heading">
            <h3 id="review-history-heading">Review history</h3>
            {reviews.isLoading ? (
              <p role="status">Loading review history…</p>
            ) : reviews.error ? (
              <p className="field__error">{getErrorMessage(reviews.error)}</p>
            ) : reviews.data?.length ? (
              <ol className="history-list">
                {reviews.data.map((review) => (
                  <li key={review.id} className="history-entry">
                    <span className="history-entry__status">{review.decision}</span>
                    <span className="history-entry__meta">
                      {review.reviewer_name ?? `Staff #${review.reviewer_id}`} · {formatDateTime(review.reviewed_at)}
                    </span>
                    {review.reason ? <span className="history-entry__detail">Reason: {review.reason}</span> : null}
                  </li>
                ))}
              </ol>
            ) : (
              <p className="muted">No review decisions are recorded.</p>
            )}
          </section>

          {canReview ? (
            <form onSubmit={submitChangeRequest}>
              <h3>Request changes</h3>
              <div className="field">
                <label htmlFor="review-change-reason">Reason</label>
                <textarea
                  id="review-change-reason"
                  value={reason}
                  onChange={(event) => setReason(event.target.value)}
                  aria-invalid={Boolean(fieldErrors.reason)}
                  aria-describedby={fieldErrors.reason ? 'review-change-reason-error' : undefined}
                  maxLength={255}
                />
                {fieldErrors.reason ? (
                  <p id="review-change-reason-error" className="field__error">
                    {fieldErrors.reason.join(' ')}
                  </p>
                ) : null}
              </div>
              <button
                type="submit"
                className="btn btn--secondary"
                disabled={changesMutation.isPending}
              >
                {changesMutation.isPending ? 'Recording…' : 'Request changes'}
              </button>
            </form>
          ) : null}

          {canAuthorize ? (
            <div className="button-row">
              {enteredById(selected) === user?.id ? (
                <p className="field__error">
                  The staff member who entered this result cannot authorize it.
                </p>
              ) : (
                <button
                  type="button"
                  className="btn btn--primary"
                  disabled={authorizeMutation.isPending}
                  onClick={() => authorizeMutation.mutate()}
                >
                  {authorizeMutation.isPending ? 'Authorizing…' : 'Authorize result'}
                </button>
              )}
            </div>
          ) : null}

          <div className="button-row">
            <button type="button" className="btn btn--secondary" onClick={() => setSelectedId(null)}>
              Close
            </button>
          </div>
        </section>
      ) : null}
    </main>
  );
}
