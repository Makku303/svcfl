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

export interface SpecimenWorklistItem {
  id: number;
  accession_number: string;
  barcode_identifier: string;
  specimen_type: string;
  status: 'awaiting_collection' | 'collected' | 'received' | 'in_process' | 'completed' | 'rejected' | 'recollection_required';
  status_label: string;
  collected_at: string | null;
  received_at: string | null;
  rejected_at: string | null;
  recollection_required_at: string | null;
  rejection_reason_code: string | null;
  rejection_reason_detail: string | null;
  updated_at: string | null;
  replacements?: Array<{
    id: number;
    accession_number: string;
    barcode_identifier: string;
    status: string;
  }>;
  patient: {
    id: number;
    first_name: string | null;
    last_name: string | null;
    date_of_birth: string | null;
  } | null;
  visit: {
    id: number;
    visit_number: string;
  } | null;
  examination: {
    id: number;
    description: string | null;
    specimen_type: string | null;
  } | null;
}

export interface ResultEntry {
  id: number;
  ordered_examination_id: number;
  value: string | null;
  unit: string | null;
  flag: string | null;
  validation_status: string;
  validation_flags: Array<{
    code: string;
    field: string;
    message: string;
  }>;
  metadata_missing: boolean;
  clinical_metadata_snapshot: Record<string, unknown>;
  metadata_snapshot_at?: string | null;
  status: string;
  entry_source: string;
  entered_by: {
    id: number;
    name: string;
  } | number | null;
  entered_at: string | null;
  authorized_by?: number | null;
  authorized_at?: string | null;
  reviewed_at?: string | null;
  ordered_examination?: {
    id: number;
    description_snapshot: string | null;
    examination: {
      id: number;
      code: string;
      name: string;
    } | null;
  } | null;
  reviews?: ResultReview[];
}

