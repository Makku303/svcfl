<?php

namespace App\Modules\IdentityAccess\Enums;

/**
 * Auditable actions (B1-T3 identity/access; B3-T1 workflow changes).
 *
 * One case per domain event dispatched by ManageStaffAccountService,
 * plus the self-service password reset completed through the Laravel
 * password broker (Illuminate\Auth\Events\PasswordReset), plus one
 * case per sensitive workflow transition emitted by the B2-T2
 * workflow services (visits, orders, payments, specimens, results).
 * Values are persisted in audit_events.action and are the stable
 * vocabulary the auditor read endpoint filters on.
 */
enum AuditAction: string
{
    case StaffAccountCreated = 'staff_account.created';
    case StaffAccountActivated = 'staff_account.activated';
    case StaffAccountDeactivated = 'staff_account.deactivated';
    case StaffAccountSuspended = 'staff_account.suspended';
    case StaffAccountReactivated = 'staff_account.reactivated';
    case StaffRoleChanged = 'staff_account.role_changed';
    case PasswordRecoveryInitiated = 'password_recovery.initiated';
    case PasswordReset = 'password_reset.completed';

    // Authentication events (2026-12-15 standard): login success/failure
    // and logout. Details carry outcome + reason codes only — never the
    // submitted email or password — so failed-login auditing cannot
    // become an account-enumeration oracle.
    case AuthLoginSucceeded = 'auth.login_succeeded';
    case AuthLoginFailed = 'auth.login_failed';
    case AuthLoggedOut = 'auth.logged_out';

    // Visits (B3-T1; C1-T2 check-in)
    case VisitCheckedIn = 'visit.checked_in';
    case VisitStartedProgress = 'visit.started_progress';
    case VisitCompleted = 'visit.completed';
    case VisitCancelled = 'visit.cancelled';

    // Orders and work items (B3-T1)
    case OrderPlaced = 'order.placed';
    case OrderOverlapDecisionRecorded = 'order.overlap_decision_recorded';
    case OrderStartedProgress = 'order.started_progress';
    case OrderCompleted = 'order.completed';
    case OrderCancelled = 'order.cancelled';
    case OrderedExaminationCancelled = 'ordered_examination.cancelled';
    case OrderedExaminationStartedProgress = 'ordered_examination.started_progress';
    case OrderedExaminationCompleted = 'ordered_examination.completed';

    // Payments (B3-T1)
    case PaymentPosted = 'payment.posted';
    case PaymentRefunded = 'payment.refunded';
    case PaymentAdjusted = 'payment.adjusted';
    case PaymentReversed = 'payment.reversed';

    // Specimens (B3-T1)
    case SpecimenCreated = 'specimen.created';
    case SpecimenCollected = 'specimen.collected';
    case SpecimenReceived = 'specimen.received';
    case SpecimenRouted = 'specimen.routed';
    case SpecimenStartedProcessing = 'specimen.started_processing';
    case SpecimenCompleted = 'specimen.completed';
    case SpecimenRejected = 'specimen.rejected';
    case SpecimenRecollectionRequired = 'specimen.recollection_required';
    case SpecimenRecollected = 'specimen.recollected';
    case SpecimenLabelPrinted = 'specimen.label_printed';
    case SpecimenLabelPrintFailed = 'specimen.label_print_failed';

    // Results (B3-T1)
    case ResultEntered = 'result.entered';
    case ResultSubmittedForReview = 'result.submitted_for_review';
    case ResultChangesRequested = 'result.changes_requested';
    case ResultAuthorized = 'result.authorized';
    case ResultReleased = 'result.released';
    case ResultAmended = 'result.amended';
    case ResultDeliveryAttempted = 'result.delivery_attempted';
    case ResultDeliverySucceeded = 'result.delivery_succeeded';
    case ResultDeliveryFailed = 'result.delivery_failed';
    case ResultDeliveryRetryScheduled = 'result.delivery_retry_scheduled';

    // Patients (C1-T1): registration and authorized duplicate merge.
    // Details carry patient ids and the staff-supplied merge reason
    // only — never demographics (A1-D01, A1-D10).
    case PatientRegistered = 'patient.registered';
    case PatientMerged = 'patient.merged';

    // Legacy import (B3-T2): one event per completed real import run,
    // attributed to the importing staff member. Details carry the run
    // id and per-source counts only — never patient demographics.
    case LegacyImportCompleted = 'legacy_import.completed';

    // Catalog (C2-T1): examination/package administration, price
    // records, package versions, and deactivation. Details carry
    // codes, prices, and effective windows only — never patient data.
    case ExaminationCreated = 'examination.created';
    case ExaminationUpdated = 'examination.updated';
    case ExaminationPriceRecorded = 'examination.price_recorded';
    case ExaminationClinicalMetadataApproved = 'examination.clinical_metadata_approved';
    case ExaminationDeactivated = 'examination.deactivated';
    case ExaminationReactivated = 'examination.reactivated';
    case PackageCreated = 'package.created';
    case PackageUpdated = 'package.updated';
    case PackagePriceRecorded = 'package.price_recorded';
    case PackageVersionCreated = 'package.version_created';
    case PackageDeactivated = 'package.deactivated';
    case PackageReactivated = 'package.reactivated';

    // Legacy reconciliation and cutover (B3-T3): one event per
    // completed real reconciliation run, one per explicit sign-off of
    // its listed exceptions, and one per guarded rollback execution.
    // Details carry run ids, counts, and verdicts only — never patient
    // demographics or clinical values.
    case LegacyReconciliationCompleted = 'legacy_reconciliation.completed';
    case LegacyReconciliationSignedOff = 'legacy_reconciliation.signed_off';
    case LegacyImportRolledBack = 'legacy_import.rolled_back';

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return self::cases();
    }
}
