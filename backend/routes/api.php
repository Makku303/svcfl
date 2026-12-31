<?php

use App\Modules\Catalog\Http\Controllers\ExaminationController;
use App\Modules\Catalog\Http\Controllers\PackageController;
use App\Modules\IdentityAccess\Http\Controllers\AuditEventController;
use App\Modules\IdentityAccess\Http\Controllers\AuthController;
use App\Modules\IdentityAccess\Http\Controllers\StaffAccountController;
use App\Modules\Orders\Http\Controllers\OrderController;
use App\Modules\Orders\Http\Controllers\PaymentController;
use App\Modules\PatientRegistry\Http\Controllers\PatientController;
use App\Modules\Results\Http\Controllers\ResultController;
use App\Modules\Results\Http\Controllers\ResultDeliveryController;
use App\Modules\Specimens\Http\Controllers\SpecimenController;
use App\Modules\Visits\Http\Controllers\VisitController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', fn () => response()->json(['status' => 'ok']));

    // Authentication (Sanctum stateful / session transport, B1-T2).
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:login');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:password-reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware('throttle:password-reset');

    Route::middleware(['auth:sanctum', 'active_account'])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/user', [AuthController::class, 'user']);

        // Staff-account administration. Authorization is enforced
        // server-side by UserPolicy via ManageStaffAccountService.
        Route::get('/staff-accounts', [StaffAccountController::class, 'index']);
        Route::post('/staff-accounts', [StaffAccountController::class, 'store']);
        Route::get('/staff-accounts/{user}', [StaffAccountController::class, 'show']);
        Route::post('/staff-accounts/{user}/activate', [StaffAccountController::class, 'activate']);
        Route::post('/staff-accounts/{user}/deactivate', [StaffAccountController::class, 'deactivate']);
        Route::post('/staff-accounts/{user}/suspend', [StaffAccountController::class, 'suspend']);
        Route::post('/staff-accounts/{user}/reactivate', [StaffAccountController::class, 'reactivate']);
        Route::put('/staff-accounts/{user}/role', [StaffAccountController::class, 'changeRole']);
        Route::post('/staff-accounts/{user}/password-recovery', [StaffAccountController::class, 'initiatePasswordRecovery']);

        // Audit history (B1-T3): read-only, gated by view_audit_events.
        Route::get('/audit-events', [AuditEventController::class, 'index']);

        // Patient registry (C1-T1, A1-D01): search by approved
        // identifiers only, registration with duplicate-candidate
        // review, and authorized merge (registration lead only).
        // Authorization is enforced server-side by PatientPolicy via
        // ManagePatientRegistryService.
        Route::get('/patients/search', [PatientController::class, 'search']);
        Route::post('/patients', [PatientController::class, 'store']);
        Route::post('/patients/{patient}/merge', [PatientController::class, 'merge']);

        // Visit check-in and summary (C1-T2, A1-D02): transactional
        // creation with atomic YYYYMMDD-#### visit-number allocation
        // and idempotent replay. Authorization is enforced
        // server-side by VisitPolicy via ManageVisitWorkflowService.
        Route::post('/visits', [VisitController::class, 'store']);
        Route::get('/visits/{visit}', [VisitController::class, 'show']);

        // Billable order placement (C3-T1): order lines snapshot the
        // currently effective catalog prices and descriptions.
        Route::post('/orders', [OrderController::class, 'store']);

        // Cashier billing and payment transactions (C4-T2/C4-T3).
        // Authorization is enforced by PaymentPolicy through Gate in
        // ManagePaymentWorkflowService; payment state is independent
        // of collection and laboratory workflows.
        Route::get('/billing/orders', [PaymentController::class, 'billing']);
        Route::post('/orders/{order:order_number}/payments', [PaymentController::class, 'store']);
        Route::post('/payments/{payment}/reverse', [PaymentController::class, 'reverse']);
        Route::post('/payments/{payment}/refund', [PaymentController::class, 'refund']);
        Route::post('/payments/{payment}/adjustment', [PaymentController::class, 'adjust']);
        Route::get('/payments/{payment}/receipt', [PaymentController::class, 'receipt']);

        // Catalog administration (C2-T1): examinations and packages
        // are distinct, separately priced entries. Prices are
        // effective-dated records; package composition is versioned.
        // Authorization is enforced server-side by
        // ExaminationPolicy/PackagePolicy via ManageCatalogService
        // (manage_catalog for administration; manage_catalog or
        // place_orders for browsing). No delete endpoints:
        // deactivation is the retirement path.
        Route::get('/catalog/examinations', [ExaminationController::class, 'index']);
        Route::post('/catalog/examinations', [ExaminationController::class, 'store']);
        Route::get('/catalog/examinations/{examination}', [ExaminationController::class, 'show']);
        Route::put('/catalog/examinations/{examination}', [ExaminationController::class, 'update']);
        Route::post('/catalog/examinations/{examination}/prices', [ExaminationController::class, 'recordPrice']);
        Route::post('/catalog/examinations/{examination}/clinical-metadata-approvals', [ExaminationController::class, 'approveClinicalMetadata']);
        Route::post('/catalog/examinations/{examination}/deactivate', [ExaminationController::class, 'deactivate']);
        Route::post('/catalog/examinations/{examination}/reactivate', [ExaminationController::class, 'reactivate']);

        Route::get('/catalog/packages', [PackageController::class, 'index']);
        Route::post('/catalog/packages', [PackageController::class, 'store']);
        Route::get('/catalog/packages/{package}', [PackageController::class, 'show']);
        Route::put('/catalog/packages/{package}', [PackageController::class, 'update']);
        Route::post('/catalog/packages/{package}/prices', [PackageController::class, 'recordPrice']);
        Route::post('/catalog/packages/{package}/versions', [PackageController::class, 'storeVersion']);
        Route::post('/catalog/packages/{package}/deactivate', [PackageController::class, 'deactivate']);
        Route::post('/catalog/packages/{package}/reactivate', [PackageController::class, 'reactivate']);

        // Specimen labeling (D1-T2): opaque identifiers, printable
        // labels, and explicit print outcomes.
        Route::get('/specimens/worklist', [SpecimenController::class, 'worklist']);
        Route::post('/specimens/{specimen}/collect', [SpecimenController::class, 'collect']);
        Route::post('/specimens/{specimen}/receive', [SpecimenController::class, 'receive']);
        Route::post('/specimens/{specimen}/reject', [SpecimenController::class, 'reject']);
        Route::post('/specimens/{specimen}/recollection-required', [SpecimenController::class, 'requireRecollection']);
        Route::post('/specimens/{specimen}/recollect', [SpecimenController::class, 'recollect']);
        Route::get('/specimens/{specimen}/label', [SpecimenController::class, 'label']);
        Route::post('/specimens/{specimen}/label/print-outcome', [SpecimenController::class, 'recordPrintOutcome']);

        // Structured result entry (E1-T1). Provenance and clinical
        // metadata are set/snapshotted server-side; callers cannot supply
        // actor, timestamp, source, validation status or snapshot data.
        Route::post('/results', [ResultController::class, 'store']);
        Route::post('/ordered-examinations/{orderedExamination}/results', [ResultController::class, 'store']);
        Route::get('/results', [ResultController::class, 'index']);
        Route::get('/results/{result}', [ResultController::class, 'show']);
        Route::post('/results/{result}/submit-for-review', [ResultController::class, 'submitForReview']);
        Route::post('/results/{result}/request-changes', [ResultController::class, 'requestChanges']);
        Route::post('/results/{result}/authorize', [ResultController::class, 'authorize']);
        Route::get('/results/{result}/reviews', [ResultController::class, 'reviews']);
        Route::get('/results/{result}/deliveries', [ResultDeliveryController::class, 'index']);
        Route::post('/results/{result}/deliveries', [ResultDeliveryController::class, 'start']);
        Route::post('/results/{result}/deliveries/{attempt}/outcome', [ResultDeliveryController::class, 'outcome']);
        Route::post('/results/{result}/deliveries/{attempt}/retry', [ResultDeliveryController::class, 'retry']);
    });
});
