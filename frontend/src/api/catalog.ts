import { api } from './client';
import type {
  ApproveClinicalMetadataPayload,
  CatalogPackage,
  CreateExaminationPayload,
  CreatePackagePayload,
  CreatePackageVersionPayload,
  Examination,
  PackageVersion,
  PriceRecord,
  RecordPricePayload,
  UpdateExaminationPayload,
  UpdatePackagePayload,
} from './types';

interface ExaminationResponse {
  examination: Examination;
}

interface ExaminationsResponse {
  data: Examination[];
}

interface PackageResponse {
  package: CatalogPackage;
}

interface PackagesResponse {
  data: CatalogPackage[];
}

interface PriceRecordResponse {
  price_record: PriceRecord;
}

interface PackageVersionResponse {
  version: PackageVersion;
}

export async function listExaminations(): Promise<Examination[]> {
  const { data } = await api.get<ExaminationsResponse>('/catalog/examinations');
  return data.data;
}

export async function createExamination(
  payload: CreateExaminationPayload,
): Promise<Examination> {
  const { data } = await api.post<ExaminationResponse>(
    '/catalog/examinations',
    payload,
  );
  return data.examination;
}

export async function getExamination(id: number): Promise<Examination> {
  const { data } = await api.get<ExaminationResponse>(
    `/catalog/examinations/${id}`,
  );
  return data.examination;
}

export async function updateExamination(
  id: number,
  payload: UpdateExaminationPayload,
): Promise<Examination> {
  const { data } = await api.put<ExaminationResponse>(
    `/catalog/examinations/${id}`,
    payload,
  );
  return data.examination;
}

export async function recordExaminationPrice(
  id: number,
  payload: RecordPricePayload,
): Promise<PriceRecord> {
  const { data } = await api.post<PriceRecordResponse>(
    `/catalog/examinations/${id}/prices`,
    payload,
  );
  return data.price_record;
}

export async function approveExaminationClinicalMetadata(
  id: number,
  payload: ApproveClinicalMetadataPayload,
): Promise<Examination> {
  const { data } = await api.post<ExaminationResponse>(
    `/catalog/examinations/${id}/clinical-metadata-approvals`,
    payload,
  );
  return data.examination;
}

export async function deactivateExamination(id: number): Promise<Examination> {
  const { data } = await api.post<ExaminationResponse>(
    `/catalog/examinations/${id}/deactivate`,
  );
  return data.examination;
}

export async function reactivateExamination(id: number): Promise<Examination> {
  const { data } = await api.post<ExaminationResponse>(
    `/catalog/examinations/${id}/reactivate`,
  );
  return data.examination;
}

export async function listPackages(): Promise<CatalogPackage[]> {
  const { data } = await api.get<PackagesResponse>('/catalog/packages');
  return data.data;
}

export async function createPackage(
  payload: CreatePackagePayload,
): Promise<CatalogPackage> {
  const { data } = await api.post<PackageResponse>('/catalog/packages', payload);
  return data.package;
}

export async function getPackage(id: number): Promise<CatalogPackage> {
  const { data } = await api.get<PackageResponse>(`/catalog/packages/${id}`);
  return data.package;
}

export async function updatePackage(
  id: number,
  payload: UpdatePackagePayload,
): Promise<CatalogPackage> {
  const { data } = await api.put<PackageResponse>(
    `/catalog/packages/${id}`,
    payload,
  );
  return data.package;
}

export async function recordPackagePrice(
  id: number,
  payload: RecordPricePayload,
): Promise<PriceRecord> {
  const { data } = await api.post<PriceRecordResponse>(
    `/catalog/packages/${id}/prices`,
    payload,
  );
  return data.price_record;
}

export async function createPackageVersion(
  id: number,
  payload: CreatePackageVersionPayload,
): Promise<PackageVersion> {
  const { data } = await api.post<PackageVersionResponse>(
    `/catalog/packages/${id}/versions`,
    payload,
  );
  return data.version;
}

export async function deactivatePackage(id: number): Promise<CatalogPackage> {
  const { data } = await api.post<PackageResponse>(
    `/catalog/packages/${id}/deactivate`,
  );
  return data.package;
}

export async function reactivatePackage(id: number): Promise<CatalogPackage> {
  const { data } = await api.post<PackageResponse>(
    `/catalog/packages/${id}/reactivate`,
  );
  return data.package;
}
