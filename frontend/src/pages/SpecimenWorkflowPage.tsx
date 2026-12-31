import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  collectSpecimen,
  getSpecimenWorklist,
  receiveSpecimen,
  recollectSpecimen,
  type SpecimenStatusFilter,
} from '../api/specimens';
import { enterResult } from '../api/results';
import { getErrorMessage, getFieldErrors } from '../api/errors';
import type { SpecimenWorklistItem } from '../api/types';
import { hasPermission, useAuth } from '../auth/useAuth';

function patientName(item: SpecimenWorklistItem): string {
  const name = [item.patient?.first_name, item.patient?.last_name]
    .filter(Boolean)
    .join(' ');
  return name === '' ? '(no name recorded)' : name;
}

function worklistAction(item: SpecimenWorklistItem): string {
  switch (item.status) {
    case 'awaiting_collection':
      return 'Next action: verify identity and record collection';
    case 'collected':
      return 'Next action: verify identity and record receipt';
    case 'received':
      return 'Next action: route to the bench for processing';
    case 'in_process':
      return 'Processing: specimen is currently in progress';
    case 'completed':
      return 'Completed: no further specimen collection action';
    case 'recollection_required':
      return 'Blocked: create a replacement specimen';
    case 'rejected':
      return 'Blocked: rejected specimen must not proceed';
  }
}

