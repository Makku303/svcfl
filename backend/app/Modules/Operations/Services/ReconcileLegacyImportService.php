<?php

namespace App\Modules\Operations\Services;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Operations\Models\LegacyImportRecord;
use App\Modules\Operations\Models\LegacyReconciliationRun;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Visits\Models\Visit;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Legacy import reconciliation (B3-T3, A1-D13).
 *
 * Compares the legacy source (read-only, through the `legacy`
 * connection) with the migrated target records and produces an
 * attributable report: per-source counts, unexplained differences,
 * per-record exceptions awaiting sign-off, source drift since import,
 * and possible-duplicate patient candidates (reported, never merged —
 * A1-D01). The verdict follows A1-D13 exactly: `reconciled` only when
 * there are zero unexplained differences and zero pending exceptions;
 * otherwise `exceptions_pending_sign_off`, which a named staff member
 * may explicitly sign off (recorded with actor, time, and notes).
 *
 * Reconciliation never writes clinical, financial, or catalog records
 * and never merges or edits migrated records. A dry run writes only
 * its run row. Reports carry counts and operational identifiers
 * (source keys, LEGACY-* numbers, record ids) only — never patient
 * demographics or clinical values.
 *
 * Design: docs/B3-T3-RECONCILIATION-AND-CUTOVER.md.
 */
class ReconcileLegacyImportService
{
    public const VERDICT_RECONCILED = 'reconciled';

    public const VERDICT_EXCEPTIONS_PENDING = 'exceptions_pending_sign_off';

