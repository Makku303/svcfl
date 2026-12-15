<?php

namespace App\Modules\Operations\Services;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Operations\Models\LegacyImportRecord;
use App\Modules\Operations\Models\LegacyImportRun;
use App\Modules\Orders\Enums\OrderedExaminationStatus;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Enums\VisitStatus;
use App\Modules\Visits\Models\Visit;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Legacy record import (B3-T2, A1-D13).
 *
 * Reads the legacy snapshot database through the `legacy` connection
 * (SELECTs only) and migrates catalog rows and diagnostics intakes
 * into the normalized LIS entities. The mapping, unsupported cases,
 * and idempotency design are documented in
 * docs/B3-T2-LEGACY-RECORD-MAPPING-AND-IMPORT.md.
 *
 * Guarantees:
 * - Repeatable and idempotent: each source record is keyed by
 *   (source_table, source_key) in legacy_import_records; reruns skip
 *   imported records and additively retry exception rows. Target
 *   operational identifiers are deterministic LEGACY-* values derived
 *   from the legacy source id, disjoint from live numbering (A1-D02).
 * - Per-record transactions: a failure rolls back only that record;
 *   previously imported records stay imported and attributable.
 * - Dry runs run the full mapping/validation pipeline and report
 *   exceptions while writing no target records (only the run row).
 * - Legacy `users` and `results` are inventoried and reported, never
 *   imported (patient/staff conflation; results never persisted).
 *
 * Cross-module writes: this initiating operations service coordinates
 * the import transaction per record and writes through the owning
 * modules' models (catalog, patient registry, visits, orders) because
 * no creation services exist yet for those modules (C1/C2/C3 own the
 * live creation flows). Migrated records start in the B2-T2 initial
 * states (checked_in / placed / pending); no later state is inferred.
 */
class ImportLegacyRecordsService
{
    public const SOURCE_PACKAGES = 'packages';

    public const SOURCE_EXAMINATIONS = 'individualtest';

