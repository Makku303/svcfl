<?php

namespace App\Modules\Operations\Services;

use App\Modules\Catalog\Models\Examination;
use App\Modules\Catalog\Models\Package;
use App\Modules\Catalog\Models\PackageItem;
use App\Modules\IdentityAccess\Enums\AuditAction;
use App\Modules\IdentityAccess\Models\User;
use App\Modules\IdentityAccess\Services\RecordAuditEventService;
use App\Modules\Operations\Models\LegacyImportRecord;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderedExamination;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\PatientRegistry\Models\Patient;
use App\Modules\Results\Models\Result;
use App\Modules\Specimens\Models\Specimen;
use App\Modules\Visits\Models\Visit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Guarded rollback of migrated legacy records (B3-T3, A1-D13).
 *
 * Rehearses and executes the teardown path defined in B3-T2 §5: the
 * import records table is the map, deletion is child-first, and FK
 * restrictOnDelete prevents deleting parents with children. This
 * service makes that path safe and attributable:
 *
 * - A dry run lists exactly what would be deleted and every guard
 *   that blocks it, without writing anything.
 * - A real run refuses (explicitly, per record) any record with live
 *   dependents (payments, specimens, results) or workflow progress
 *   beyond the initial migrated states. Blocked records are reported,
 *   never force-deleted.
 * - Deletion happens per record in its own transaction, child-first:
 *   results/specimens (dependents) → work items → order items →
 *   order → visit → patient; package items → package/examination.
 *   The import record is retained with status `rolled_back` so the
 *   teardown itself stays attributable and rerunnable.
 * - One `legacy_import.rolled_back` audit event per execution carries
 *   counts only — never patient demographics.
 *
 * Rollback is a rehearsal/correction tool for cutover preparation.
 * It is not a general delete facility: live workflow records created
 * outside the import are never touched.
 *
 * Design: docs/B3-T3-RECONCILIATION-AND-CUTOVER.md.
 */
class LegacyRollbackService
{
    public function __construct(
        protected RecordAuditEventService $auditRecorder,
    ) {}

    /**
     * Plan (dry run) or execute a rollback.
     *
     * @param  array<int, string>|null  $sourceKeys  restrict to these source keys; null = all migrated records
     * @return array<string, mixed>
     */
    public function rollback(User $actor, bool $dryRun = false, ?array $sourceKeys = null): array
    {
        $this->guardActor($actor);

        // Intakes first, catalog last: catalog guards check whether
        // order items still reference them, so intakes must be
        // removed (or blocked) before catalog records are evaluated.
        $records = LegacyImportRecord::query()
            ->where('status', '!=', ReconcileLegacyImportService::STATUS_ROLLED_BACK)
            ->when($sourceKeys !== null, fn ($query) => $query->whereIn('source_key', $sourceKeys))
            ->orderByRaw("CASE source_table WHEN 'diagnostics' THEN 0 WHEN 'packages' THEN 1 WHEN 'individualtest' THEN 2 ELSE 3 END")
            ->orderBy('source_key')
            ->get();

        $plan = [];
        $blocked = [];
        $deleted = ['patients' => 0, 'visits' => 0, 'orders' => 0, 'order_items' => 0, 'ordered_examinations' => 0, 'packages' => 0, 'examinations' => 0, 'package_items' => 0];

        $plannedOrderIds = [];

        foreach ($records as $record) {
            $guards = $this->guardsFor($record, $plannedOrderIds);

            if ($guards !== []) {
                $blocked[] = [
                    'source_table' => $record->source_table,
                    'source_key' => $record->source_key,
                    'source_id' => $record->source_id,
                    'guards' => $guards,
                ];

                continue;
            }

            $plan[] = [
                'source_table' => $record->source_table,
                'source_key' => $record->source_key,
                'source_id' => $record->source_id,
                'patient_id' => $record->patient_id,
                'visit_id' => $record->visit_id,
                'order_id' => $record->order_id,
                'examination_id' => $record->examination_id,
                'package_id' => $record->package_id,
            ];

            if ($record->order_id !== null) {
                $plannedOrderIds[] = $record->order_id;
            }

            if (! $dryRun) {
                $counts = $this->deleteRecord($record);
                foreach ($counts as $key => $count) {
                    $deleted[$key] += $count;
                }
            }
        }

        if (! $dryRun) {
            $this->auditRecorder->record($actor, AuditAction::LegacyImportRolledBack, $records->first() ?? new LegacyImportRecord, [
                'dry_run' => false,
                'records_planned' => count($plan),
                'records_blocked' => count($blocked),
                'deleted' => $deleted,
            ]);
        }

        return [
            'dry_run' => $dryRun,
            'actor_id' => $actor->id,
            'planned' => $plan,
            'blocked' => $blocked,
            'deleted' => $deleted,
        ];
    }

