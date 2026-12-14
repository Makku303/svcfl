<?php

namespace App\Modules\IdentityAccess\Enums;

/**
 * Versioned permission definitions for B1-T1.
 *
 * Every sensitive action named in A1-D01/D02/D04/D06/D09 and story B1 maps to
 * exactly one permission here. The seeder persists these values; the enum is
 * the source of truth so the matrix is reviewable in code review.
 */
enum PermissionName: string
{
    // IdentityAccess administration (administrator role only)
    case ManageStaffAccounts = 'manage_staff_accounts';
    case ManageRolesAndPermissions = 'manage_roles_and_permissions';
    case InitiatePasswordRecovery = 'initiate_password_recovery';
    case ReviewAccess = 'review_access';

    // PatientRegistry (A1-D01)
    case SearchPatients = 'search_patients';
    case RegisterPatients = 'register_patients';
    case UpdatePatientDemographics = 'update_patient_demographics';
    case MergePatients = 'merge_patients';

    // Visits / Orders (A1-D02)
    case CheckInVisits = 'check_in_visits';
    case PlaceOrders = 'place_orders';
    case ChangeOrders = 'change_orders';
    case CancelOrders = 'cancel_orders';

    // Orders / billing (A1-D04)
    case PostPayments = 'post_payments';
    case ReversePayments = 'reverse_payments';

    // Specimens (A1-D05)
    case CollectSpecimens = 'collect_specimens';
    case ReceiveSpecimens = 'receive_specimens';
    case RejectSpecimens = 'reject_specimens';
    case RecollectSpecimens = 'recollect_specimens';

    // Results (A1-D06) — entry, review, authorization, release and amendment
    // are distinct permissions so self-authorization can be prohibited in E2.
    case EnterResults = 'enter_results';
    case ReviewResults = 'review_results';
    case AuthorizeResults = 'authorize_results';
    case ReleaseResults = 'release_results';
    case AmendResults = 'amend_results';

    // Delivery (A1-D09)
    case DeliverResults = 'deliver_results';
    case RecordCriticalResultFollowUp = 'record_critical_result_follow_up';

    // Catalog (story B1: catalog administration)
    case ManageCatalog = 'manage_catalog';
    case EnableClinicalMetadata = 'enable_clinical_metadata';

    // Read-only oversight (A1-D10 periodic access review / audit visibility)
    case ViewAuditEvents = 'view_audit_events';
    case ViewOperationalReports = 'view_operational_reports';

    /**
     * Human-readable label for display and seeding.
     */
    public function label(): string
    {
        return match ($this) {
            self::ManageStaffAccounts => 'Manage staff accounts',
            self::ManageRolesAndPermissions => 'Manage roles and permissions',
            self::InitiatePasswordRecovery => 'Initiate password recovery',
            self::ReviewAccess => 'Review access',
            self::SearchPatients => 'Search patients',
            self::RegisterPatients => 'Register patients',
            self::UpdatePatientDemographics => 'Update patient demographics',
            self::MergePatients => 'Merge patients',
            self::CheckInVisits => 'Check in visits',
            self::PlaceOrders => 'Place orders',
            self::ChangeOrders => 'Change orders',
            self::CancelOrders => 'Cancel orders',
            self::PostPayments => 'Post payments',
            self::ReversePayments => 'Reverse payments',
            self::CollectSpecimens => 'Collect specimens',
            self::ReceiveSpecimens => 'Receive specimens',
            self::RejectSpecimens => 'Reject specimens',
            self::RecollectSpecimens => 'Recollect specimens',
            self::EnterResults => 'Enter results',
            self::ReviewResults => 'Review results',
            self::AuthorizeResults => 'Authorize results',
            self::ReleaseResults => 'Release results',
            self::AmendResults => 'Amend results',
            self::DeliverResults => 'Deliver results',
            self::RecordCriticalResultFollowUp => 'Record critical-result follow-up',
            self::ManageCatalog => 'Manage catalog',
            self::EnableClinicalMetadata => 'Enable clinical metadata',
            self::ViewAuditEvents => 'View audit events',
            self::ViewOperationalReports => 'View operational reports',
        };
    }

    /**
     * Permissions intentionally not assigned to any role yet.
     *
     * AmendResults is reserved: A1-D06 requires a distinct amendment
     * permission but does not name which roles may amend. Assigning it now
     * would invent clinic policy, so it stays unassigned (fail-closed)
     * until the laboratory director / quality lead decides eligibility.
     *
     * @return array<int, self>
     */
    public static function reserved(): array
    {
        return [self::AmendResults];
    }

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
