<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\ExaminationClinicalMetadataApproval;
use App\Modules\Catalog\Models\ExaminationPriceRecord;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\Catalog\Models\PackagePriceRecord;
use App\Modules\Catalog\Models\PackageVersion;
use App\Modules\Catalog\Policies\ExaminationPolicy;
use App\Modules\Catalog\Policies\PackagePolicy;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Catalog administration (C2-T1): examinations, packages, price
 * records, and package versions.
 *
 * Examinations and packages are distinct, separately priced catalog
 * entries (ARCHITECTURE section 6): an examination is individually
 * saleable; a package is a saleable bundle whose components resolve
 * into examination work items at order time (C3). Prices are
 * effective-dated records (examination_price_records /
 * package_price_records); the unit_price columns are the
 * current-price cache kept in sync here. Package composition is
 * versioned (package_versions + package_items.package_version_id)
 * with effective windows inside the package saleable window.
 *
 * Historical stability: this service never edits or deletes price
 * records, versions, or order snapshots. Orders copy description,
 * price, and component provenance at order time (C3), so catalog
 * edits here affect future orders only. Deactivation (not deletion)
 * is the retirement path: inactive or expired entries cannot be
 * newly ordered (isOrderableAt) while historical orders remain
 * readable.
 *
 * Clinical metadata gate (A1-D07, C2-T3): the four fields that
 * affect clinical interpretation/reporting (specimen_type,
 * preparation_instructions, reference_range, critical_threshold)
 * may only be entered or changed to a new non-empty value when the
 * actor holds enable_clinical_metadata and supplies approval
 * details (source, approver role label, effective window) for each
 * such field; the approval records are created in the same
 * transaction, bound to the exact value by sha256. Clearing a
 * gated field, or re-submitting its unchanged value, needs no new
 * approval. Values stored before this gate remain readable as
 * pending_review ("grandfather but review") until approved in
 * place via approveClinicalMetadata. No clinical values are ever
 * defaulted or seeded here. Note (2026-12-15 standard): self-
 * approval (recorder = approver) is prohibited for real values by
 * analogy to A1-D06, but examinations carry no entry-attribution
 * (entered_by) column, so recorder ≠ approver cannot yet be
 * enforced in code; entry + approval by one
 * enable_clinical_metadata holder under a recorded delegation
 * label remains the interim behavior until entry attribution
 * lands (C2 follow-up). See docs/C2-T3-CLINICAL-METADATA-GATE.md.
 *
 * Effective windows (2026-12-15 standard): overlapping price and
 * package-version windows are rejected at entry (422). Touching
 * boundaries (one window ending exactly when the next begins) do
 * not overlap. Read resolution (priceAt/currentVersionAt) keeps
 * the latest-effective_from fallback for legacy/imported rows.
 *
 * Authorization: manage_catalog via ExaminationPolicy/PackagePolicy
 * (catalog_administrator only, B1-T1). Browsing requires
 * manage_catalog or place_orders.
 *
 * Audit (B3-T1 pattern): every committed change emits an append-only
 * audit event inside the same transaction, carrying codes, prices,
 * and effective windows only — never patient data.
 */