    /**
     * Guards that block rollback of one import record. Empty = safe.
     * Catalog guards ignore order items belonging to intakes already
     * planned for deletion in this run (dry runs delete nothing, so
     * without this a dry run would always block the catalog).
     *
     * @param  array<int, int>  $plannedOrderIds
     * @return array<int, array{code: string, message: string}>
     */
    protected function guardsFor(LegacyImportRecord $record, array $plannedOrderIds = []): array
    {
        $guards = [];

        if ($record->order_id !== null) {
            $order = Order::query()->find($record->order_id);

            if ($order !== null) {
                if ($order->payments()->exists()) {
                    $guards[] = $this->guard('has_payments', 'Order has payments; migrated financial records are never deleted by rollback.');
                }

                if ($order->status->value !== 'placed') {
                    $guards[] = $this->guard('order_progressed', 'Order has progressed beyond the initial migrated state (placed).');
                }

                $workItems = OrderedExamination::query()->where('order_id', $order->id)->get();

                foreach ($workItems as $workItem) {
                    if ($workItem->status->value !== 'pending') {
                        $guards[] = $this->guard('work_item_progressed', 'A work item has progressed beyond the initial migrated state (pending).');
                        break;
                    }
                }

                if ($workItems->contains(fn (OrderedExamination $item) => $item->specimens()->exists())) {
                    $guards[] = $this->guard('has_specimens', 'Work items have specimens; specimen history is never deleted by rollback.');
                }

                if ($workItems->contains(fn (OrderedExamination $item) => $item->result()->exists())) {
                    $guards[] = $this->guard('has_results', 'Work items have results; result history is never deleted by rollback.');
                }
            }
        }

        if ($record->visit_id !== null) {
            $visit = Visit::query()->find($record->visit_id);

            if ($visit !== null && $visit->status->value !== 'checked_in') {
                $guards[] = $this->guard('visit_progressed', 'Visit has progressed beyond the initial migrated state (checked_in).');
            }
        }

        if ($record->package_id !== null) {
            $package = Package::query()->find($record->package_id);

            if ($package !== null && OrderItem::query()
                ->where('package_id', $package->id)
                ->when($plannedOrderIds !== [], fn ($query) => $query->whereNotIn('order_id', $plannedOrderIds))
                ->exists()) {
                $guards[] = $this->guard('package_in_use', 'Package is referenced by order items; it cannot be removed while intakes remain.');
            }
        }

        if ($record->examination_id !== null) {
            $examination = Examination::query()->find($record->examination_id);

            if ($examination !== null && OrderItem::query()
                ->where('examination_id', $examination->id)
                ->when($plannedOrderIds !== [], fn ($query) => $query->whereNotIn('order_id', $plannedOrderIds))
                ->exists()) {
                $guards[] = $this->guard('examination_in_use', 'Examination is referenced by order items; it cannot be removed while intakes remain.');
            }

            if ($examination !== null && OrderedExamination::query()
                ->where('examination_id', $examination->id)
                ->when($plannedOrderIds !== [], fn ($query) => $query->whereNotIn('order_id', $plannedOrderIds))
                ->exists()) {
                $guards[] = $this->guard('examination_in_use', 'Examination is referenced by work items; it cannot be removed while intakes remain.');
            }
        }

        return $guards;
    }

