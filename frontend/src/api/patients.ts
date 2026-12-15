import { api } from './client';
import type {
  PatientCandidate,
  PatientSearchParams,
  RegisterPatientPayload,
  RegisterPatientResponse,
} from './types';

export async function searchPatients(
  params: PatientSearchParams,
): Promise<PatientCandidate[]> {
  const { data } = await api.get<PatientCandidate[]>('/patients/search', {
    params,
  });
  return data;
}

export async function registerPatient(
  payload: RegisterPatientPayload,
): Promise<RegisterPatientResponse> {
  const { data } = await api.post<RegisterPatientResponse>('/patients', payload);
  return data;
}
