export interface User {
  id: number;
  name: string;
  email: string;
  role: string;
  account_status: string;
  permissions: string[];
  [key: string]: unknown;
}

export interface PatientCandidate {
  id: number;
  first_name: string | null;
  last_name: string | null;
  date_of_birth: string | null;
  contact_phone_last4: string | null;
}

export interface Patient {
  id: number;
  first_name: string | null;
  last_name: string | null;
  date_of_birth: string | null;
  sex: string | null;
  contact_phone: string | null;
  email: string | null;
  address: string | null;
  merged_into_patient_id: number | null;
  merged_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface VisitStatusHistoryEntry {
  id: number;
  status: string;
  status_label: string;
  actor_id: number | null;
  occurred_at: string | null;
  details: string | null;
}

export interface VisitPatientSummary {
  id: number;
  first_name: string | null;
  last_name: string | null;
  date_of_birth: string | null;
}

export interface Visit {
  id: number;
  visit_number: string;
  patient_id: number;
  patient: VisitPatientSummary;
  status: string;
  status_label: string;
  checked_in_at: string | null;
  registered_by: number | null;
  registered_by_name: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  cancellation_reason: string | null;
  created_at: string | null;
  updated_at: string | null;
  status_history?: VisitStatusHistoryEntry[];
}

export type SearchMode = 'patient_id' | 'visit_number' | 'name_dob';

export interface PatientSearchParams {
  patient_id?: number;
  visit_number?: string;
  first_name?: string;
  last_name?: string;
  date_of_birth?: string;
}

export interface RegisterPatientPayload {
  first_name?: string | null;
  last_name?: string | null;
  date_of_birth?: string | null;
  sex?: string | null;
  contact_phone?: string | null;
  email?: string | null;
  address?: string | null;
}

export interface RegisterPatientResponse {
  patient: Patient;
  candidates: PatientCandidate[];
}
