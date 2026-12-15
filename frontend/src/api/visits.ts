import { api } from './client';
import type { Visit } from './types';

interface VisitResponse {
  visit: Visit;
}

export async function checkInVisit(
  patientId: number,
  idempotencyKey: string,
): Promise<Visit> {
  const { data } = await api.post<VisitResponse>('/visits', {
    patient_id: patientId,
    idempotency_key: idempotencyKey,
  });
  return data.visit;
}

export async function getVisit(id: number | string): Promise<Visit> {
  const { data } = await api.get<VisitResponse>(`/visits/${id}`);
  return data.visit;
}