    /**
     * @return array{code: string, message: string}
     */
    protected function guard(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message];
    }

    /**
     * Delete one record's target rows child-first in one transaction
     * and mark the import record rolled_back.
     *
     * @return array<string, int>
     */
    protected function deleteRecord(LegacyImportRecord $record): array
    {
        return DB::transaction(function () use ($record) {
            $counts = ['patients' => 0, 'visits' => 0, 'orders' => 0, 'order_items' => 0, 'ordered_examinations' => 0, 'packages' => 0, 'examinations' => 0, 'package_items' => 0];

            // The import record itself references the targets being
            // deleted (restrictOnDelete FKs); detach it first so the
            // child-first deletes below are not blocked by the map.
            // Capture the ids first: the blocks below read them.
            $patientId = $record->patient_id;
            $visitId = $record->visit_id;
            $orderId = $record->order_id;
            $examinationId = $record->examination_id;
            $packageId = $record->package_id;

            $record->forceFill([
                'patient_id' => null,
                'visit_id' => null,
                'order_id' => null,
                'examination_id' => null,
                'package_id' => null,
            ])->save();

            if ($orderId !== null) {
                $order = Order::query()->find($orderId);

                if ($order !== null) {
                    $workItems = OrderedExamination::query()->where('order_id', $order->id)->get();

                    foreach ($workItems as $workItem) {
                        // Dependents first (guards already proved none
                        // exist; delete defensively in case of races).
                        Result::query()->where('ordered_examination_id', $workItem->id)->delete();
                        Specimen::query()->where('ordered_examination_id', $workItem->id)->delete();
                    }

                    $counts['ordered_examinations'] += OrderedExamination::query()->where('order_id', $order->id)->delete();
                    $counts['order_items'] += OrderItem::query()->where('order_id', $order->id)->delete();
                    $counts['orders'] += $order->delete() ? 1 : 0;
                }
            }

            if ($visitId !== null) {
                $visit = Visit::query()->find($visitId);
                $counts['visits'] += ($visit !== null && $visit->delete()) ? 1 : 0;
            }

            if ($patientId !== null) {
                $patient = Patient::query()->find($patientId);
                $counts['patients'] += ($patient !== null && $patient->delete()) ? 1 : 0;
            }

            if ($packageId !== null) {
                $package = Package::query()->find($packageId);

                if ($package !== null) {
                    // Work items referencing this package's links must
                    // be detached first (restrictOnDelete FK).
                    OrderedExamination::query()
                        ->where('package_id', $package->id)
                        ->update(['package_item_id' => null]);
                    $counts['package_items'] += PackageItem::query()->where('package_id', $package->id)->delete();
                    $counts['packages'] += $package->delete() ? 1 : 0;
                }
            }

            if ($examinationId !== null) {
                $examination = Examination::query()->find($examinationId);

                if ($examination !== null) {
                    // Package links referencing this examination must
                    // go first (FK restrictOnDelete); detach any
                    // surviving work-item provenance, then delete.
                    OrderedExamination::query()
                        ->where('examination_id', $examination->id)
                        ->update(['package_item_id' => null]);
                    $counts['package_items'] += PackageItem::query()->where('examination_id', $examination->id)->delete();
                    $counts['examinations'] += $examination->delete() ? 1 : 0;
                }
            }

            $record->forceFill([
                'status' => ReconcileLegacyImportService::STATUS_ROLLED_BACK,
                'patient_id' => null,
                'visit_id' => null,
                'order_id' => null,
                'examination_id' => null,
                'package_id' => null,
            ])->save();

            return $counts;
        });
    }

    protected function guardActor(User $actor): void
    {
        if (! $actor->isActive()) {
            throw new InvalidArgumentException(
                'The rollback actor must be an active staff account.'
            );
        }
    }
}
