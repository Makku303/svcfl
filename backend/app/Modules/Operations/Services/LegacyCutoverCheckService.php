<?php

namespace App\Modules\Operations\Services;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Models\LegacyImportRecord;
use App\Modules\Operations\Models\LegacyReconciliationRun;
use App\Modules\Results\Models\Result;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;

/**
 * Cutover readiness checks (B3-T3, A1-D13).
 *
 * Evaluates the gates that must pass before the authorized workflow
 * replaces the legacy paths:
 *
 * 1. Reconciliation: the latest completed reconciliation run is
 *    `reconciled`, or `exceptions_pending_sign_off` with dual
 *    sign-off recorded (two distinct accountable staff members,
 *    2026-12-15 standard, A1-D13).
 * 2. No pending import exceptions remain unsigned-off.
 * 3. No legacy-sourced result bypasses review/authorization: every
 *    result whose entry_source marks it legacy must be authorized by
 *    someone other than its entrant (A1-D06) before it may be
 *    released; released legacy results without authorization fail.
 * 4. Legacy result-entry routes are retired: the known legacy route
 *    names/paths (bloodtype submit, unauthenticated diagnostics
 *    search, public result pages) must not be registered in this
 *    application.
 *
 * The check is read-only: it writes nothing and changes no state. It
 * returns explicit pass/fail per gate with evidence counts, so a
 * failed gate is actionable rather than success-shaped.
 *
 * Design: docs/B3-T3-RECONCILIATION-AND-CUTOVER.md.
 */
class LegacyCutoverCheckService
{
    /**
     * Legacy route names/paths that must never be registered in the
     * new application (A1-T1 §3, A1-D13). Retirement means these
     * endpoints do not exist here at all — the authorized workflow
     * (E1–E3) is the only result-entry/release path.
     *
     * @var array<int, string>
     */
    protected const RETIRED_ROUTE_NAMES = [
        'results',
        'diagnostics.search',
        'express-diagnostics',
    ];

    /**
     * @var array<int, string>
     */
    protected const RETIRED_ROUTE_PATHS = [
        'diagnostics/search',
        'diagnostics/bloodtype',
        'admin-pages/diagnostics/bloodtype',
        'express-diagnostics',
    ];

    /**
     * @return array<string, mixed>
     */
    public function check(?User $actor = null): array
    {
        if ($actor !== null && ! $actor->isActive()) {
            throw new InvalidArgumentException(
                'The cutover-check actor must be an active staff account.'
            );
        }

        $gates = [
            'reconciliation' => $this->reconciliationGate(),
            'pending_exceptions' => $this->pendingExceptionsGate(),
            'legacy_result_bypass' => $this->legacyResultBypassGate(),
            'legacy_routes_retired' => $this->legacyRoutesGate(),
        ];

        $passed = collect($gates)->every(fn (array $gate) => $gate['passed']);

        return [
            'ready' => $passed,
            'gates' => $gates,
            'checked_at' => now()->toIso8601String(),
            'actor_id' => $actor?->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function reconciliationGate(): array
    {
        $run = LegacyReconciliationRun::query()
            ->where('status', 'completed')
            ->latest('id')
            ->first();

        if ($run === null) {
            return [
                'passed' => false,
                'detail' => 'No completed reconciliation run exists. Run legacy:reconcile before cutover.',
                'run_id' => null,
                'verdict' => null,
                'signed_off' => false,
            ];
        }

        $signedOff = $run->hasDualSignOff();

        $passed = $run->verdict === ReconcileLegacyImportService::VERDICT_RECONCILED
            || ($run->verdict === ReconcileLegacyImportService::VERDICT_EXCEPTIONS_PENDING && $signedOff);

        return [
            'passed' => $passed,
            'detail' => $passed
                ? 'Latest reconciliation run '.$run->id.' is acceptable for cutover.'
                : 'Latest reconciliation run '.$run->id.' has verdict '.$run->verdict.' without sign-off.',
            'run_id' => $run->id,
            'verdict' => $run->verdict,
            'signed_off' => $signedOff,
            'exception_count' => $run->exception_count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function pendingExceptionsGate(): array
    {
        $count = LegacyImportRecord::query()
            ->where('status', '!=', ReconcileLegacyImportService::STATUS_ROLLED_BACK)
            ->whereIn('status', [
                ImportLegacyRecordsService::STATUS_IMPORTED_WITH_EXCEPTIONS,
                ImportLegacyRecordsService::STATUS_FAILED,
            ])
            ->count();

        $signedOff = LegacyReconciliationRun::query()
            ->where('status', 'completed')
            ->whereNotNull('signed_off_by')
            ->whereNotNull('second_signed_off_by')
            ->exists();

        return [
            'passed' => $count === 0 || $signedOff,
            'detail' => $count === 0
                ? 'No import records carry pending exceptions.'
                : $count.' import record(s) carry pending exceptions'.($signedOff ? ' (covered by a signed-off reconciliation run).' : ' and no signed-off reconciliation run covers them.'),
            'pending_count' => $count,
            'signed_off' => $signedOff,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function legacyResultBypassGate(): array
    {
        $legacyResults = Result::query()
            ->where('entry_source', 'legacy_import')
            ->get();

        $violations = $legacyResults->filter(function (Result $result) {
            $releasedWithoutAuthorization = $result->status->value === 'released'
                && ($result->authorized_by === null || $result->authorized_at === null);

            $selfAuthorized = $result->authorized_by !== null
                && (int) $result->authorized_by === (int) $result->entered_by;

            return $releasedWithoutAuthorization || $selfAuthorized;
        })->count();

        return [
            'passed' => $violations === 0,
            'detail' => $violations === 0
                ? 'No legacy-sourced result bypasses review/authorization.'
                : $violations.' legacy-sourced result(s) bypass review/authorization (released without authorization or self-authorized).',
            'legacy_results' => $legacyResults->count(),
            'violations' => $violations,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function legacyRoutesGate(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            $uri = $route->uri();

            if ($name !== null && in_array($name, self::RETIRED_ROUTE_NAMES, true)) {
                $found[] = 'name:'.$name;
            }

            foreach (self::RETIRED_ROUTE_PATHS as $path) {
                if ($uri === $path || str_ends_with($uri, '/'.$path)) {
                    $found[] = 'path:'.$uri;
                }
            }
        }

        $found = array_values(array_unique($found));

        return [
            'passed' => $found === [],
            'detail' => $found === []
                ? 'No legacy result-entry or unauthenticated-search routes are registered.'
                : 'Retired legacy routes are still registered: '.implode(', ', $found).'.',
            'found' => $found,
        ];
    }
}