    public const SOURCE_DIAGNOSTICS = 'diagnostics';

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_IMPORTED_WITH_EXCEPTIONS = 'imported_with_exceptions';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * Run the import (or a dry run) and return the run summary.
     *
     * @return array<string, mixed>
     */
    public function import(?User $actor, bool $dryRun = false): array
    {
        if (! $dryRun) {
            $this->guardActor($actor);
        }

        $run = LegacyImportRun::query()->create([
            'actor_id' => $actor?->id,
            'dry_run' => $dryRun,
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $legacy = DB::connection('legacy');

            $summary = [
                'run_id' => $run->id,
                'dry_run' => $dryRun,
                'actor_id' => $actor?->id,
                'packages' => $this->emptyCounts(),
                'examinations' => $this->emptyCounts(),
                'diagnostics' => $this->emptyCounts(),
                'legacy_users_count' => $this->legacyCount($legacy, 'users'),
                'legacy_results_count' => $this->legacyCount($legacy, 'results'),
                'exceptions' => [],
            ];

            $packageNames = $this->importPackages($legacy, $run, $actor, $dryRun, $summary);
            $examinationNames = $this->importExaminations($legacy, $run, $actor, $dryRun, $summary);
            $this->importPackageItems($legacy, $run, $dryRun, $packageNames, $examinationNames, $summary);
            $packageComponents = $this->legacyPackageComponents($legacy, $packageNames, $examinationNames);
            $this->importDiagnostics($legacy, $run, $actor, $dryRun, $summary, $packageNames, $examinationNames, $packageComponents);

            if ($summary['legacy_results_count'] > 0) {
                $summary['exceptions'][] = $this->exception(
                    'unsupported_results_table',
                    'Legacy results table contains '.$summary['legacy_results_count'].' row(s); legacy result values are not imported (see B3-T2 mapping).',
                    'results',
                );
            }

            $run->forceFill([
                'status' => 'completed',
                'packages_read' => $summary['packages']['read'],
                'packages_imported' => $summary['packages']['imported'],
                'packages_skipped' => $summary['packages']['skipped'],
                'packages_exceptions' => $summary['packages']['exceptions'],
                'examinations_read' => $summary['examinations']['read'],
                'examinations_imported' => $summary['examinations']['imported'],
                'examinations_skipped' => $summary['examinations']['skipped'],
                'examinations_exceptions' => $summary['examinations']['exceptions'],
                'diagnostics_read' => $summary['diagnostics']['read'],
                'diagnostics_imported' => $summary['diagnostics']['imported'],
                'diagnostics_skipped' => $summary['diagnostics']['skipped'],
                'diagnostics_exceptions' => $summary['diagnostics']['exceptions'],
                'legacy_users_count' => $summary['legacy_users_count'],
                'legacy_results_count' => $summary['legacy_results_count'],
                'finished_at' => now(),
            ])->save();

            if (! $dryRun && $actor !== null) {
                $this->auditRecorder->record($actor, AuditAction::LegacyImportCompleted, $run, [
                    'import_run_id' => $run->id,
                    'packages_imported' => $summary['packages']['imported'],
                    'examinations_imported' => $summary['examinations']['imported'],
                    'diagnostics_imported' => $summary['diagnostics']['imported'],
                    'diagnostics_skipped' => $summary['diagnostics']['skipped'],
                    'diagnostics_exceptions' => $summary['diagnostics']['exceptions'],
                    'legacy_results_count' => $summary['legacy_results_count'],
                ]);
            }

            return $summary;
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'finished_at' => now(),
                'notes' => $exception->getMessage(),
            ])->save();

            throw $exception;
        }
    }

    protected function guardActor(?User $actor): void
    {
        if ($actor === null) {
            throw new InvalidArgumentException(
                'A real legacy import requires an importing staff actor (--actor). Legacy intakes were anonymous; the actor is recorded as registered_by/ordered_by and in the audit event.'
            );
        }

        if (! $actor->isActive()) {
            throw new InvalidArgumentException(
                'The importing actor must be an active staff account.'
            );
        }
    }

    /**
     * @return array{read: int, imported: int, skipped: int, exceptions: int}
     */
    protected function emptyCounts(): array
    {
        return ['read' => 0, 'imported' => 0, 'skipped' => 0, 'exceptions' => 0];
    }

    protected function legacyCount(ConnectionInterface $legacy, string $table): int
    {
        if (! $legacy->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        return (int) $legacy->table($table)->count();
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, Package> resolved packages by exact legacy name
     */
    protected function importPackages(ConnectionInterface $legacy, LegacyImportRun $run, ?User $actor, bool $dryRun, array &$summary): array
    {
        $resolved = [];

        if (! $legacy->getSchemaBuilder()->hasTable(self::SOURCE_PACKAGES)) {
            return $resolved;
        }

        $rows = $legacy->table(self::SOURCE_PACKAGES)->orderBy('id')->get();

        foreach ($rows as $row) {
            $summary['packages']['read']++;
            $name = $this->trimmed($row->packageName ?? null);
            $sourceKey = 'LEGACY-'.$row->id;

            if ($name === '') {
                $summary['packages']['exceptions']++;
                $summary['exceptions'][] = $this->exception('missing_package_name', 'Legacy package row '.$row->id.' has no name.', self::SOURCE_PACKAGES);

                continue;
            }

            if (isset($resolved[$name])) {
                $summary['packages']['exceptions']++;
                $summary['exceptions'][] = $this->exception('duplicate_catalog_name', 'Duplicate legacy package name "'.$name.'" (row '.$row->id.') skipped; first row wins.', self::SOURCE_PACKAGES);

                continue;
            }

            $existing = LegacyImportRecord::query()
                ->where('source_table', self::SOURCE_PACKAGES)
                ->where('source_key', $sourceKey)
                ->first();

            if ($existing !== null && $existing->status === self::STATUS_IMPORTED && $existing->package_id !== null) {
                $summary['packages']['skipped']++;
                $resolved[$name] = Package::query()->findOrFail($existing->package_id);

                continue;
            }

            if ($dryRun) {
                $summary['packages']['imported']++;
                $resolved[$name] = new Package([
                    'code' => $this->packageCode((int) $row->id),
                    'name' => $name,
                ]);

                continue;
            }

            try {
                $record = DB::transaction(function () use ($row, $name, $sourceKey, $run, $existing) {
                    $package = Package::query()->firstOrCreate(
                        ['code' => $this->packageCode((int) $row->id)],
                        [
                            'name' => $name,
                            'description' => null,
                            'unit_price' => '0.00',
                            'is_active' => true,
                            'effective_from' => null,
                            'effective_to' => null,
                        ],
                    );

                    $attributes = [
                        'source_table' => self::SOURCE_PACKAGES,
                        'source_key' => $sourceKey,
                        'source_id' => (int) $row->id,
                        'status' => self::STATUS_IMPORTED,
                        'package_id' => $package->id,
                        'import_run_id' => $run->id,
                        'exceptions' => null,
                        'source_snapshot' => $this->snapshot($row),
                    ];

                    $record = $existing !== null
                        ? tap($existing)->forceFill($attributes)
                        : LegacyImportRecord::query()->make($attributes);
                    $record->save();

                    return [$record, $package];
                });

                [$record, $package] = $record;
                $resolved[$name] = $package;
                $summary['packages']['imported']++;
            } catch (Throwable $exception) {
                $summary['packages']['exceptions']++;
                $summary['exceptions'][] = $this->exception('processing_failed', $exception->getMessage(), self::SOURCE_PACKAGES);
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, Examination> resolved examinations by exact legacy name
     */
    protected function importExaminations(ConnectionInterface $legacy, LegacyImportRun $run, ?User $actor, bool $dryRun, array &$summary): array
    {
        $resolved = [];

        if (! $legacy->getSchemaBuilder()->hasTable(self::SOURCE_EXAMINATIONS)) {
            return $resolved;
        }

        $rows = $legacy->table(self::SOURCE_EXAMINATIONS)->orderBy('id')->get();

        foreach ($rows as $row) {
            $summary['examinations']['read']++;
            $name = $this->trimmed($row->individualTest ?? null);
            $sourceKey = 'LEGACY-'.$row->id;

            if ($name === '') {
                $summary['examinations']['exceptions']++;
                $summary['exceptions'][] = $this->exception('missing_examination_name', 'Legacy individual test row '.$row->id.' has no name.', self::SOURCE_EXAMINATIONS);

                continue;
            }

            if (isset($resolved[$name])) {
                $summary['examinations']['exceptions']++;
                $summary['exceptions'][] = $this->exception('duplicate_catalog_name', 'Duplicate legacy individual test name "'.$name.'" (row '.$row->id.') skipped; first row wins.', self::SOURCE_EXAMINATIONS);

                continue;
            }

            $existing = LegacyImportRecord::query()
                ->where('source_table', self::SOURCE_EXAMINATIONS)
                ->where('source_key', $sourceKey)
                ->first();

            if ($existing !== null && $existing->status === self::STATUS_IMPORTED && $existing->examination_id !== null) {
                $summary['examinations']['skipped']++;
                $resolved[$name] = Examination::query()->findOrFail($existing->examination_id);

                continue;
            }

            if ($dryRun) {
                $summary['examinations']['imported']++;
                $resolved[$name] = new Examination([
                    'code' => $this->examinationCode((int) $row->id),
                    'name' => $name,
                ]);

                continue;
            }

            try {
                $record = DB::transaction(function () use ($row, $name, $sourceKey, $run, $existing) {
                    $examination = Examination::query()->firstOrCreate(
                        ['code' => $this->examinationCode((int) $row->id)],
                        [
                            'name' => $name,
                            'description' => null,
                            'specimen_type' => null,
                            'preparation_instructions' => null,
                            'unit_price' => '0.00',
                            'unit' => null,
                            'reference_range' => null,
                            'critical_threshold' => null,
                            'is_active' => true,
                        ],
                    );

                    $attributes = [
                        'source_table' => self::SOURCE_EXAMINATIONS,
                        'source_key' => $sourceKey,
                        'source_id' => (int) $row->id,
                        'status' => self::STATUS_IMPORTED,
                        'examination_id' => $examination->id,
                        'import_run_id' => $run->id,
                        'exceptions' => null,
                        'source_snapshot' => $this->snapshot($row),
                    ];

                    $record = $existing !== null
                        ? tap($existing)->forceFill($attributes)
                        : LegacyImportRecord::query()->make($attributes);
                    $record->save();

                    return [$record, $examination];
                });

                [$record, $examination] = $record;
                $resolved[$name] = $examination;
                $summary['examinations']['imported']++;
            } catch (Throwable $exception) {
                $summary['examinations']['exceptions']++;
                $summary['exceptions'][] = $this->exception('processing_failed', $exception->getMessage(), self::SOURCE_EXAMINATIONS);
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, Package>  $packagesByName
     * @param  array<string, Examination>  $examinationsByName
     * @param  array<string, mixed>  $summary
     */
    protected function importPackageItems(ConnectionInterface $legacy, LegacyImportRun $run, bool $dryRun, array $packagesByName, array $examinationsByName, array &$summary): void
    {
        if ($dryRun || ! $legacy->getSchemaBuilder()->hasTable(self::SOURCE_EXAMINATIONS)) {
            return;
        }

        if (! $legacy->getSchemaBuilder()->hasColumn(self::SOURCE_EXAMINATIONS, 'packageId')) {
            return;
        }

        $packageIdByLegacyId = [];
        foreach ($packagesByName as $package) {
            if ($package->exists) {
                $packageIdByLegacyId[(int) preg_replace('/\D+/', '', $package->code)] = $package;
            }
        }

        $examinationIdByLegacyId = [];
        foreach ($examinationsByName as $examination) {
            if ($examination->exists) {
                $examinationIdByLegacyId[(int) preg_replace('/\D+/', '', $examination->code)] = $examination;
            }
        }

        $rows = $legacy->table(self::SOURCE_EXAMINATIONS)
            ->whereNotNull('packageId')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $package = $packageIdByLegacyId[(int) $row->packageId] ?? null;
            $examination = $examinationIdByLegacyId[(int) $row->id] ?? null;

            if ($package === null || $examination === null) {
                $summary['examinations']['exceptions']++;
                $summary['exceptions'][] = $this->exception(
                    'unresolved_package_link',
                    'Legacy individual test row '.$row->id.' links to package '.$row->packageId.' which did not resolve; package item skipped.',
                    self::SOURCE_EXAMINATIONS,
                );

                continue;
            }

            PackageItem::query()->firstOrCreate(
                ['package_id' => $package->id, 'examination_id' => $examination->id],
                ['quantity' => 1],
            );
        }
    }

    /**
     * @param  array<string, Package>  $packagesByName
     * @param  array<string, Examination>  $examinationsByName
     * @param  array<string, mixed>  $summary
     */
    protected function importDiagnostics(ConnectionInterface $legacy, LegacyImportRun $run, ?User $actor, bool $dryRun, array &$summary, array $packagesByName, array $examinationsByName, array $packageComponentsByName = []): void
    {
        if (! $legacy->getSchemaBuilder()->hasTable(self::SOURCE_DIAGNOSTICS)) {
            return;
        }

        $rows = $legacy->table(self::SOURCE_DIAGNOSTICS)->orderBy('id')->get();

        foreach ($rows as $row) {
            $summary['diagnostics']['read']++;
            $sourceKey = $this->trimmed($row->key ?? null);

            if ($sourceKey === '') {
                $summary['diagnostics']['exceptions']++;
                $summary['exceptions'][] = $this->exception('missing_source_key', 'Legacy diagnostics row '.$row->id.' has no key; row rejected.', self::SOURCE_DIAGNOSTICS);

                continue;
            }

            $existing = LegacyImportRecord::query()
                ->where('source_table', self::SOURCE_DIAGNOSTICS)
                ->where('source_key', $sourceKey)
                ->first();

            if ($existing !== null && $existing->status === self::STATUS_IMPORTED) {
                $summary['diagnostics']['skipped']++;

                continue;
            }

            $exceptions = $this->validateDiagnosticsRow($row);

            if ($dryRun) {
                // A dry run must surface the same selection exceptions a
                // real run would (unresolved names, empty packages,
                // duplicates) without writing any target records.
                $exceptions = array_merge(
                    $exceptions,
                    $this->selectionExceptions($row, $packagesByName, $examinationsByName, $packageComponentsByName),
                );

                if ($exceptions === []) {
                    $summary['diagnostics']['imported']++;
                } else {
                    $summary['diagnostics']['exceptions'] += count($exceptions);
                    foreach ($exceptions as $exception) {
                        $summary['exceptions'][] = $exception;
                    }
                }

                continue;
            }

            try {
                $rowExceptions = DB::transaction(function () use ($row, $sourceKey, $run, $actor, $existing, $packagesByName, $examinationsByName, $exceptions) {
                    if ($exceptions !== []) {
                        $this->persistDiagnosticsRecord($row, $sourceKey, $run, $existing, self::STATUS_FAILED, $exceptions, null, null, null);

                        return $exceptions;
                    }

                    return $this->importDiagnosticsRow($row, $sourceKey, $run, $actor, $existing, $packagesByName, $examinationsByName);
                });

                if ($rowExceptions === []) {
                    $summary['diagnostics']['imported']++;
                } else {
                    $summary['diagnostics']['exceptions'] += count($rowExceptions);
                    foreach ($rowExceptions as $exception) {
                        $summary['exceptions'][] = $exception;
                    }
                }
            } catch (Throwable $exception) {
                $summary['diagnostics']['exceptions']++;
                $summary['exceptions'][] = $this->exception('processing_failed', $exception->getMessage(), self::SOURCE_DIAGNOSTICS);
            }
        }
    }

    /**
     * @param  array<string, Package>  $packagesByName
     * @param  array<string, Examination>  $examinationsByName
     * @return array<int, array{code: string, message: string, field: string}>
     */
    protected function importDiagnosticsRow(object $row, string $sourceKey, LegacyImportRun $run, ?User $actor, ?LegacyImportRecord $existing, array $packagesByName, array $examinationsByName): array
    {
        $exceptions = [];

        $patient = $existing?->patient_id !== null
            ? Patient::query()->find($existing->patient_id)
            : null;

        if ($patient === null) {
            $patient = Patient::query()->create($this->patientAttributes($row));
        }

        $visit = $existing?->visit_id !== null
            ? Visit::query()->find($existing->visit_id)
            : null;

        if ($visit === null) {
            $visit = Visit::query()->create([
                'patient_id' => $patient->id,
                'visit_number' => $this->visitNumber((int) $row->id),
                'checked_in_at' => $row->created_at ?? now(),
                'registered_by' => $actor->id,
                'status' => VisitStatus::CheckedIn,
            ]);
        }

        $order = $existing?->order_id !== null
            ? Order::query()->find($existing->order_id)
            : null;

        if ($order === null) {
            $order = Order::query()->create([
                'visit_id' => $visit->id,
                'order_number' => $this->orderNumber((int) $row->id),
                'ordered_by' => $actor->id,
                'source' => 'legacy_import',
                'status' => OrderStatus::Placed,
            ]);
        }

        $seenExaminations = [];

        foreach (range(1, 4) as $slot) {
            $name = $this->trimmed($row->{'package'.$slot} ?? null);

            if ($name === '') {
                continue;
            }

            $package = $packagesByName[$name] ?? null;

            if ($package === null || ! $package->exists) {
                $exceptions[] = $this->exception('unresolved_package', 'Legacy package selection "'.$name.'" has no catalog match; selection not imported.', 'package'.$slot);

                continue;
            }

            $orderItem = $this->findOrCreateOrderItem($order, 'package', null, $package->id, $name);

            $components = $package->packageItems()->with('examination')->get();

            if ($components->isEmpty()) {
                $exceptions[] = $this->exception('package_without_components', 'Legacy package "'.$name.'" has no components; order item imported with no work items.', 'package'.$slot);

                continue;
            }

            foreach ($components as $component) {
                $examination = $component->examination;

                if (isset($seenExaminations[$examination->id])) {
                    $exceptions[] = $this->exception('duplicate_selection', 'Examination "'.$examination->name.'" already selected for this intake; duplicate work item skipped.', 'package'.$slot);

                    continue;
                }

                $seenExaminations[$examination->id] = true;

                OrderedExamination::query()->firstOrCreate(
                    ['order_item_id' => $orderItem->id, 'examination_id' => $examination->id],
                    [
                        'order_id' => $order->id,
                        'package_id' => $package->id,
                        'package_item_id' => $component->id,
                        'description_snapshot' => $examination->name,
                        'specimen_type_snapshot' => $examination->specimen_type,
                        'status' => OrderedExaminationStatus::Pending,
                    ],
                );
            }
        }

        foreach (range(1, 7) as $slot) {
            $name = $this->trimmed($row->{'individualTest'.$slot} ?? null);

            if ($name === '') {
                continue;
            }

            $examination = $examinationsByName[$name] ?? null;

            if ($examination === null || ! $examination->exists) {
                $exceptions[] = $this->exception('unresolved_examination', 'Legacy individual test selection "'.$name.'" has no catalog match; selection not imported.', 'individualTest'.$slot);

                continue;
            }

            if (isset($seenExaminations[$examination->id])) {
                $exceptions[] = $this->exception('duplicate_selection', 'Examination "'.$examination->name.'" already selected for this intake; duplicate selection skipped.', 'individualTest'.$slot);

                continue;
            }

            $seenExaminations[$examination->id] = true;

            $orderItem = $this->findOrCreateOrderItem($order, 'examination', $examination->id, null, $name);

            OrderedExamination::query()->firstOrCreate(
                ['order_item_id' => $orderItem->id, 'examination_id' => $examination->id],
                [
                    'order_id' => $order->id,
                    'package_id' => null,
                    'package_item_id' => null,
                    'description_snapshot' => $examination->name,
                    'specimen_type_snapshot' => $examination->specimen_type,
                    'status' => OrderedExaminationStatus::Pending,
                ],
            );
        }

        $status = $exceptions === [] ? self::STATUS_IMPORTED : self::STATUS_IMPORTED_WITH_EXCEPTIONS;

        $this->persistDiagnosticsRecord($row, $sourceKey, $run, $existing, $status, $exceptions, $patient, $visit, $order);

        return $exceptions;
    }

    /**
     * Legacy package components by exact package name, resolved from
     * the legacy source rows (individualtest.packageId links). Used by
     * dry runs, where no package_items rows exist yet, so component
     * checks reflect what a real run would import.
     *
     * @param  array<string, Package>  $packagesByName
     * @param  array<string, Examination>  $examinationsByName
     * @return array<string, array<int, string>> package name => component examination names
     */
    protected function legacyPackageComponents(ConnectionInterface $legacy, array $packagesByName, array $examinationsByName): array
    {
        $components = [];

        if (! $legacy->getSchemaBuilder()->hasTable(self::SOURCE_EXAMINATIONS)
            || ! $legacy->getSchemaBuilder()->hasColumn(self::SOURCE_EXAMINATIONS, 'packageId')) {
            return $components;
        }

        $packageNameByLegacyId = [];
        foreach ($packagesByName as $name => $package) {
            $packageNameByLegacyId[(int) preg_replace('/\D+/', '', $package->code)] = $name;
        }

        $rows = $legacy->table(self::SOURCE_EXAMINATIONS)
            ->whereNotNull('packageId')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $packageName = $packageNameByLegacyId[(int) $row->packageId] ?? null;
            $examinationName = $this->trimmed($row->individualTest ?? null);

            if ($packageName === null || $examinationName === '' || ! isset($examinationsByName[$examinationName])) {
                continue;
            }

            $components[$packageName][] = $examinationName;
        }

        return $components;
    }

    /**
     * Selection-resolution exceptions for a diagnostics row, without
     * writing anything. Used by dry runs so they report exactly what a
     * real run would flag. Mirrors the checks in importDiagnosticsRow:
     * unresolved names, packages without components, and duplicate
     * examinations across the row's selections.
     *
     * @param  array<string, Package>  $packagesByName
     * @param  array<string, Examination>  $examinationsByName
     * @param  array<string, array<int, string>>  $packageComponentsByName
     * @return array<int, array{code: string, message: string, field: string}>
     */
    protected function selectionExceptions(object $row, array $packagesByName, array $examinationsByName, array $packageComponentsByName = []): array
    {
        $exceptions = [];
        $seenExaminations = [];

        foreach (range(1, 4) as $slot) {
            $name = $this->trimmed($row->{'package'.$slot} ?? null);

            if ($name === '') {
                continue;
            }

            $package = $packagesByName[$name] ?? null;

            if ($package === null) {
                $exceptions[] = $this->exception('unresolved_package', 'Legacy package selection "'.$name.'" has no catalog match; selection not imported.', 'package'.$slot);

                continue;
            }

            $componentNames = $packageComponentsByName[$name] ?? [];

            if ($componentNames === []) {
                $exceptions[] = $this->exception('package_without_components', 'Legacy package "'.$name.'" has no components; order item imported with no work items.', 'package'.$slot);

                continue;
            }

            foreach ($componentNames as $componentName) {
                if (isset($seenExaminations[$componentName])) {
                    $exceptions[] = $this->exception('duplicate_selection', 'Examination "'.$componentName.'" already selected for this intake; duplicate work item skipped.', 'package'.$slot);

                    continue;
                }

                $seenExaminations[$componentName] = true;
            }
        }

        foreach (range(1, 7) as $slot) {
            $name = $this->trimmed($row->{'individualTest'.$slot} ?? null);

            if ($name === '') {
                continue;
            }

            $examination = $examinationsByName[$name] ?? null;

            if ($examination === null) {
                $exceptions[] = $this->exception('unresolved_examination', 'Legacy individual test selection "'.$name.'" has no catalog match; selection not imported.', 'individualTest'.$slot);

                continue;
            }

            if (isset($seenExaminations[$name])) {
                $exceptions[] = $this->exception('duplicate_selection', 'Examination "'.$name.'" already selected for this intake; duplicate selection skipped.', 'individualTest'.$slot);

                continue;
            }

            $seenExaminations[$name] = true;
        }

        return $exceptions;
    }

    protected function findOrCreateOrderItem(Order $order, string $lineType, ?int $examinationId, ?int $packageId, string $description): OrderItem
    {
        $query = OrderItem::query()->where('order_id', $order->id);

        $existing = $lineType === 'package'
            ? $query->where('package_id', $packageId)->first()
            : $query->where('examination_id', $examinationId)->first();

        if ($existing !== null) {
            return $existing;
        }

        return OrderItem::query()->create([
            'order_id' => $order->id,
            'line_type' => $lineType,
            'examination_id' => $examinationId,
            'package_id' => $packageId,
            'description_snapshot' => $description,
            'unit_price_snapshot' => '0.00',
            'quantity' => 1,
            'line_total_snapshot' => '0.00',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function patientAttributes(object $row): array
    {
        $firstName = $this->trimmed($row->firstName ?? null);
        $lastName = $this->trimmed($row->lastName ?? null);

        if ($firstName === '' && $lastName === '') {
            $fullName = $this->trimmed($row->name ?? null);
            $parts = preg_split('/\s+/', $fullName) ?: [];
            $lastName = array_pop($parts) ?? '';
            $firstName = implode(' ', $parts);
        }

        $addressParts = array_filter([
            $this->trimmed($row->houseBuildingNo ?? null),
            $this->trimmed($row->streetName ?? null),
            $this->trimmed($row->barangaySubdivision ?? null),
            $this->trimmed($row->cityMunicipality ?? null),
            $this->trimmed($row->region ?? null),
            $this->trimmed($row->zipCode ?? null),
        ]);

        $address = $addressParts !== []
            ? implode(', ', $addressParts)
            : $this->trimmed($row->address ?? null);

        $email = $this->trimmed($row->email ?? null);

        return [
            'first_name' => $firstName !== '' ? $firstName : null,
            'last_name' => $lastName !== '' ? $lastName : null,
            'date_of_birth' => null,
            'sex' => ($sex = $this->trimmed($row->gender ?? null)) !== '' ? $sex : null,
            'contact_phone' => ($contact = $this->trimmed($row->contact ?? null)) !== '' ? $contact : null,
            'email' => $email !== '' ? strtolower($email) : null,
            'address' => $address !== '' ? $address : null,
        ];
    }

    /**
     * @return array<int, array{code: string, message: string, field: string}>
     */
    protected function validateDiagnosticsRow(object $row): array
    {
        $exceptions = [];
        $email = $this->trimmed($row->email ?? null);

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $exceptions[] = $this->exception('invalid_email', 'Legacy diagnostics row '.$row->id.' has a malformed email; row rejected.', 'email');
        }

        return $exceptions;
    }

    protected function persistDiagnosticsRecord(object $row, string $sourceKey, LegacyImportRun $run, ?LegacyImportRecord $existing, string $status, array $exceptions, ?Patient $patient, ?Visit $visit, ?Order $order): LegacyImportRecord
    {
        $attributes = [
            'source_table' => self::SOURCE_DIAGNOSTICS,
            'source_key' => $sourceKey,
            'source_id' => (int) $row->id,
            'status' => $status,
            'patient_id' => $patient?->id,
            'visit_id' => $visit?->id,
            'order_id' => $order?->id,
            'import_run_id' => $run->id,
            'exceptions' => $exceptions !== [] ? $exceptions : null,
            'source_snapshot' => $this->snapshot($row),
        ];

        $record = $existing !== null
            ? tap($existing)->forceFill($attributes)
            : LegacyImportRecord::query()->make($attributes);
        $record->save();

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    protected function snapshot(object $row): array
    {
        return (array) $row;
    }

    /**
     * @return array{code: string, message: string, field: string}
     */
    protected function exception(string $code, string $message, string $field): array
    {
        return ['code' => $code, 'message' => $message, 'field' => $field];
    }

    protected function trimmed(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    protected function packageCode(int $legacyId): string
    {
        return 'LEGACY-PKG-'.$legacyId;
    }

    protected function examinationCode(int $legacyId): string
    {
        return 'LEGACY-EXAM-'.$legacyId;
    }

    protected function visitNumber(int $legacyId): string
    {
        return 'LEGACY-VISIT-'.$legacyId;
    }

    protected function orderNumber(int $legacyId): string
    {
        return 'LEGACY-ORD-'.$legacyId;
    }
}
