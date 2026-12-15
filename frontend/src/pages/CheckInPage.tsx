import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router-dom';
import { useMutation } from '@tanstack/react-query';
import { searchPatients, registerPatient } from '../api/patients';
import { checkInVisit } from '../api/visits';
import { getErrorMessage, getErrorStatus, getFieldErrors } from '../api/errors';
import type {
  Patient,
  PatientCandidate,
  RegisterPatientPayload,
  SearchMode,
} from '../api/types';

type SelectedPatient = {
  id: number;
  first_name: string | null;
  last_name: string | null;
  date_of_birth: string | null;
};

function displayName(patient: SelectedPatient): string {
  const name = [patient.first_name, patient.last_name].filter(Boolean).join(' ');
  return name === '' ? '(no name recorded)' : name;
}

function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) {
    return crypto.randomUUID();
  }
  return `checkin-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export default function CheckInPage() {
  const navigate = useNavigate();
  const confirmHeadingRef = useRef<HTMLHeadingElement>(null);

  // Search state
  const [mode, setMode] = useState<SearchMode>('patient_id');
  const [patientIdInput, setPatientIdInput] = useState('');
  const [visitNumberInput, setVisitNumberInput] = useState('');
  const [firstNameInput, setFirstNameInput] = useState('');
  const [lastNameInput, setLastNameInput] = useState('');
  const [dobInput, setDobInput] = useState('');
  const [candidates, setCandidates] = useState<PatientCandidate[] | null>(null);
  const [searchError, setSearchError] = useState<string | null>(null);
  const [searching, setSearching] = useState(false);

  // Registration state
  const [showRegister, setShowRegister] = useState(false);
  const [regFirstName, setRegFirstName] = useState('');
  const [regLastName, setRegLastName] = useState('');
  const [regDob, setRegDob] = useState('');
  const [regSex, setRegSex] = useState('');
  const [regPhone, setRegPhone] = useState('');
  const [regEmail, setRegEmail] = useState('');
  const [regAddress, setRegAddress] = useState('');
  const [regErrors, setRegErrors] = useState<Record<string, string[]>>({});
  const [regError, setRegError] = useState<string | null>(null);
  const [registeredPatient, setRegisteredPatient] = useState<Patient | null>(null);
  const [duplicateCandidates, setDuplicateCandidates] = useState<PatientCandidate[]>([]);

  // Selection + check-in state
  const [selected, setSelected] = useState<SelectedPatient | null>(null);
  const [idempotencyKey, setIdempotencyKey] = useState<string>(() => newIdempotencyKey());
  const [checkInError, setCheckInError] = useState<string | null>(null);
  const [checkInFieldErrors, setCheckInFieldErrors] = useState<Record<string, string[]>>({});

  useEffect(() => {
    if (selected) {
      confirmHeadingRef.current?.focus();
    }
  }, [selected]);

  function selectPatient(patient: SelectedPatient) {
    setSelected(patient);
    setCheckInError(null);
    setCheckInFieldErrors({});
    setIdempotencyKey(newIdempotencyKey());
  }

  async function handleSearch(event: FormEvent) {
    event.preventDefault();
    setSearchError(null);
    setCandidates(null);
    setSearching(true);
    try {
      let results: PatientCandidate[];
      if (mode === 'patient_id') {
        const id = Number(patientIdInput);
        if (!Number.isInteger(id) || id < 1) {
          setSearchError('Enter a valid patient ID.');
          return;
        }
        results = await searchPatients({ patient_id: id });
      } else if (mode === 'visit_number') {
        results = await searchPatients({ visit_number: visitNumberInput.trim() });
      } else {
        results = await searchPatients({
          first_name: firstNameInput.trim(),
          last_name: lastNameInput.trim(),
          date_of_birth: dobInput,
        });
      }
      setCandidates(results);
    } catch (err) {
      setSearchError(getErrorMessage(err));
    } finally {
      setSearching(false);
    }
  }

  async function handleRegister(event: FormEvent) {
    event.preventDefault();
    setRegError(null);
    setRegErrors({});
    const payload: RegisterPatientPayload = {
      first_name: regFirstName.trim() || null,
      last_name: regLastName.trim() || null,
      date_of_birth: regDob || null,
      sex: regSex.trim() || null,
      contact_phone: regPhone.trim() || null,
      email: regEmail.trim() || null,
      address: regAddress.trim() || null,
    };
    try {
      const result = await registerPatient(payload);
      setRegisteredPatient(result.patient);
      setDuplicateCandidates(result.candidates);
    } catch (err) {
      setRegErrors(getFieldErrors(err));
      setRegError(getErrorMessage(err));
    }
  }

  const checkInMutation = useMutation({
    mutationFn: () => checkInVisit(selected!.id, idempotencyKey),
    onSuccess: (visit) => {
      navigate(`/visits/${visit.id}`);
    },
    onError: (err) => {
      setCheckInFieldErrors(getFieldErrors(err));
      setCheckInError(getErrorMessage(err));
      if (getErrorStatus(err) === 409) {
        // Key was consumed by a different check-in; start fresh.
        setIdempotencyKey(newIdempotencyKey());
      }
    },
  });

  function handleCheckIn(event: FormEvent) {
    event.preventDefault();
    if (!selected || checkInMutation.isPending) {
      return;
    }
    setCheckInError(null);
    setCheckInFieldErrors({});
    checkInMutation.mutate();
  }

  const patientIdFieldError = checkInFieldErrors.patient_id?.[0];

  return (
    <main className="page">
      <h1>Patient check-in</h1>
      <p className="page__intro">
        Find the patient using an approved identifier, confirm the right record, then
        check in to open a visit.
      </p>

      <section aria-labelledby="find-patient-heading">
        <h2 id="find-patient-heading" tabIndex={-1}>1. Find patient</h2>

        <form onSubmit={handleSearch} noValidate>
          <fieldset className="field-group">
            <legend>Search by</legend>
            <div className="radio-row">
              <label>
                <input
                  type="radio"
                  name="search-mode"
                  value="patient_id"
                  checked={mode === 'patient_id'}
                  onChange={() => setMode('patient_id')}
                />{' '}
                Patient ID
              </label>
              <label>
                <input
                  type="radio"
                  name="search-mode"
                  value="visit_number"
                  checked={mode === 'visit_number'}
                  onChange={() => setMode('visit_number')}
                />{' '}
                Visit number
              </label>
              <label>
                <input
                  type="radio"
                  name="search-mode"
                  value="name_dob"
                  checked={mode === 'name_dob'}
                  onChange={() => setMode('name_dob')}
                />{' '}
                Name + date of birth
              </label>
            </div>
          </fieldset>

          {mode === 'patient_id' ? (
            <div className="field">
              <label htmlFor="search-patient-id">Patient ID</label>
              <input
                id="search-patient-id"
                type="number"
                min={1}
                inputMode="numeric"
                value={patientIdInput}
                onChange={(e) => setPatientIdInput(e.target.value)}
              />
            </div>
          ) : null}

          {mode === 'visit_number' ? (
            <div className="field">
              <label htmlFor="search-visit-number">Visit number</label>
              <input
                id="search-visit-number"
                type="text"
                value={visitNumberInput}
                onChange={(e) => setVisitNumberInput(e.target.value)}
              />
            </div>
          ) : null}

          {mode === 'name_dob' ? (
            <div className="field-row">
              <div className="field">
                <label htmlFor="search-first-name">First name</label>
                <input
                  id="search-first-name"
                  type="text"
                  value={firstNameInput}
                  onChange={(e) => setFirstNameInput(e.target.value)}
                />
              </div>
              <div className="field">
                <label htmlFor="search-last-name">Last name</label>
                <input
                  id="search-last-name"
                  type="text"
                  value={lastNameInput}
                  onChange={(e) => setLastNameInput(e.target.value)}
                />
              </div>
              <div className="field">
                <label htmlFor="search-dob">Date of birth</label>
                <input
                  id="search-dob"
                  type="date"
                  value={dobInput}
                  onChange={(e) => setDobInput(e.target.value)}
                />
              </div>
            </div>
          ) : null}

          <button type="submit" className="btn btn--primary" disabled={searching}>
            {searching ? 'Searching…' : 'Search'}
          </button>
        </form>

        {searchError ? (
          <div className="alert alert--error" role="alert">
            {searchError}
          </div>
        ) : null}

        {candidates !== null && candidates.length === 0 ? (
          <div className="alert" role="status">
            <p>No patient found for that search.</p>
            <button
              type="button"
              className="btn btn--secondary"
              onClick={() => setShowRegister(true)}
            >
              Register a new patient
            </button>
          </div>
        ) : null}

        {candidates !== null && candidates.length > 0 ? (
          <div>
            <h3>Search results — select the correct patient</h3>
            <ul className="candidate-list">
              {candidates.map((candidate) => (
                <li key={candidate.id}>
                  <button
                    type="button"
                    className="candidate"
                    onClick={() => selectPatient(candidate)}
                    aria-pressed={selected?.id === candidate.id}
                  >
                    <span className="candidate__name">{displayName(candidate)}</span>
                    <span className="candidate__meta">
                      Patient ID {candidate.id}
                      {candidate.date_of_birth ? ` · DOB ${candidate.date_of_birth}` : ''}
                      {candidate.contact_phone_last4
                        ? ` · Phone ending ${candidate.contact_phone_last4}`
                        : ''}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          </div>
        ) : null}

        {!showRegister ? (
          <p>
            <button
              type="button"
              className="btn btn--secondary"
              onClick={() => setShowRegister(true)}
            >
              Register a new patient
            </button>
          </p>
        ) : null}
      </section>

      {showRegister ? (
        <section aria-labelledby="register-heading">
          <h2 id="register-heading" tabIndex={-1}>Register new patient</h2>

          {registeredPatient ? (
            <div>
              <div className="alert alert--success" role="status">
                Registered patient ID {registeredPatient.id}:{' '}
                {displayName(registeredPatient)}.
              </div>
              {duplicateCandidates.length > 0 ? (
                <div className="alert" role="alert">
                  <p>
                    Possible duplicate records already exist. They were <strong>not</strong>{' '}
                    merged automatically. Review them below — select an existing record to
                    check that patient in instead, or continue with the newly registered
                    patient.
                  </p>
                  <ul className="candidate-list">
                    {duplicateCandidates.map((candidate) => (
                      <li key={candidate.id}>
                        <button
                          type="button"
                          className="candidate"
                          onClick={() => selectPatient(candidate)}
                          aria-pressed={selected?.id === candidate.id}
                        >
                          <span className="candidate__name">{displayName(candidate)}</span>
                          <span className="candidate__meta">
                            Patient ID {candidate.id}
                            {candidate.date_of_birth ? ` · DOB ${candidate.date_of_birth}` : ''}
                            {candidate.contact_phone_last4
                              ? ` · Phone ending ${candidate.contact_phone_last4}`
                              : ''}
                          </span>
                        </button>
                      </li>
                    ))}
                  </ul>
                </div>
              ) : null}
              <p>
                <button
                  type="button"
                  className="btn btn--primary"
                  onClick={() => selectPatient(registeredPatient)}
                  aria-pressed={selected?.id === registeredPatient.id}
                >
                  Check in the newly registered patient
                </button>
              </p>
            </div>
          ) : (
            <form onSubmit={handleRegister} noValidate>
              {regError ? (
                <div className="alert alert--error" role="alert">
                  {regError}
                </div>
              ) : null}
              <div className="field-row">
                <div className="field">
                  <label htmlFor="reg-first-name">First name</label>
                  <input
                    id="reg-first-name"
                    type="text"
                    value={regFirstName}
                    onChange={(e) => setRegFirstName(e.target.value)}
                    aria-describedby={regErrors.first_name ? 'reg-first-name-error' : undefined}
                  />
                  {regErrors.first_name ? (
                    <p className="field__error" id="reg-first-name-error">{regErrors.first_name[0]}</p>
                  ) : null}
                </div>
                <div className="field">
                  <label htmlFor="reg-last-name">Last name</label>
                  <input
                    id="reg-last-name"
                    type="text"
                    value={regLastName}
                    onChange={(e) => setRegLastName(e.target.value)}
                    aria-describedby={regErrors.last_name ? 'reg-last-name-error' : undefined}
                  />
                  {regErrors.last_name ? (
                    <p className="field__error" id="reg-last-name-error">{regErrors.last_name[0]}</p>
                  ) : null}
                </div>
                <div className="field">
                  <label htmlFor="reg-dob">Date of birth</label>
                  <input
                    id="reg-dob"
                    type="date"
                    value={regDob}
                    onChange={(e) => setRegDob(e.target.value)}
                    aria-describedby={regErrors.date_of_birth ? 'reg-dob-error' : undefined}
                  />
                  {regErrors.date_of_birth ? (
                    <p className="field__error" id="reg-dob-error">{regErrors.date_of_birth[0]}</p>
                  ) : null}
                </div>
              </div>
              <div className="field-row">
                <div className="field">
                  <label htmlFor="reg-sex">Sex</label>
                  <input
                    id="reg-sex"
                    type="text"
                    value={regSex}
                    onChange={(e) => setRegSex(e.target.value)}
                  />
                </div>
                <div className="field">
                  <label htmlFor="reg-phone">Contact phone</label>
                  <input
                    id="reg-phone"
                    type="tel"
                    value={regPhone}
                    onChange={(e) => setRegPhone(e.target.value)}
                    aria-describedby={regErrors.contact_phone ? 'reg-phone-error' : undefined}
                  />
                  {regErrors.contact_phone ? (
                    <p className="field__error" id="reg-phone-error">{regErrors.contact_phone[0]}</p>
                  ) : null}
                </div>
                <div className="field">
                  <label htmlFor="reg-email">Email</label>
                  <input
                    id="reg-email"
                    type="email"
                    value={regEmail}
                    onChange={(e) => setRegEmail(e.target.value)}
                    aria-describedby={regErrors.email ? 'reg-email-error' : undefined}
                  />
                  {regErrors.email ? (
                    <p className="field__error" id="reg-email-error">{regErrors.email[0]}</p>
                  ) : null}
                </div>
              </div>
              <div className="field">
                <label htmlFor="reg-address">Address</label>
                <textarea
                  id="reg-address"
                  rows={2}
                  value={regAddress}
                  onChange={(e) => setRegAddress(e.target.value)}
                />
              </div>
              <button type="submit" className="btn btn--primary">
                Register patient
              </button>
            </form>
          )}
        </section>
      ) : null}

      <section aria-labelledby="confirm-heading">
        <h2 id="confirm-heading" ref={confirmHeadingRef} tabIndex={-1}>
          2. Confirm check-in
        </h2>

        {selected ? (
          <form onSubmit={handleCheckIn} noValidate>
            <div className="confirm-box">
              <p className="confirm-box__patient">
                <strong>{displayName(selected)}</strong>
              </p>
              <p className="confirm-box__meta">
                Patient ID {selected.id}
                {selected.date_of_birth ? ` · Date of birth ${selected.date_of_birth}` : ''}
              </p>
              <p>Confirm this is the correct patient before checking in.</p>
            </div>

            {checkInError ? (
              <div className="alert alert--error" role="alert">
                {checkInError}
                {patientIdFieldError ? <p>{patientIdFieldError}</p> : null}
              </div>
            ) : null}

            <button
              type="submit"
              className="btn btn--primary btn--large"
              disabled={checkInMutation.isPending}
              aria-describedby={patientIdFieldError ? 'checkin-patient-error' : undefined}
            >
              {checkInMutation.isPending ? 'Checking in…' : 'Check in patient'}
            </button>
            {patientIdFieldError ? (
              <p className="field__error" id="checkin-patient-error">
                {patientIdFieldError}
              </p>
            ) : null}
          </form>
        ) : (
          <p className="muted">Select a patient above to confirm check-in.</p>
        )}
      </section>
    </main>
  );
}