class ManageCatalogService
{
    public function __construct(
        protected ExaminationPolicy $examinationPolicy,
        protected PackagePolicy $packagePolicy,
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * List examinations for an authorized viewer (C2-T1).
     *
     * @return Collection<int, Examination>
     */
    public function listExaminations(User $actor): Collection
    {
        $this->authorizeExaminationViewAny($actor);

        return Examination::query()
            ->with(['priceRecords', 'clinicalMetadataApprovals'])
            ->orderBy('code')
            ->get();
    }

    /**
     * Load one examination for an authorized viewer (C2-T1).
     */
    public function findExamination(User $actor, Examination $examination): Examination
    {
        if (! $this->examinationPolicy->view($actor, $examination)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $examination->load(['priceRecords', 'clinicalMetadataApprovals']);
    }

    /**
     * Create an examination with its initial price record (C2-T1).
     *
     * The initial price is recorded effective from $effectiveFrom
     * (default: now) and mirrored into the unit_price cache.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createExamination(User $actor, array $attributes): Examination
    {
        if (! $this->examinationPolicy->create($actor)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->guardExaminationCodeAvailable((string) $attributes['code']);
        $this->guardPriceNotNegative($attributes['unit_price'] ?? null, 'unit_price');

        // C2-T3 gate (A1-D07): any non-empty gated clinical value on
        // create needs enable_clinical_metadata plus approval
        // details for that field; nothing is written otherwise.
        $approvals = $this->guardClinicalMetadataGate($actor, null, $attributes);

        $effectiveFrom = $this->parseDateTime($attributes['effective_from'] ?? null) ?? now();

        return DB::transaction(function () use ($actor, $attributes, $effectiveFrom, $approvals) {
            $examination = Examination::query()->create([
                'code' => trim((string) $attributes['code']),
                'name' => trim((string) $attributes['name']),
                'description' => $attributes['description'] ?? null,
                'specimen_type' => $attributes['specimen_type'] ?? null,
                'preparation_instructions' => $attributes['preparation_instructions'] ?? null,
                'unit_price' => $attributes['unit_price'],
                'unit' => $attributes['unit'] ?? null,
                'reference_range' => $attributes['reference_range'] ?? null,
                'critical_threshold' => $attributes['critical_threshold'] ?? null,
                'is_active' => $attributes['is_active'] ?? true,
            ]);

            ExaminationPriceRecord::query()->create([
                'examination_id' => $examination->id,
                'unit_price' => $attributes['unit_price'],
                'effective_from' => $effectiveFrom,
                'effective_to' => null,
                'recorded_by' => $actor->id,
            ]);

            $this->auditRecorder->record($actor, AuditAction::ExaminationCreated, $examination, [
                'code' => $examination->code,
                'unit_price' => (string) $examination->unit_price,
                'effective_from' => $effectiveFrom->toISOString(),
            ]);

            foreach ($approvals as $field => $approval) {
                $this->recordClinicalMetadataApproval($actor, $examination, $field, (string) $examination->getAttribute($field), $approval);
            }

            return $examination->load(['priceRecords', 'clinicalMetadataApprovals']);
        });
    }

    /**
     * Update examination definition fields (C2-T1).
     *
     * Price changes go through recordExaminationPrice so the
     * effective-dated history stays append-only; a unit_price in
     * $attributes is recorded as a new price record effective now.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updateExamination(User $actor, Examination $examination, array $attributes): Examination
    {
        if (! $this->examinationPolicy->update($actor, $examination)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (isset($attributes['code'])) {
            $this->guardExaminationCodeAvailable((string) $attributes['code'], $examination->id);
        }

        if (array_key_exists('unit_price', $attributes)) {
            $this->guardPriceNotNegative($attributes['unit_price'], 'unit_price');
        }

        // C2-T3 gate (A1-D07): changing a gated clinical field to a
        // new non-empty value needs enable_clinical_metadata plus
        // approval details for that field; clearing a field or
        // re-submitting its unchanged value needs no new approval.
        $approvals = $this->guardClinicalMetadataGate($actor, $examination, $attributes);

        return DB::transaction(function () use ($actor, $examination, $attributes, $approvals) {
            $fields = [];

            foreach (['code', 'name', 'description', 'specimen_type', 'preparation_instructions', 'unit', 'reference_range', 'critical_threshold', 'is_active'] as $field) {
                if (array_key_exists($field, $attributes)) {
                    $fields[$field] = is_string($attributes[$field]) ? trim($attributes[$field]) : $attributes[$field];
                }
            }

            if ($fields !== []) {
                $examination->forceFill($fields)->save();
            }

            if (array_key_exists('unit_price', $attributes)) {
                $this->applyExaminationPrice($actor, $examination, $attributes['unit_price'], now());
            }

            $this->auditRecorder->record($actor, AuditAction::ExaminationUpdated, $examination, [
                'code' => $examination->code,
                'changed_fields' => array_keys($fields),
            ]);

            foreach ($approvals as $field => $approval) {
                $this->recordClinicalMetadataApproval($actor, $examination, $field, (string) $examination->getAttribute($field), $approval);
            }

            return $examination->refresh()->load(['priceRecords', 'clinicalMetadataApprovals']);
        });
    }

    /**
     * Approve the examination's current value for one gated
     * clinical metadata field (C2-T3, A1-D07).
     *
     * This is the "grandfather but review" path: a value stored
     * before the gate (or entered with approval) is approved in
     * place without changing it. The approval is bound to the
     * current value by sha256; editing the field later requires a
     * new approval for the new value. Requires the
     * enable_clinical_metadata permission — manage_catalog alone
     * never suffices.
     *
     * @param  array<string, mixed>  $approvalAttributes  source, approver_role_label, effective_from, effective_to
     */
    public function approveClinicalMetadata(User $actor, Examination $examination, string $field, array $approvalAttributes): ExaminationClinicalMetadataApproval
    {
        if (! $this->examinationPolicy->enableClinicalMetadata($actor, $examination)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! in_array($field, ExaminationClinicalMetadataApproval::GATED_FIELDS, true)) {
            throw ValidationException::withMessages([
                'field' => ['The selected clinical metadata field is not a gated field.'],
            ]);
        }

        $value = $examination->getAttribute($field);

        if ($value === null || trim((string) $value) === '') {
            throw ValidationException::withMessages([
                'field' => ['There is no current value to approve for this field.'],
            ]);
        }

        $approval = $this->normalizeClinicalMetadataApproval($approvalAttributes, 'clinical_metadata_approval');

        return DB::transaction(function () use ($actor, $examination, $field, $value, $approval) {
            return $this->recordClinicalMetadataApproval($actor, $examination, $field, (string) $value, $approval);
        });
    }

    /**
     * Record a new effective-dated examination price (C2-T1).
     *
     * Append-only: prior records are never edited. When the new
     * record is effective now (or in the past), the unit_price cache
     * is refreshed to the price applicable now.
     */
    public function recordExaminationPrice(User $actor, Examination $examination, mixed $unitPrice, mixed $effectiveFrom = null, mixed $effectiveTo = null): ExaminationPriceRecord
    {
        if (! $this->examinationPolicy->update($actor, $examination)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->guardPriceNotNegative($unitPrice, 'unit_price');
        $from = $this->parseDateTime($effectiveFrom) ?? now();
        $to = $this->parseDateTime($effectiveTo);
        $this->guardEffectiveWindow($from, $to, 'effective_from', 'effective_to');
        $this->guardNoOverlappingExaminationPriceWindow($examination, $from, $to);

        return DB::transaction(function () use ($actor, $examination, $unitPrice, $from, $to) {
            return $this->applyExaminationPrice($actor, $examination, $unitPrice, $from, $to);
        });
    }

    /**
     * Deactivate an examination so it cannot be newly ordered (C2-T1).
     *
     * Historical orders and their snapshots are untouched.
     */
    public function deactivateExamination(User $actor, Examination $examination): Examination
    {
        if (! $this->examinationPolicy->update($actor, $examination)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! $examination->is_active) {
            throw ValidationException::withMessages([
                'is_active' => ['Examination is already inactive.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $examination) {
            $examination->forceFill(['is_active' => false])->save();

            $this->auditRecorder->record($actor, AuditAction::ExaminationDeactivated, $examination, [
                'code' => $examination->code,
            ]);

            return $examination->refresh();
        });
    }

    /**
     * Reactivate a deactivated examination (C2-T1).
     */
    public function reactivateExamination(User $actor, Examination $examination): Examination
    {
        if (! $this->examinationPolicy->update($actor, $examination)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if ($examination->is_active) {
            throw ValidationException::withMessages([
                'is_active' => ['Examination is already active.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $examination) {
            $examination->forceFill(['is_active' => true])->save();

            $this->auditRecorder->record($actor, AuditAction::ExaminationReactivated, $examination, [
                'code' => $examination->code,
            ]);

            return $examination->refresh();
        });
    }

    /**
     * List packages for an authorized viewer (C2-T1).
     *
     * @return Collection<int, Package>
     */
    public function listPackages(User $actor): Collection
    {
        $this->authorizePackageViewAny($actor);

        return Package::query()
            ->with(['priceRecords', 'versions.packageItems.examination'])
            ->orderBy('code')
            ->get();
    }

    /**
     * Load one package for an authorized viewer (C2-T1).
     */
    public function findPackage(User $actor, Package $package): Package
    {
        if (! $this->packagePolicy->view($actor, $package)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        return $package->load(['priceRecords', 'versions.packageItems.examination']);
    }

    /**
     * Create a package with its initial price record and first
     * composition version (C2-T1).
     *
     * Components are validated before anything is written: at least
     * one component, each examination exists and is active, no
     * duplicate examination, positive quantities. The first version
     * (version_number 1) carries the components and inherits the
     * package saleable window unless explicit version bounds are
     * supplied.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $components
     */
    public function createPackage(User $actor, array $attributes, array $components): Package
    {
        if (! $this->packagePolicy->create($actor)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->guardPackageCodeAvailable((string) $attributes['code']);
        $this->guardPriceNotNegative($attributes['unit_price'] ?? null, 'unit_price');

        $effectiveFrom = $this->parseDateTime($attributes['effective_from'] ?? null);
        $effectiveTo = $this->parseDateTime($attributes['effective_to'] ?? null);
        $this->guardEffectiveWindow($effectiveFrom, $effectiveTo, 'effective_from', 'effective_to');

        $versionFrom = $this->parseDateTime($attributes['version_effective_from'] ?? null) ?? $effectiveFrom;
        $versionTo = $this->parseDateTime($attributes['version_effective_to'] ?? null) ?? $effectiveTo;
        $this->guardEffectiveWindow($versionFrom, $versionTo, 'version_effective_from', 'version_effective_to');
        $this->guardWindowWithinPackageWindow($versionFrom, $versionTo, $effectiveFrom, $effectiveTo);

        $resolvedComponents = $this->resolveComponents($components);

        $priceEffectiveFrom = $effectiveFrom ?? now();

        return DB::transaction(function () use ($actor, $attributes, $resolvedComponents, $effectiveFrom, $effectiveTo, $versionFrom, $versionTo, $priceEffectiveFrom) {
            $package = Package::query()->create([
                'code' => trim((string) $attributes['code']),
                'name' => trim((string) $attributes['name']),
                'description' => $attributes['description'] ?? null,
                'unit_price' => $attributes['unit_price'],
                'is_active' => $attributes['is_active'] ?? true,
                'effective_from' => $effectiveFrom,
                'effective_to' => $effectiveTo,
            ]);

            PackagePriceRecord::query()->create([
                'package_id' => $package->id,
                'unit_price' => $attributes['unit_price'],
                'effective_from' => $priceEffectiveFrom,
                'effective_to' => null,
                'recorded_by' => $actor->id,
            ]);

            $version = PackageVersion::query()->create([
                'package_id' => $package->id,
                'version_number' => 1,
                'effective_from' => $versionFrom,
                'effective_to' => $versionTo,
                'created_by' => $actor->id,
            ]);

            foreach ($resolvedComponents as $component) {
                PackageItem::query()->create([
                    'package_id' => $package->id,
                    'package_version_id' => $version->id,
                    'examination_id' => $component['examination']->id,
                    'quantity' => $component['quantity'],
                ]);
            }

            $this->auditRecorder->record($actor, AuditAction::PackageCreated, $package, [
                'code' => $package->code,
                'unit_price' => (string) $package->unit_price,
                'effective_from' => $effectiveFrom?->toISOString(),
                'effective_to' => $effectiveTo?->toISOString(),
                'version_number' => $version->version_number,
                'component_examination_ids' => array_map(fn (array $c) => $c['examination']->id, $resolvedComponents),
            ]);

            return $package->refresh()->load(['priceRecords', 'versions.packageItems.examination']);
        });
    }

    /**
     * Update package definition fields (C2-T1).
     *
     * Composition changes go through createPackageVersion (a new
     * version) and price changes through recordPackagePrice, so
     * historical versions and prices stay intact.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function updatePackage(User $actor, Package $package, array $attributes): Package
    {
        if (! $this->packagePolicy->update($actor, $package)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (isset($attributes['code'])) {
            $this->guardPackageCodeAvailable((string) $attributes['code'], $package->id);
        }

        if (array_key_exists('unit_price', $attributes)) {
            $this->guardPriceNotNegative($attributes['unit_price'], 'unit_price');
        }

        $newFrom = array_key_exists('effective_from', $attributes)
            ? $this->parseDateTime($attributes['effective_from'])
            : $package->effective_from;
        $newTo = array_key_exists('effective_to', $attributes)
            ? $this->parseDateTime($attributes['effective_to'])
            : $package->effective_to;
        $this->guardEffectiveWindow($newFrom, $newTo, 'effective_from', 'effective_to');

        return DB::transaction(function () use ($actor, $package, $attributes, $newFrom, $newTo) {
            $fields = [];

            foreach (['code', 'name', 'description', 'is_active'] as $field) {
                if (array_key_exists($field, $attributes)) {
                    $fields[$field] = is_string($attributes[$field]) ? trim($attributes[$field]) : $attributes[$field];
                }
            }

            if (array_key_exists('effective_from', $attributes)) {
                $fields['effective_from'] = $newFrom;
            }

            if (array_key_exists('effective_to', $attributes)) {
                $fields['effective_to'] = $newTo;
            }

            if ($fields !== []) {
                $package->forceFill($fields)->save();
            }

            if (array_key_exists('unit_price', $attributes)) {
                $this->applyPackagePrice($actor, $package, $attributes['unit_price'], now());
            }

            $this->auditRecorder->record($actor, AuditAction::PackageUpdated, $package, [
                'code' => $package->code,
                'changed_fields' => array_keys($fields),
            ]);

            return $package->refresh()->load(['priceRecords', 'versions.packageItems.examination']);
        });
    }

    /**
     * Record a new effective-dated package price (C2-T1).
     *
     * Append-only: prior records are never edited. When the new
     * record is effective now (or in the past), the unit_price cache
     * is refreshed to the price applicable now.
     */
    public function recordPackagePrice(User $actor, Package $package, mixed $unitPrice, mixed $effectiveFrom = null, mixed $effectiveTo = null): PackagePriceRecord
    {
        if (! $this->packagePolicy->update($actor, $package)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $this->guardPriceNotNegative($unitPrice, 'unit_price');
        $from = $this->parseDateTime($effectiveFrom) ?? now();
        $to = $this->parseDateTime($effectiveTo);
        $this->guardEffectiveWindow($from, $to, 'effective_from', 'effective_to');
        $this->guardNoOverlappingPackagePriceWindow($package, $from, $to);

        return DB::transaction(function () use ($actor, $package, $unitPrice, $from, $to) {
            return $this->applyPackagePrice($actor, $package, $unitPrice, $from, $to);
        });
    }

    /**
     * Create a new composition version for a package (C2-T1).
     *
     * The new version_number is one past the highest existing
     * version. Components are validated exactly as on creation.
     * Prior versions and their components are never edited, so
     * orders that resolved an earlier version keep their meaning.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @param  array<string, mixed>  $window
     */
    public function createPackageVersion(User $actor, Package $package, array $components, array $window = []): PackageVersion
    {
        if (! $this->packagePolicy->update($actor, $package)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $from = $this->parseDateTime($window['effective_from'] ?? null);
        $to = $this->parseDateTime($window['effective_to'] ?? null);
        $this->guardEffectiveWindow($from, $to, 'effective_from', 'effective_to');
        $this->guardWindowWithinPackageWindow($from, $to, $package->effective_from, $package->effective_to);
        $this->guardNoOverlappingPackageVersionWindow($package, $from, $to);

        $resolvedComponents = $this->resolveComponents($components);

        return DB::transaction(function () use ($actor, $package, $resolvedComponents, $from, $to) {
            $versionNumber = ((int) $package->versions()->max('version_number')) + 1;

            $version = PackageVersion::query()->create([
                'package_id' => $package->id,
                'version_number' => $versionNumber,
                'effective_from' => $from,
                'effective_to' => $to,
                'created_by' => $actor->id,
            ]);

            foreach ($resolvedComponents as $component) {
                PackageItem::query()->create([
                    'package_id' => $package->id,
                    'package_version_id' => $version->id,
                    'examination_id' => $component['examination']->id,
                    'quantity' => $component['quantity'],
                ]);
            }

            $this->auditRecorder->record($actor, AuditAction::PackageVersionCreated, $version, [
                'package_code' => $package->code,
                'version_number' => $version->version_number,
                'effective_from' => $from?->toISOString(),
                'effective_to' => $to?->toISOString(),
                'component_examination_ids' => array_map(fn (array $c) => $c['examination']->id, $resolvedComponents),
            ]);

            return $version->load('packageItems.examination');
        });
    }

    /**
     * Deactivate a package so it cannot be newly ordered (C2-T1).
     *
     * Historical orders and their snapshots are untouched.
     */
    public function deactivatePackage(User $actor, Package $package): Package
    {
        if (! $this->packagePolicy->update($actor, $package)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! $package->is_active) {
            throw ValidationException::withMessages([
                'is_active' => ['Package is already inactive.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $package) {
            $package->forceFill(['is_active' => false])->save();

            $this->auditRecorder->record($actor, AuditAction::PackageDeactivated, $package, [
                'code' => $package->code,
            ]);

            return $package->refresh();
        });
    }

    /**
     * Reactivate a deactivated package (C2-T1).
     */
    public function reactivatePackage(User $actor, Package $package): Package
    {
        if (! $this->packagePolicy->update($actor, $package)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if ($package->is_active) {
            throw ValidationException::withMessages([
                'is_active' => ['Package is already active.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $package) {
            $package->forceFill(['is_active' => true])->save();

            $this->auditRecorder->record($actor, AuditAction::PackageReactivated, $package, [
                'code' => $package->code,
            ]);

            return $package->refresh();
        });
    }

    /**
     * Persist an examination price record and refresh the cache when
     * the record is effective now. Caller must hold a transaction.
     */
    protected function applyExaminationPrice(User $actor, Examination $examination, mixed $unitPrice, \DateTimeInterface $from, ?\DateTimeInterface $to = null): ExaminationPriceRecord
    {
        $record = ExaminationPriceRecord::query()->create([
            'examination_id' => $examination->id,
            'unit_price' => $unitPrice,
            'effective_from' => $from,
            'effective_to' => $to,
            'recorded_by' => $actor->id,
        ]);

        if ($from <= now() && ($to === null || $to > now())) {
            $examination->forceFill(['unit_price' => $unitPrice])->save();
        }

        $this->auditRecorder->record($actor, AuditAction::ExaminationPriceRecorded, $record, [
            'examination_code' => $examination->code,
            'unit_price' => (string) $unitPrice,
            'effective_from' => Carbon::instance(\DateTimeImmutable::createFromInterface($from))->toISOString(),
            'effective_to' => $to !== null ? Carbon::instance(\DateTimeImmutable::createFromInterface($to))->toISOString() : null,
        ]);

        return $record;
    }

    /**
     * Persist a package price record and refresh the cache when the
     * record is effective now. Caller must hold a transaction.
     */
    protected function applyPackagePrice(User $actor, Package $package, mixed $unitPrice, \DateTimeInterface $from, ?\DateTimeInterface $to = null): PackagePriceRecord
    {
        $record = PackagePriceRecord::query()->create([
            'package_id' => $package->id,
            'unit_price' => $unitPrice,
            'effective_from' => $from,
            'effective_to' => $to,
            'recorded_by' => $actor->id,
        ]);

        if ($from <= now() && ($to === null || $to > now())) {
            $package->forceFill(['unit_price' => $unitPrice])->save();
        }

        $this->auditRecorder->record($actor, AuditAction::PackagePriceRecorded, $record, [
            'package_code' => $package->code,
            'unit_price' => (string) $unitPrice,
            'effective_from' => Carbon::instance(\DateTimeImmutable::createFromInterface($from))->toISOString(),
            'effective_to' => $to !== null ? Carbon::instance(\DateTimeImmutable::createFromInterface($to))->toISOString() : null,
        ]);

        return $record;
    }

    /**
     * Validate and resolve package components (C2-T1).
     *
     * Rejects: empty composition, duplicate examination, unknown
     * examination, inactive examination, non-positive quantity.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array<int, array{examination: Examination, quantity: int}>
     */
    protected function resolveComponents(array $components): array
    {
        if ($components === []) {
            throw ValidationException::withMessages([
                'components' => ['A package must include at least one component examination.'],
            ]);
        }

        $resolved = [];
        $seen = [];

        foreach ($components as $index => $component) {
            $examinationId = $component['examination_id'] ?? null;
            $quantity = $component['quantity'] ?? 1;

            if (! is_numeric($quantity) || (int) $quantity < 1) {
                throw ValidationException::withMessages([
                    "components.{$index}.quantity" => ['Component quantity must be a positive integer.'],
                ]);
            }

            if ($examinationId === null || $examinationId === '') {
                throw ValidationException::withMessages([
                    "components.{$index}.examination_id" => ['A component examination is required.'],
                ]);
            }

            if (isset($seen[(int) $examinationId])) {
                throw ValidationException::withMessages([
                    "components.{$index}.examination_id" => ['The same examination cannot be listed twice in one package version.'],
                ]);
            }

            $seen[(int) $examinationId] = true;

            $examination = Examination::query()->find($examinationId);

            if ($examination === null) {
                throw ValidationException::withMessages([
                    "components.{$index}.examination_id" => ['The selected component examination does not exist.'],
                ]);
            }

            if (! $examination->is_active) {
                throw ValidationException::withMessages([
                    "components.{$index}.examination_id" => ['An inactive examination cannot be added to a package.'],
                ]);
            }

            $resolved[] = ['examination' => $examination, 'quantity' => (int) $quantity];
        }

        return $resolved;
    }

    /**
     * Enforce the C2-T3 clinical metadata gate (A1-D07) for a
     * create ($examination null) or update payload.
     *
     * A gated field being set to a non-empty value that differs
     * from the currently stored value (on create: any non-empty
     * gated value) requires the actor to hold
     * enable_clinical_metadata AND to supply approval details for
     * that field under clinical_metadata_approvals.{field}.
     * Clearing a gated field (null/empty) is always allowed, as is
     * re-submitting its unchanged value. Throws a field-level
     * ValidationException before anything is written.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, array{source: string, approver_role_label: string, effective_from: Carbon, effective_to: ?Carbon}>
     *                                                                                                                          Normalized approval details keyed by gated field.
     */
    protected function guardClinicalMetadataGate(User $actor, ?Examination $examination, array $attributes): array
    {
        $supplied = $attributes['clinical_metadata_approvals'] ?? null;
        $supplied = is_array($supplied) ? $supplied : [];

        $errors = [];
        $approvals = [];

        foreach (ExaminationClinicalMetadataApproval::GATED_FIELDS as $field) {
            if (! array_key_exists($field, $attributes)) {
                continue;
            }

            $newValue = $attributes[$field];

            // Clearing a gated field is always allowed.
            if ($newValue === null || (is_string($newValue) && trim($newValue) === '')) {
                continue;
            }

            $currentValue = $examination?->getAttribute($field);

            // Re-submitting the unchanged value is a no-op: no new
            // approval is required (and none is recorded).
            if ($currentValue !== null && trim((string) $currentValue) === trim((string) $newValue)) {
                continue;
            }

            if (! $this->examinationPolicy->enableClinicalMetadata($actor, $examination ?? new Examination)) {
                $errors[$field] = ['This clinical metadata value requires the enable_clinical_metadata permission to enter or change.'];

                continue;
            }

            $details = $supplied[$field] ?? null;

            if (! is_array($details)) {
                $errors[$field] = ['Approval details (source, approver role label, and effective dates) are required to enter or change this clinical metadata value.'];

                continue;
            }

            try {
                $approvals[$field] = $this->normalizeClinicalMetadataApproval($details, "clinical_metadata_approvals.{$field}");
            } catch (ValidationException $exception) {
                $errors = array_merge($errors, $exception->errors());
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $approvals;
    }

    /**
     * Validate and normalize one approval detail set (C2-T3):
     * source and approver role label are required non-empty
     * strings, effective_from is required, effective_to is
     * optional and must be after effective_from. $keyPrefix is the
     * validation key prefix (nested payload key, or the standalone
     * approve endpoint's key).
     *
     * @param  array<string, mixed>  $details
     * @return array{source: string, approver_role_label: string, effective_from: Carbon, effective_to: ?Carbon}
     */
    protected function normalizeClinicalMetadataApproval(array $details, string $keyPrefix): array
    {
        $errors = [];

        $source = isset($details['source']) && is_string($details['source']) ? trim($details['source']) : '';

        if ($source === '') {
            $errors["{$keyPrefix}.source"] = ['An approval source is required.'];
        }

        $roleLabel = isset($details['approver_role_label']) && is_string($details['approver_role_label']) ? trim($details['approver_role_label']) : '';

        if ($roleLabel === '') {
            $errors["{$keyPrefix}.approver_role_label"] = ['An approver role label is required.'];
        } elseif (! in_array($roleLabel, ExaminationClinicalMetadataApproval::APPROVER_ROLE_LABELS, true)) {
            $errors["{$keyPrefix}.approver_role_label"] = ['The approver role label must be one of: '.implode(', ', ExaminationClinicalMetadataApproval::APPROVER_ROLE_LABELS).'.'];
        }

        $from = $this->parseDateTime($details['effective_from'] ?? null);

        if ($from === null) {
            $errors["{$keyPrefix}.effective_from"] = ['An approval effective start date is required.'];
        }

        $to = $this->parseDateTime($details['effective_to'] ?? null);

        if ($from !== null && $to !== null && $to <= $from) {
            $errors["{$keyPrefix}.effective_to"] = ['The approval effective end must be after the effective start.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'source' => $source,
            'approver_role_label' => $roleLabel,
            'effective_from' => $from,
            'effective_to' => $to,
        ];
    }

    /**
     * Persist one clinical metadata approval bound to $value and
     * audit it. Caller must hold a transaction. Audit details
     * carry the field, source, approver role label, effective
     * window, and a short value-hash prefix only — never the
     * clinical value itself.
     *
     * @param  array{source: string, approver_role_label: string, effective_from: Carbon, effective_to: ?Carbon}  $approval
     */
    protected function recordClinicalMetadataApproval(User $actor, Examination $examination, string $field, string $value, array $approval): ExaminationClinicalMetadataApproval
    {
        $record = ExaminationClinicalMetadataApproval::query()->create([
            'examination_id' => $examination->id,
            'field_name' => $field,
            'value_hash' => ExaminationClinicalMetadataApproval::hashValue($value),
            'source' => $approval['source'],
            'approver_id' => $actor->id,
            'approver_role_label' => $approval['approver_role_label'],
            'effective_from' => $approval['effective_from'],
            'effective_to' => $approval['effective_to'],
        ]);

        $this->auditRecorder->record($actor, AuditAction::ExaminationClinicalMetadataApproved, $examination, [
            'examination_code' => $examination->code,
            'field' => $field,
            'value_hash_prefix' => substr($record->value_hash, 0, 12),
            'source' => $record->source,
            'approver_role_label' => $record->approver_role_label,
            'effective_from' => $record->effective_from?->toISOString(),
            'effective_to' => $record->effective_to?->toISOString(),
        ]);

        return $record;
    }

    protected function guardExaminationCodeAvailable(string $code, ?int $ignoreId = null): void
    {
        $exists = Examination::query()
            ->where('code', trim($code))
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'code' => ['An examination with this code already exists.'],
            ]);
        }
    }

    protected function guardPackageCodeAvailable(string $code, ?int $ignoreId = null): void
    {
        $exists = Package::query()
            ->where('code', trim($code))
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'code' => ['A package with this code already exists.'],
            ]);
        }
    }

    protected function guardPriceNotNegative(mixed $price, string $field): void
    {
        if ($price !== null && is_numeric($price) && (float) $price < 0) {
            throw ValidationException::withMessages([
                $field => ['Price must not be negative.'],
            ]);
        }
    }

    protected function guardEffectiveWindow(?\DateTimeInterface $from, ?\DateTimeInterface $to, string $fromField, string $toField): void
    {
        if ($from !== null && $to !== null && $to <= $from) {
            throw ValidationException::withMessages([
                $toField => ['The effective end must be after the effective start.'],
            ]);
        }
    }

    /**
     * Reject a new examination price window that overlaps an
     * existing record (2026-12-15 standard). Windows are half-open
     * [from, to): touching boundaries do not overlap; a null bound
     * is open-ended on that side.
     */
    protected function guardNoOverlappingExaminationPriceWindow(Examination $examination, \DateTimeInterface $from, ?\DateTimeInterface $to): void
    {
        $overlaps = ExaminationPriceRecord::query()
            ->where('examination_id', $examination->id)
            ->where(function ($query) use ($from, $to) {
                $query->where('effective_from', '<', $to ?? '9999-12-31 23:59:59')
                    ->where(function ($inner) use ($from) {
                        $inner->whereNull('effective_to')
                            ->orWhere('effective_to', '>', $from);
                    });
            })
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages([
                'effective_from' => ['The price effective window overlaps an existing price record. Close the prior window or choose a non-overlapping window.'],
            ]);
        }
    }

    /**
     * Reject a new package price window that overlaps an existing
     * record (2026-12-15 standard). See the examination guard.
     */
    protected function guardNoOverlappingPackagePriceWindow(Package $package, \DateTimeInterface $from, ?\DateTimeInterface $to): void
    {
        $overlaps = PackagePriceRecord::query()
            ->where('package_id', $package->id)
            ->where(function ($query) use ($from, $to) {
                $query->where('effective_from', '<', $to ?? '9999-12-31 23:59:59')
                    ->where(function ($inner) use ($from) {
                        $inner->whereNull('effective_to')
                            ->orWhere('effective_to', '>', $from);
                    });
            })
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages([
                'effective_from' => ['The price effective window overlaps an existing price record. Close the prior window or choose a non-overlapping window.'],
            ]);
        }
    }

    /**
     * Reject a new package version window that overlaps an existing
     * version (2026-12-15 standard). Open-ended windows (null
     * bounds) overlap everything on that side, so a new version
     * after an open-ended version must first close it — versions
     * are append-only, so in practice the new window starts after
     * the prior window's end.
     */
    protected function guardNoOverlappingPackageVersionWindow(Package $package, ?\DateTimeInterface $from, ?\DateTimeInterface $to): void
    {
        $overlaps = PackageVersion::query()
            ->where('package_id', $package->id)
            ->where(function ($query) use ($from, $to) {
                $query->where(function ($inner) use ($to) {
                    if ($to === null) {
                        $inner->whereNotNull('effective_from');
                    } else {
                        $inner->whereNull('effective_from')
                            ->orWhere('effective_from', '<', $to);
                    }
                })
                    ->where(function ($inner) use ($from) {
                        if ($from === null) {
                            $inner->whereNotNull('effective_to');
                        } else {
                            $inner->whereNull('effective_to')
                                ->orWhere('effective_to', '>', $from);
                        }
                    });
            })
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages([
                'effective_from' => ['The version effective window overlaps an existing package version. Choose a non-overlapping window.'],
            ]);
        }
    }

    protected function guardWindowWithinPackageWindow(
        ?\DateTimeInterface $from,
        ?\DateTimeInterface $to,
        ?\DateTimeInterface $packageFrom,
        ?\DateTimeInterface $packageTo,
    ): void {
        if ($packageFrom !== null && $from !== null && $from < $packageFrom) {
            throw ValidationException::withMessages([
                'effective_from' => ['The version effective start must not be before the package effective start.'],
            ]);
        }

        if ($packageTo !== null && $to !== null && $to > $packageTo) {
            throw ValidationException::withMessages([
                'effective_to' => ['The version effective end must not be after the package effective end.'],
            ]);
        }
    }

    protected function parseDateTime(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance(\DateTimeImmutable::createFromInterface($value));
        }

        return Carbon::parse((string) $value);
    }

    protected function authorizeExaminationViewAny(User $actor): void
    {
        if (! $this->examinationPolicy->viewAny($actor)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }

    protected function authorizePackageViewAny(User $actor): void
    {
        if (! $this->packagePolicy->viewAny($actor)) {
            throw new AuthorizationException('This action is unauthorized.');
        }
    }
}
