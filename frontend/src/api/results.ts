import { api } from './client';
import type { ResultEntry, ResultReview } from './types';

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

export async function listReviewableResults(): Promise<ResultEntry[]> {
  const { data } = await api.get<{ results: ResultEntry[] }>('/results');
  return data.results;
}

export async function getReviewableResult(resultId: number): Promise<ResultEntry> {
  const { data } = await api.get<{ result: ResultEntry }>(`/results/${resultId}`);
  return data.result;
}

export async function submitResultForReview(resultId: number): Promise<ResultEntry> {
  const { data } = await api.post<{ result: ResultEntry }>(
    `/results/${resultId}/submit-for-review`,
  );
  return data.result;
}

export async function requestResultChanges(
  resultId: number,
  reason: string,
): Promise<ResultEntry> {
  const { data } = await api.post<{ result: ResultEntry }>(
    `/results/${resultId}/request-changes`,
    { reason },
  );
  return data.result;
}

export async function authorizeResult(resultId: number): Promise<ResultEntry> {
  const { data } = await api.post<{ result: ResultEntry }>(
    `/results/${resultId}/authorize`,
  );
  return data.result;
}

export async function getResultReviews(resultId: number): Promise<ResultReview[]> {
  const { data } = await api.get<{ reviews: ResultReview[] }>(
    `/results/${resultId}/reviews`,
  );
  return data.reviews;
}