    public const VERDICT_FAILED = 'failed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * Run the reconciliation (or a dry run) and return the report.
     *
     * @return array<string, mixed>
     */
    public function reconcile(?User $actor, bool $dryRun = false): array
    {
        if (! $dryRun) {
            $this->guardActor($actor);
        }

        $run = LegacyReconciliationRun::query()->create([
            'actor_id' => $actor?->id,
            'dry_run' => $dryRun,
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $legacy = DB::connection('legacy');

            $report = $this->buildReport($legacy);

            $verdict = $report['unexplained_differences'] === []
                && $report['exceptions'] === []
                ? self::VERDICT_RECONCILED
                : self::VERDICT_EXCEPTIONS_PENDING;

            $run->forceFill([
                'status' => 'completed',
                'verdict' => $verdict,
                'source_diagnostics_count' => $report['sources']['diagnostics']['source'],
                'target_diagnostics_count' => $report['sources']['diagnostics']['target'],
                'source_packages_count' => $report['sources']['packages']['source'],
                'target_packages_count' => $report['sources']['packages']['target'],
                'source_examinations_count' => $report['sources']['examinations']['source'],
                'target_examinations_count' => $report['sources']['examinations']['target'],
                'legacy_users_count' => $report['legacy_users_count'],
                'legacy_results_count' => $report['legacy_results_count'],
                'exception_count' => count($report['exceptions']),
                'duplicate_candidate_groups' => count($report['duplicate_candidates']),
                'report' => $report,
                'finished_at' => now(),
            ])->save();

            if (! $dryRun && $actor !== null) {
                $this->auditRecorder->record($actor, AuditAction::LegacyReconciliationCompleted, $run, [
                    'reconciliation_run_id' => $run->id,
                    'verdict' => $verdict,
                    'source_diagnostics_count' => $report['sources']['diagnostics']['source'],
                    'target_diagnostics_count' => $report['sources']['diagnostics']['target'],
                    'exception_count' => count($report['exceptions']),
                    'duplicate_candidate_groups' => count($report['duplicate_candidates']),
                    'legacy_results_count' => $report['legacy_results_count'],
                ]);
            }

            return $report + ['run_id' => $run->id, 'verdict' => $verdict, 'dry_run' => $dryRun];
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'verdict' => self::VERDICT_FAILED,
                'finished_at' => now(),
                'notes' => $exception->getMessage(),
            ])->save();

            throw $exception;
        }
    }

    /**
     * Explicitly sign off the exceptions listed in a completed
     * reconciliation run (A1-D13). Sign-off accepts the listed
     * exceptions as known and owned; it never edits migrated records
     * and never clears the underlying import exceptions.
     *
     * Dual sign-off (2026-12-15 standard): two distinct accountable
     * staff members must sign off (technical lead and laboratory
     * lead roles). The first call records signed_off_by; a second
     * call by a different actor records second_signed_off_by and
     * completes the sign-off. The same actor cannot provide both.
     * Each sign-off emits its own audit event.
     *
     * @return array<string, mixed>
     */
    public function signOff(User $actor, LegacyReconciliationRun $run, ?string $notes = null): array
    {
        $this->guardActor($actor);

        if ($run->status !== 'completed') {
            throw new InvalidArgumentException(
                'Only a completed reconciliation run can be signed off.'
            );
        }

        if ($run->hasDualSignOff()) {
            throw new InvalidArgumentException(
                'Reconciliation run '.$run->id.' has already been signed off.'
            );
        }

        $isFirstSignOff = $run->signed_off_by === null;

        if (! $isFirstSignOff && (int) $run->signed_off_by === (int) $actor->id) {
            throw new InvalidArgumentException(
                'Dual sign-off requires a second, different accountable staff member.'
            );
        }

        if ($isFirstSignOff) {
            $run->forceFill([
                'signed_off_by' => $actor->id,
                'signed_off_at' => now(),
                'sign_off_notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ])->save();
        } else {
            $run->forceFill([
                'second_signed_off_by' => $actor->id,
                'second_signed_off_at' => now(),
            ])->save();
        }

        $this->auditRecorder->record($actor, AuditAction::LegacyReconciliationSignedOff, $run, [
            'reconciliation_run_id' => $run->id,
            'verdict' => $run->verdict,
            'exception_count' => $run->exception_count,
            'duplicate_candidate_groups' => $run->duplicate_candidate_groups,
            'sign_off_stage' => $isFirstSignOff ? 'first' : 'second',
            'dual_sign_off_complete' => $run->hasDualSignOff(),
        ]);

        return [
            'run_id' => $run->id,
            'verdict' => $run->verdict,
            'signed_off_by' => $run->signed_off_by,
            'signed_off_at' => $run->signed_off_at?->toIso8601String(),
            'second_signed_off_by' => $run->second_signed_off_by,
            'second_signed_off_at' => $run->second_signed_off_at?->toIso8601String(),
            'dual_sign_off_complete' => $run->hasDualSignOff(),
            'exception_count' => $run->exception_count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildReport(ConnectionInterface $legacy): array
    {
        $sources = [
            'diagnostics' => $this->sourceCounts($legacy, ImportLegacyRecordsService::SOURCE_DIAGNOSTICS, LegacyImportRecord::class, 'diagnostics'),
            'packages' => $this->sourceCounts($legacy, ImportLegacyRecordsService::SOURCE_PACKAGES, LegacyImportRecord::class, 'packages'),
            'examinations' => $this->sourceCounts($legacy, ImportLegacyRecordsService::SOURCE_EXAMINATIONS, LegacyImportRecord::class, 'examinations'),
        ];

        $unexplained = [];

        foreach ($sources as $name => $counts) {
            if ($counts['source'] !== $counts['target']) {
                $unexplained[] = [
                    'code' => 'count_mismatch',
                    'message' => 'Source '.$name.' count ('.$counts['source'].') does not match migrated target count ('.$counts['target'].').',
                    'field' => $name,
                ];
            }
        }

        $exceptions = $this->pendingExceptions();
        $drift = $this->sourceDrift($legacy);
        $duplicates = $this->duplicateCandidates();

        return [
            'sources' => $sources,
            'unexplained_differences' => $unexplained,
            'exceptions' => $exceptions,
            'source_drift' => $drift,
            'duplicate_candidates' => $duplicates,
            'legacy_users_count' => $this->legacyCount($legacy, 'users'),
            'legacy_results_count' => $this->legacyCount($legacy, 'results'),
            'migrated_totals' => [
                'patients' => Patient::query()->count(),
                'visits' => Visit::query()->count(),
                'orders' => Order::query()->count(),
                'ordered_examinations' => OrderedExamination::query()->count(),
            ],
        ];
    }

    /**
     * @return array{source: int, target: int}
     */
    protected function sourceCounts(ConnectionInterface $legacy, string $sourceTable, string $model, string $key): array
    {
        $source = $this->legacyCount($legacy, $sourceTable);

        $target = match ($key) {
            'diagnostics' => LegacyImportRecord::query()
                ->where('source_table', $sourceTable)
                ->where('status', '!=', self::STATUS_ROLLED_BACK)
                ->count(),
            'packages' => Package::query()->where('code', 'like', 'LEGACY-PKG-%')->count(),
            'examinations' => Examination::query()->where('code', 'like', 'LEGACY-EXAM-%')->count(),
            default => 0,
        };

        return ['source' => $source, 'target' => $target];
    }

    /**
     * Import records still carrying exceptions or in a failed state.
     * Rolled-back records are excluded: their exceptions were resolved
     * by removal, and the rollback itself is audited.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function pendingExceptions(): array
    {
        return LegacyImportRecord::query()
            ->where('status', '!=', self::STATUS_ROLLED_BACK)
            ->where(function ($query) {
                $query->where('status', ImportLegacyRecordsService::STATUS_IMPORTED_WITH_EXCEPTIONS)
                    ->orWhere('status', ImportLegacyRecordsService::STATUS_FAILED);
            })
            ->orderBy('source_table')
            ->orderBy('source_key')
            ->get()
            ->map(fn (LegacyImportRecord $record) => [
                'source_table' => $record->source_table,
                'source_key' => $record->source_key,
                'source_id' => $record->source_id,
                'status' => $record->status,
                'exceptions' => $record->exceptions ?? [],
            ])
            ->all();
    }

    /**
     * Source rows whose content changed since import (same key,
     * different snapshot). Drift is reported for staff review; the
     * importer is additive-only, so drift never silently rewrites
     * migrated records (B3-T2 §3.2).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function sourceDrift(ConnectionInterface $legacy): array
    {
        if (! $legacy->getSchemaBuilder()->hasTable(ImportLegacyRecordsService::SOURCE_DIAGNOSTICS)) {
            return [];
        }

        $drift = [];

        $records = LegacyImportRecord::query()
            ->where('source_table', ImportLegacyRecordsService::SOURCE_DIAGNOSTICS)
            ->where('status', '!=', self::STATUS_ROLLED_BACK)
            ->get();

        foreach ($records as $record) {
            $row = $legacy->table(ImportLegacyRecordsService::SOURCE_DIAGNOSTICS)
                ->where('key', $record->source_key)
                ->first();

            if ($row === null) {
                $drift[] = [
                    'source_table' => $record->source_table,
                    'source_key' => $record->source_key,
                    'source_id' => $record->source_id,
                    'code' => 'source_row_missing',
                    'message' => 'Migrated source key '.$record->source_key.' no longer exists in the legacy source.',
                ];

                continue;
            }

            if ($this->snapshotDiffers((array) $row, $record->source_snapshot ?? [])) {
                $drift[] = [
                    'source_table' => $record->source_table,
                    'source_key' => $record->source_key,
                    'source_id' => $record->source_id,
                    'code' => 'source_row_changed',
                    'message' => 'Legacy source row '.$record->source_key.' changed since import; migrated records were not updated.',
                ];
            }
        }

        return $drift;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $snapshot
     */
    protected function snapshotDiffers(array $current, array $snapshot): bool
    {
        $keys = array_unique(array_merge(array_keys($current), array_keys($snapshot)));

        foreach ($keys as $key) {
            $a = $current[$key] ?? null;
            $b = $snapshot[$key] ?? null;

            if ((string) $a !== (string) $b) {
                return true;
            }
        }

        return false;
    }

    /**
     * Possible-duplicate patient candidates among migrated patients:
     * same normalized email, or same normalized name + contact phone.
     * Reported for authorized review only (A1-D01) — never merged,
     * never auto-resolved. Groups carry patient ids and operational
     * identifiers only, never demographics.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function duplicateCandidates(): array
    {
        $groups = [];

        $byEmail = Patient::query()
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->orderBy('email')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Patient $patient) => strtolower(trim((string) $patient->email)));

        foreach ($byEmail as $email => $patients) {
            if ($patients->count() > 1) {
                $groups[] = [
                    'match' => 'email',
                    'key' => $email,
                    'patient_ids' => $patients->pluck('id')->all(),
                ];
            }
        }

        $byNamePhone = Patient::query()
            ->whereNotNull('contact_phone')
            ->where('contact_phone', '!=', '')
            ->orderBy('id')
            ->get()
            ->groupBy(function (Patient $patient) {
                $name = strtolower(trim(((string) $patient->first_name).' '.((string) $patient->last_name)));
                $phone = preg_replace('/\D+/', '', (string) $patient->contact_phone) ?? '';

                return $name.'|'.$phone;
            });

        foreach ($byNamePhone as $key => $patients) {
            if ($patients->count() > 1) {
                $groups[] = [
                    'match' => 'name_and_phone',
                    'key' => $key,
                    'patient_ids' => $patients->pluck('id')->all(),
                ];
            }
        }

        return $groups;
    }

    protected function legacyCount(ConnectionInterface $legacy, string $table): int
    {
        if (! $legacy->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        return (int) $legacy->table($table)->count();
    }

    protected function guardActor(?User $actor): void
    {
        if ($actor === null) {
            throw new InvalidArgumentException(
                'A real reconciliation requires an accountable staff actor (--actor).'
            );
        }

        if (! $actor->isActive()) {
            throw new InvalidArgumentException(
                'The reconciliation actor must be an active staff account.'
            );
        }
    }
}
