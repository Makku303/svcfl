<?php

namespace App\Modules\IdentityAccess\Enums;

/**
 * Versioned role definitions for B1-T1 (one primary role per staff account).
 *
 * The matrix in permissions() is the approved B1-T1 mapping derived from
 * A1-D01/D02/D04/D06/D09 and story B1. Where A1 does not name the eligible
 * role, the permission is left unassigned and recorded as an unresolved
 * policy decision in docs/B1-T1-STAFF-ROLES-AND-ACCOUNT-LIFECYCLE.md.
 */
enum RoleName: string
{
    case Administrator = 'administrator';
    case RegistrationLead = 'registration_lead';
    case RegistrationStaff = 'registration_staff';
    case Cashier = 'cashier';
    case CollectionStaff = 'collection_staff';
    case BenchStaff = 'bench_staff';
    case ResultReviewer = 'result_reviewer';
    case ResultAuthorizer = 'result_authorizer';
    case ResultReleaseStaff = 'result_release_staff';
    case CatalogAdministrator = 'catalog_administrator';
    case Auditor = 'auditor';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Administrator',
            self::RegistrationLead => 'Registration Lead',
            self::RegistrationStaff => 'Registration Staff',
            self::Cashier => 'Cashier',
            self::CollectionStaff => 'Collection Staff',
            self::BenchStaff => 'Bench Staff',
            self::ResultReviewer => 'Result Reviewer',
            self::ResultAuthorizer => 'Result Authorizer',
            self::ResultReleaseStaff => 'Result Release Staff',
            self::CatalogAdministrator => 'Catalog Administrator',
            self::Auditor => 'Auditor',
        };
    }

    /**
     * Permissions granted to this role by the B1-T1 matrix.
     *
     * Administrator intentionally receives NO clinical, cashier, collection,
     * result, or catalog permissions: account/role administration only, no
     * implicit superuser (confirmed design decision 3).
     *
     * @return array<int, PermissionName>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Administrator => [
                PermissionName::ManageStaffAccounts,
                PermissionName::ManageRolesAndPermissions,
                PermissionName::InitiatePasswordRecovery,
                PermissionName::ReviewAccess,
            ],
            self::RegistrationLead => [
                PermissionName::SearchPatients,
                PermissionName::RegisterPatients,
                PermissionName::UpdatePatientDemographics,
                PermissionName::MergePatients,
                PermissionName::CheckInVisits,
                PermissionName::PlaceOrders,
                PermissionName::ChangeOrders,
                PermissionName::CancelOrders,
            ],
            self::RegistrationStaff => [
                PermissionName::SearchPatients,
                PermissionName::RegisterPatients,
                PermissionName::UpdatePatientDemographics,
                PermissionName::CheckInVisits,
                PermissionName::PlaceOrders,
            ],
            self::Cashier => [
                PermissionName::PostPayments,
                PermissionName::ReversePayments,
            ],
            self::CollectionStaff => [
                PermissionName::CollectSpecimens,
                PermissionName::ReceiveSpecimens,
                PermissionName::RejectSpecimens,
                PermissionName::RecollectSpecimens,
            ],
            self::BenchStaff => [
                PermissionName::EnterResults,
            ],
            self::ResultReviewer => [
                PermissionName::ReviewResults,
            ],
            self::ResultAuthorizer => [
                PermissionName::AuthorizeResults,
            ],
            self::ResultReleaseStaff => [
                PermissionName::ReleaseResults,
                PermissionName::DeliverResults,
                PermissionName::RecordCriticalResultFollowUp,
            ],
            self::CatalogAdministrator => [
                PermissionName::ManageCatalog,
                PermissionName::EnableClinicalMetadata,
            ],
            self::Auditor => [
                PermissionName::ViewAuditEvents,
                PermissionName::ViewOperationalReports,
                PermissionName::ReviewAccess,
            ],
        };
    }

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
