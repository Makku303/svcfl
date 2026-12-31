import { api } from './client';
import type { ResultEntry } from './types';

export interface EnterResultPayload {
  value: string;
  unit?: string | null;
  flag?: string | null;
}

export async function enterResult(
  orderedExaminationId: number,
  payload: EnterResultPayload,
): Promise<ResultEntry> {
  const { data } = await api.post<{ result: ResultEntry }>(
    `/ordered-examinations/${orderedExaminationId}/results`,
    payload,
  );
  return data.result;
}
