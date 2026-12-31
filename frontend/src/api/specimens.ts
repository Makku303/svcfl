import { api } from './client';
import type { SpecimenWorklistItem } from './types';

export type SpecimenStatusFilter =
  | 'awaiting_collection'
  | 'collected'
  | 'received'
  | 'in_process'
  | 'completed'
  | 'rejected'
  | 'recollection_required';

export interface ConfirmSpecimenIdentityPayload {
  barcode_identifier: string;
  patient_id: number;
  visit_number: string;
  first_name?: string;
  last_name?: string;
  date_of_birth?: string;
  expected_status?: SpecimenStatusFilter;
  expected_updated_at?: string;
}

export async function getSpecimenWorklist(
  status: SpecimenStatusFilter,
  search?: string,
): Promise<SpecimenWorklistItem[]> {
  const { data } = await api.get<{ specimens: SpecimenWorklistItem[] }>(
    '/specimens/worklist',
    { params: { status, search: search?.trim() || undefined } },
  );
  return data.specimens;
}

export async function collectSpecimen(
  specimenId: number,
  payload: ConfirmSpecimenIdentityPayload,
): Promise<SpecimenWorklistItem> {
  const { data } = await api.post<{ specimen: SpecimenWorklistItem }>(
    `/specimens/${specimenId}/collect`,
    payload,
  );
  return data.specimen;
}

export async function receiveSpecimen(
  specimenId: number,
  payload: ConfirmSpecimenIdentityPayload,
): Promise<SpecimenWorklistItem> {
  const { data } = await api.post<{ specimen: SpecimenWorklistItem }>(
    `/specimens/${specimenId}/receive`,
    payload,
  );
  return data.specimen;
}

export async function recollectSpecimen(
  specimenId: number,
): Promise<SpecimenWorklistItem> {
  const { data } = await api.post<{ specimen: SpecimenWorklistItem }>(
    `/specimens/${specimenId}/recollect`,
    {},
  );
  return data.specimen;
}