export interface ResultReview {
  id: number;
  reviewer_id: number;
  reviewer_name: string | null;
  decision: string;
  reason: string | null;
  reviewed_at: string | null;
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

// Catalog (C2-T1 API, C2-T2 screens). Shapes mirror
// backend/app/Modules/Catalog/Http/Resources/.

export interface PriceRecord {
  id: number;
  unit_price: string;
  effective_from: string | null;
  effective_to: string | null;
  recorded_by: number | null;
}

// Clinical metadata approval gate (C2-T3, A1-D07): the four gated
// fields and their per-field approval status.
export type GatedClinicalField =
  | 'specimen_type'
  | 'preparation_instructions'
  | 'reference_range'
  | 'critical_threshold';

export type ClinicalMetadataStatus =
  | 'not_recorded'
  | 'pending_review'
  | 'approved'
  | 'approval_expired';

export interface ClinicalMetadataApproval {
  id: number;
  field_name: GatedClinicalField;
  source: string;
  approver_id: number | null;
  approver_name: string | null;
  approver_role_label: string;
  effective_from: string | null;
  effective_to: string | null;
  created_at: string | null;
}

export interface ClinicalMetadataApprovalDetails {
  source: string;
  approver_role_label: string;
  effective_from: string | null;
  effective_to?: string | null;
}

export interface Examination {
  id: number;
  code: string;
  name: string;
  description: string | null;
  specimen_type: string | null;
  preparation_instructions: string | null;
  unit_price: string;
  price_at_now: string | null;
  is_orderable_now: boolean;
  unit: string | null;
  reference_range: string | null;
  critical_threshold: string | null;
  clinical_metadata_status: Record<GatedClinicalField, ClinicalMetadataStatus>;
  is_active: boolean;
  created_at: string | null;
  updated_at: string | null;
  price_records?: PriceRecord[];
  clinical_metadata_approvals?: ClinicalMetadataApproval[];
}

export interface PackageComponent {
  examination_id: number;
  examination_code: string | null;
  examination_name: string | null;
  quantity: number;
}

export interface PackageVersion {
  id: number;
  version_number: number;
  effective_from: string | null;
  effective_to: string | null;
  created_by: number | null;
  components: PackageComponent[];
}

export interface CatalogPackage {
  id: number;
  code: string;
  name: string;
  description: string | null;
  unit_price: string;
  price_at_now: string | null;
  is_orderable_now: boolean;
  is_active: boolean;
  effective_from: string | null;
  effective_to: string | null;
  created_at: string | null;
  updated_at: string | null;
  price_records?: PriceRecord[];
  versions?: PackageVersion[];
}

export interface PackageComponentPayload {
  examination_id: number;
  quantity?: number;
}

export interface CreateExaminationPayload {
  code: string;
  name: string;
  description?: string | null;
  specimen_type?: string | null;
  preparation_instructions?: string | null;
  unit_price: string;
  unit?: string | null;
  is_active?: boolean;
  effective_from?: string | null;
  reference_range?: string | null;
  critical_threshold?: string | null;
  clinical_metadata_approvals?: Partial<
    Record<GatedClinicalField, ClinicalMetadataApprovalDetails>
  >;
}

export interface UpdateExaminationPayload {
  code?: string;
  name?: string;
  description?: string | null;
  specimen_type?: string | null;
  preparation_instructions?: string | null;
  unit_price?: string;
  unit?: string | null;
  is_active?: boolean;
  reference_range?: string | null;
  critical_threshold?: string | null;
  clinical_metadata_approvals?: Partial<
    Record<GatedClinicalField, ClinicalMetadataApprovalDetails>
  >;
}

export interface ApproveClinicalMetadataPayload extends ClinicalMetadataApprovalDetails {
  field: GatedClinicalField;
}

export interface RecordPricePayload {
  unit_price: string;
  effective_from?: string | null;
  effective_to?: string | null;
}

export interface CreatePackagePayload {
  code: string;
  name: string;
  description?: string | null;
  unit_price: string;
  is_active?: boolean;
  effective_from?: string | null;
  effective_to?: string | null;
  version_effective_from?: string | null;
  version_effective_to?: string | null;
  components: PackageComponentPayload[];
}

export interface UpdatePackagePayload {
  code?: string;
  name?: string;
  description?: string | null;
  unit_price?: string;
  is_active?: boolean;
  effective_from?: string | null;
  effective_to?: string | null;
}

export interface CreatePackageVersionPayload {
  effective_from?: string | null;
  effective_to?: string | null;
  components: PackageComponentPayload[];
}

export interface BillingOrderItem {
  id: number;
  description_snapshot: string;
  quantity: number;
  line_total_snapshot: string;
  paid_amount: string;
  balance_due: string;
}

export interface PaymentAllocation {
  order_item_id: number;
  amount: string;
}

export interface BillingPayment {
  id: number;
  receipt_number?: string | null;
  method?: string | null;
  reference?: string | null;
  amount?: string | null;
  transaction_type?: string | null;
  status?: string | null;
  paid_at?: string | null;
  created_at?: string | null;
  allocations?: Array<{
    order_item_id?: number;
    description_snapshot?: string;
    amount?: string;
  }>;
  [key: string]: unknown;
}

export interface BillingOrder {
  order_number: string;
  status: string;
  items: BillingOrderItem[];
  totals: {
    charge_total: string;
    paid_total: string;
    balance_due: string;
  };
  payments: BillingPayment[];
}

export interface PaymentPostingPayload {
  idempotency_key: string;
  method: 'cash' | 'card';
  reference: string;
  allocations: PaymentAllocation[];
}

export interface PaymentAdjustmentPayload extends PaymentPostingPayload {
  reason: string;
}

export interface PaymentReversalPayload {
  reason: string;
  reference: string;
}

export interface PaymentReceipt {
  receipt_number?: string | null;
  order_number?: string | null;
  payment_id?: number | null;
  method?: string | null;
  reference?: string | null;
  amount?: string | null;
  status?: string | null;
  issued_at?: string | null;
  cashier_name?: string | null;
  items?: Array<{
    description?: string;
    quantity?: number;
    amount?: string;
  }>;
  [key: string]: unknown;
}