export default function SpecimenWorkflowPage() {
  const { user } = useAuth();
  const queryClient = useQueryClient();
  const confirmHeadingRef = useRef<HTMLHeadingElement>(null);
  const canCollect = hasPermission(user, 'collect_specimens');
  const canReceive = hasPermission(user, 'receive_specimens');
  const canRecollect = hasPermission(user, 'recollect_specimens');
  const canBench = hasPermission(user, 'enter_results');
  const canReject = hasPermission(user, 'reject_specimens');
  const [activeStatus, setActiveStatus] = useState<SpecimenStatusFilter>(
    canCollect
      ? 'awaiting_collection'
      : canReceive
        ? 'collected'
        : canBench
          ? 'received'
          : canRecollect
            ? 'recollection_required'
            : 'rejected',
  );
  const [searchInput, setSearchInput] = useState('');
  const [search, setSearch] = useState('');
  const [selected, setSelected] = useState<SpecimenWorklistItem | null>(null);
  const [barcode, setBarcode] = useState('');
  const [patientId, setPatientId] = useState('');
  const [visitNumber, setVisitNumber] = useState('');
  const [firstName, setFirstName] = useState('');
  const [lastName, setLastName] = useState('');
  const [dateOfBirth, setDateOfBirth] = useState('');
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [actionError, setActionError] = useState<string | null>(null);
  const [actionSuccess, setActionSuccess] = useState<string | null>(null);
  const [resultValue, setResultValue] = useState('');
  const [resultUnit, setResultUnit] = useState('');
  const [resultFlag, setResultFlag] = useState('');
  const [showResultReview, setShowResultReview] = useState(false);

  const worklist = useQuery({
    queryKey: ['specimen-worklist', activeStatus, search],
    queryFn: () => getSpecimenWorklist(activeStatus, search),
  });

  useEffect(() => {
    if (selected) {
      confirmHeadingRef.current?.focus();
    }
  }, [selected]);

  function selectSpecimen(item: SpecimenWorklistItem) {
    setSelected(item);
    setBarcode('');
    setPatientId(item.patient?.id?.toString() ?? '');
    setVisitNumber(item.visit?.visit_number ?? '');
    setFirstName(item.patient?.first_name ?? '');
    setLastName(item.patient?.last_name ?? '');
    setDateOfBirth(item.patient?.date_of_birth ?? '');
    setResultValue('');
    setResultUnit('');
    setResultFlag('');
    setShowResultReview(false);
    setFieldErrors({});
    setActionError(null);
    setActionSuccess(null);
  }

  function clearSelection() {
    setSelected(null);
    setBarcode('');
    setPatientId('');
    setVisitNumber('');
    setFirstName('');
    setLastName('');
    setDateOfBirth('');
    setResultValue('');
    setResultUnit('');
    setResultFlag('');
    setShowResultReview(false);
    setFieldErrors({});
    setActionError(null);
  }

  const mutation = useMutation({
    mutationFn: () => {
      if (!selected) {
        throw new Error('Select a specimen first.');
      }
      const payload = {
        barcode_identifier: barcode.trim(),
        patient_id: Number(patientId),
        visit_number: visitNumber.trim(),
        first_name: firstName.trim(),
        last_name: lastName.trim(),
        date_of_birth: dateOfBirth,
      };
      return activeStatus === 'awaiting_collection'
        ? collectSpecimen(selected.id, payload)
        : receiveSpecimen(selected.id, payload);
    },
    onSuccess: (specimen) => {
      const completed =
        activeStatus === 'awaiting_collection'
          ? 'Specimen collected'
          : 'Specimen received';
      setActionSuccess(`${completed}: ${specimen.accession_number}`);
      setFieldErrors({});
      setActionError(null);
      clearSelection();
      void queryClient.invalidateQueries({ queryKey: ['specimen-worklist'] });
    },
    onError: (error) => {
      setFieldErrors(getFieldErrors(error));
      setActionError(getErrorMessage(error));
      setActionSuccess(null);
    },
  });

  const recollectMutation = useMutation({
    mutationFn: () => {
      if (!selected) {
        throw new Error('Select a specimen first.');
      }
      return recollectSpecimen(selected.id);
    },
    onSuccess: (replacement) => {
      setActionSuccess(
        `Recollection created: ${replacement.accession_number}`,
      );
      setFieldErrors({});
      setActionError(null);
      clearSelection();
      void queryClient.invalidateQueries({ queryKey: ['specimen-worklist'] });
    },
    onError: (error) => {
      setActionError(getErrorMessage(error));
      setActionSuccess(null);
    },
  });

  const enterResultMutation = useMutation({
    mutationFn: () => {
      if (!selected?.examination) {
        throw new Error('Select a bench work item with an ordered examination.');
      }
      return enterResult(selected.examination.id, {
        value: resultValue.trim(),
        unit: resultUnit.trim() || null,
        flag: resultFlag.trim() || null,
      });
    },
    onSuccess: (result) => {
      setShowResultReview(false);
      setFieldErrors({});
      if (result.validation_status !== 'valid') {
        const corrections = result.validation_flags
          .map((validationFlag) => validationFlag.message)
          .filter(Boolean)
          .join(' ');
        setActionError(
          `Draft saved with validation status "${result.validation_status}". ${corrections || 'Review the entry and configured metadata before submission for review.'} It has not been released.`,
        );
        setActionSuccess(null);
      } else {
        setActionError(null);
        setActionSuccess(
          `Result entry saved as ${result.status}. It has not been released or authorized.`,
        );
      }
      void queryClient.invalidateQueries({ queryKey: ['specimen-worklist'] });
    },
    onError: (error) => {
      setFieldErrors(getFieldErrors(error));
      setActionError(getErrorMessage(error));
      setActionSuccess(null);
    },
  });

  function reviewResultEntry(event: FormEvent) {
    event.preventDefault();
    setFieldErrors({});
    setActionError(null);
    setActionSuccess(null);

    if (!selected?.examination) {
      setActionError('Select a bench work item before entering a result.');
      return;
    }
    if (resultValue.trim() === '') {
      setFieldErrors({ value: ['Enter a result value before review.'] });
      return;
    }
    setShowResultReview(true);
  }

  function handleConfirm(event: FormEvent) {
    event.preventDefault();
    setFieldErrors({});
    setActionError(null);
    setActionSuccess(null);

    if (!selected) {
      setActionError('Select a specimen before confirming identity.');
      return;
    }
    if (
      barcode.trim() === '' ||
      patientId.trim() === '' ||
      visitNumber.trim() === '' ||
      firstName.trim() === '' ||
      lastName.trim() === '' ||
      dateOfBirth === ''
    ) {
      setActionError('Complete every specimen and patient identity field before continuing.');
      return;
    }
    if (!Number.isInteger(Number(patientId)) || Number(patientId) < 1) {
      setFieldErrors({ patient_id: ['Enter a valid patient ID.'] });
      return;
    }
    mutation.mutate();
  }

  function changeStatus(status: SpecimenStatusFilter) {
    if (status === 'awaiting_collection' && !canCollect) {
      return;
    }
    if (status === 'collected' && !canReceive) {
      return;
    }
    if (
      (status === 'received' || status === 'in_process' || status === 'completed')
      && !canBench
    ) {
      return;
    }
    if (status === 'recollection_required' && !canRecollect) {
      return;
    }
    if (status === 'rejected' && !canReject && !canRecollect) {
      return;
    }
    setActiveStatus(status);
    setSearch('');
    setSearchInput('');
    clearSelection();
  }

  function submitSearch(event: FormEvent) {
    event.preventDefault();
    setSearch(searchInput.trim());
  }

  return (
    <main className="page">
      <h1>Specimen worklists</h1>
      <p className="page__intro">
        Review the work assigned to your role. Collection and receipt actions require identity verification.
      </p>

      <div className="radio-row" aria-label="Specimen worklist">
        {canCollect ? (
          <button
            type="button"
            className={`btn ${activeStatus === 'awaiting_collection' ? 'btn--primary' : 'btn--secondary'}`}
            aria-pressed={activeStatus === 'awaiting_collection'}
            onClick={() => changeStatus('awaiting_collection')}
          >
            Awaiting collection
          </button>
        ) : null}
        {canReceive ? (
          <button
            type="button"
            className={`btn ${activeStatus === 'collected' ? 'btn--primary' : 'btn--secondary'}`}
            aria-pressed={activeStatus === 'collected'}
            onClick={() => changeStatus('collected')}
          >
            Awaiting receipt
          </button>
        ) : null}
        {canBench ? (
          <>
            <button
              type="button"
              className={`btn ${activeStatus === 'received' ? 'btn--primary' : 'btn--secondary'}`}
              aria-pressed={activeStatus === 'received'}
              onClick={() => changeStatus('received')}
            >
              Bench queue
            </button>
            <button
              type="button"
              className={`btn ${activeStatus === 'in_process' ? 'btn--primary' : 'btn--secondary'}`}
              aria-pressed={activeStatus === 'in_process'}
              onClick={() => changeStatus('in_process')}
            >
              In progress
            </button>
            <button
              type="button"
              className={`btn ${activeStatus === 'completed' ? 'btn--primary' : 'btn--secondary'}`}
              aria-pressed={activeStatus === 'completed'}
              onClick={() => changeStatus('completed')}
            >
              Completed
            </button>
          </>
        ) : null}
        {canRecollect || canReject ? (
          <button
            type="button"
            className={`btn ${activeStatus === 'recollection_required' ? 'btn--primary' : 'btn--secondary'}`}
            aria-pressed={activeStatus === 'recollection_required'}
            onClick={() => changeStatus('recollection_required')}
          >
            Recollection required
          </button>
        ) : null}
        {canRecollect || canReject ? (
          <button
            type="button"
            className={`btn ${activeStatus === 'rejected' ? 'btn--primary' : 'btn--secondary'}`}
            aria-pressed={activeStatus === 'rejected'}
            onClick={() => changeStatus('rejected')}
          >
            Rejected specimens
          </button>
        ) : null}
      </div>

      <form className="worklist-search" role="search" onSubmit={submitSearch}>
        <div className="field">
          <label htmlFor="worklist-search">Search accession, barcode, visit, or order</label>
          <input
            id="worklist-search"
            value={searchInput}
            onChange={(event) => setSearchInput(event.target.value)}
            placeholder="Enter an approved identifier"
          />
        </div>
        <div className="button-row">
          <button type="submit" className="btn btn--primary">Search</button>
          {search || searchInput ? (
            <button
              type="button"
              className="btn btn--secondary"
              onClick={() => {
                setSearchInput('');
                setSearch('');
              }}
            >
              Clear
            </button>
          ) : null}
        </div>
      </form>

      {actionSuccess ? (
        <div className="alert alert--success" role="status">{actionSuccess}</div>
      ) : null}
      {actionError ? (
        <div className="alert alert--error" role="alert">{actionError}</div>
      ) : null}

      {worklist.isLoading ? (
        <p role="status">Loading specimen worklist…</p>
      ) : worklist.error ? (
        <div className="alert alert--error" role="alert">
          <p>{getErrorMessage(worklist.error)}</p>
        </div>
      ) : (
        <>
          {worklist.data && worklist.data.length === 0 ? (
            <p className="muted">No specimens are waiting in this worklist.</p>
          ) : (
            <ul className="candidate-list">
              {worklist.data?.map((item) => (
                <li key={item.id}>
                  <button
                    type="button"
                    className="candidate"
                    aria-pressed={selected?.id === item.id}
                    onClick={() => selectSpecimen(item)}
                  >
                    <span className="candidate__name">
                      {item.accession_number} · {item.status_label}
                    </span>
                    <span className="candidate__meta">
                      {patientName(item)}
                      {item.visit ? ` · Visit ${item.visit.visit_number}` : ''}
                      {` · ${item.specimen_type}`}
                      {` · ${worklistAction(item)}`}
                      {item.status === 'recollection_required'
                        ? ' · Recollection required'
                        : item.status === 'rejected'
                          ? ' · Rejected'
                          : ''}
                      {item.rejection_reason_code
                        ? ` · Reason: ${item.rejection_reason_code}`
                        : ''}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </>
      )}

      {selected ? (
        selected.status === 'received' || selected.status === 'in_process' || selected.status === 'completed' ? (
          <section className="confirm-box" aria-labelledby="bench-specimen-heading">
            <h2 id="bench-specimen-heading" ref={confirmHeadingRef} tabIndex={-1}>
              Bench work item
            </h2>
            <p className="confirm-box__patient">{patientName(selected)}</p>
            <p className="confirm-box__meta">
              Accession {selected.accession_number}
              {selected.visit ? ` · Visit ${selected.visit.visit_number}` : ''}
              {selected.examination?.description
                ? ` · ${selected.examination.description}`
                : ''}
            </p>
            <p><strong>{worklistAction(selected)}</strong></p>
            {canBench && selected.examination ? (
              showResultReview ? (
                <section aria-labelledby="result-review-heading">
                  <h3 id="result-review-heading">Review result entry</h3>
                  <p>Confirm the values below before saving the draft. Saving an entry does not release or authorize it.</p>
                  <dl className="summary-grid summary-grid--compact">
                    <div>
                      <dt>Examination</dt>
                      <dd>{selected.examination.description ?? 'Ordered examination'}</dd>
                    </div>
                    <div>
                      <dt>Value</dt>
                      <dd>{resultValue}</dd>
                    </div>
                    {resultUnit ? (
                      <div>
                        <dt>Unit</dt>
                        <dd>{resultUnit}</dd>
                      </div>
                    ) : null}
                    {resultFlag ? (
                      <div>
                        <dt>Flag</dt>
                        <dd>{resultFlag}</dd>
                      </div>
                    ) : null}
                  </dl>
                  <div className="button-row">
                    <button
                      type="button"
                      className="btn btn--primary"
                      disabled={enterResultMutation.isPending}
                      onClick={() => enterResultMutation.mutate()}
                    >
                      {enterResultMutation.isPending ? 'Saving draft…' : 'Submit draft entry'}
                    </button>
                    <button
                      type="button"
                      className="btn btn--secondary"
                      disabled={enterResultMutation.isPending}
                      onClick={() => setShowResultReview(false)}
                    >
                      Edit entry
                    </button>
                  </div>
                </section>
              ) : (
                <form onSubmit={reviewResultEntry}>
                  <h3>Enter result</h3>
                  <p className="field__hint">
                    Enter only the result for this ordered examination. The server applies configured metadata and provenance.
                  </p>
                  <div className="field-row">
                    <div className="field">
                      <label htmlFor="result-value">Result value</label>
                      <input
                        id="result-value"
                        value={resultValue}
                        onChange={(event) => setResultValue(event.target.value)}
                        aria-invalid={Boolean(fieldErrors.value)}
                        aria-describedby={fieldErrors.value ? 'result-value-error' : undefined}
                        maxLength={65535}
                      />
                      {fieldErrors.value ? (
                        <p id="result-value-error" className="field__error">
                          {fieldErrors.value.join(' ')}
                        </p>
                      ) : null}
                    </div>
                    <div className="field">
                      <label htmlFor="result-unit">Unit</label>
                      <input
                        id="result-unit"
                        value={resultUnit}
                        onChange={(event) => setResultUnit(event.target.value)}
                        aria-invalid={Boolean(fieldErrors.unit)}
                        aria-describedby={fieldErrors.unit ? 'result-unit-error' : undefined}
                        maxLength={255}
                      />
                      {fieldErrors.unit ? (
                        <p id="result-unit-error" className="field__error">
                          {fieldErrors.unit.join(' ')}
                        </p>
                      ) : null}
                    </div>
                    <div className="field">
                      <label htmlFor="result-flag">Flag</label>
                      <input
                        id="result-flag"
                        value={resultFlag}
                        onChange={(event) => setResultFlag(event.target.value)}
                        aria-invalid={Boolean(fieldErrors.flag)}
                        aria-describedby={fieldErrors.flag ? 'result-flag-error' : undefined}
                        maxLength={255}
                      />
                      {fieldErrors.flag ? (
                        <p id="result-flag-error" className="field__error">
                          {fieldErrors.flag.join(' ')}
                        </p>
                      ) : null}
                    </div>
                  </div>
                  {fieldErrors.ordered_examination_id ? (
                    <p className="field__error">
                      {fieldErrors.ordered_examination_id.join(' ')}
                    </p>
                  ) : null}
                  <div className="button-row">
                    <button type="submit" className="btn btn--primary">
                      Review entry
                    </button>
                  </div>
                </form>
              )
            ) : null}
            <div className="button-row">
              <button
                type="button"
                className="btn btn--secondary"
                onClick={clearSelection}
              >
                Close
              </button>
            </div>
          </section>
        ) : selected.status === 'recollection_required' || selected.status === 'rejected' ? (
          <section className="confirm-box" aria-labelledby="recollect-specimen-heading">
            <h2 id="recollect-specimen-heading" ref={confirmHeadingRef} tabIndex={-1}>
              Create recollection
            </h2>
            <p className="confirm-box__patient">{patientName(selected)}</p>
            <p className="confirm-box__meta">
              Original accession {selected.accession_number}
              {selected.visit ? ` · Visit ${selected.visit.visit_number}` : ''}
            </p>
            {selected.rejection_reason_code ? (
              <p>
                Reason: {selected.rejection_reason_code}
                {selected.rejection_reason_detail
                  ? ` — ${selected.rejection_reason_detail}`
                  : ''}
              </p>
            ) : null}
            {selected.replacements && selected.replacements.length > 0 ? (
              <p className="field__error">
                A replacement specimen already exists. Refresh the worklist before continuing.
              </p>
            ) : null}
            <div className="button-row">
              <button
                type="button"
                className="btn btn--primary"
                disabled={
                  recollectMutation.isPending
                  || Boolean(selected.replacements && selected.replacements.length > 0)
                }
                onClick={() => recollectMutation.mutate()}
              >
                {recollectMutation.isPending ? 'Creating…' : 'Create recollection'}
              </button>
              <button
                type="button"
                className="btn btn--secondary"
                onClick={clearSelection}
              >
                Cancel
              </button>
            </div>
          </section>
        ) : (
        <section className="confirm-box" aria-labelledby="confirm-specimen-heading">
          <h2 id="confirm-specimen-heading" ref={confirmHeadingRef} tabIndex={-1}>
            Confirm identity
          </h2>
          <p className="confirm-box__patient">{patientName(selected)}</p>
          <p className="confirm-box__meta">
            Accession {selected.accession_number}
            {selected.visit ? ` · Visit ${selected.visit.visit_number}` : ''}
          </p>

          <form onSubmit={handleConfirm} noValidate>
            <div className="field-row">
              <div className="field">
                <label htmlFor="barcode-confirm">Scanned barcode</label>
                <input
                  id="barcode-confirm"
                  value={barcode}
                  onChange={(event) => setBarcode(event.target.value)}
                  autoComplete="off"
                />
                {fieldErrors.barcode_identifier ? (
                  <p className="field__error">{fieldErrors.barcode_identifier[0]}</p>
                ) : null}
              </div>
              <div className="field">
                <label htmlFor="patient-id-confirm">Patient ID</label>
                <input
                  id="patient-id-confirm"
                  value={patientId}
                  onChange={(event) => setPatientId(event.target.value)}
                  inputMode="numeric"
                />
                {fieldErrors.patient_id ? (
                  <p className="field__error">{fieldErrors.patient_id[0]}</p>
                ) : null}
              </div>
            </div>

            <div className="field">
              <label htmlFor="visit-confirm">Visit number</label>
              <input
                id="visit-confirm"
                value={visitNumber}
                onChange={(event) => setVisitNumber(event.target.value)}
              />
              {fieldErrors.visit_number ? (
                <p className="field__error">{fieldErrors.visit_number[0]}</p>
              ) : null}
            </div>

            <div className="field-row">
              <div className="field">
                <label htmlFor="first-name-confirm">First name</label>
                <input
                  id="first-name-confirm"
                  value={firstName}
                  onChange={(event) => setFirstName(event.target.value)}
                  autoComplete="off"
                />
                {fieldErrors.first_name ? (
                  <p className="field__error">{fieldErrors.first_name[0]}</p>
                ) : null}
              </div>
              <div className="field">
                <label htmlFor="last-name-confirm">Last name</label>
                <input
                  id="last-name-confirm"
                  value={lastName}
                  onChange={(event) => setLastName(event.target.value)}
                  autoComplete="off"
                />
                {fieldErrors.last_name ? (
                  <p className="field__error">{fieldErrors.last_name[0]}</p>
                ) : null}
              </div>
            </div>

            <div className="field">
              <label htmlFor="dob-confirm">Date of birth</label>
              <input
                id="dob-confirm"
                type="date"
                value={dateOfBirth}
                onChange={(event) => setDateOfBirth(event.target.value)}
              />
              {fieldErrors.date_of_birth ? (
                <p className="field__error">{fieldErrors.date_of_birth[0]}</p>
              ) : null}
            </div>

            <div className="button-row">
              <button
                type="submit"
                className="btn btn--primary"
                disabled={mutation.isPending}
              >
                {mutation.isPending
                  ? 'Recording…'
                  : activeStatus === 'awaiting_collection'
                    ? 'Record collection'
                    : 'Record receipt'}
              </button>
              <button
                type="button"
                className="btn btn--secondary"
                onClick={clearSelection}
              >
                Cancel
              </button>
            </div>
          </form>
        </section>
        )
      ) : null}
    </main>
  );
}
