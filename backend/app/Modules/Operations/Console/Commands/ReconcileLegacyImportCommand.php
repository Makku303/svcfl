<?php

namespace App\Modules\Operations\Console\Commands;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Models\LegacyReconciliationRun;
use App\Modules\Operations\Services\ReconcileLegacyImportService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Legacy reconciliation command (B3-T3).
 *
 * Usage:
 *   php artisan legacy:reconcile --dry-run [--json]
 *   php artisan legacy:reconcile --actor=<user id> [--json]
 *   php artisan legacy:reconcile --sign-off=<run id> --actor=<user id> [--notes=...]
 *
 * Compares legacy source counts with migrated target records and
 * reports unexplained differences, pending exceptions, source drift,
 * and duplicate-patient candidates. The verdict is `reconciled` only
 * with zero unexplained differences and zero pending exceptions
 * (A1-D13); otherwise exceptions are listed for explicit sign-off.
 * Reconciliation never edits migrated records and never merges
 * patients. See docs/B3-T3-RECONCILIATION-AND-CUTOVER.md.
 */
class ReconcileLegacyImportCommand extends Command
{
    protected $signature = 'legacy:reconcile
                            {--dry-run : Report without writing target records (run row only)}
                            {--actor= : Accountable staff user id (required unless --dry-run)}
                            {--sign-off= : Reconciliation run id to sign off}
                            {--notes= : Sign-off notes}
                            {--json : Output the report as JSON}';

    protected $description = 'Reconcile migrated legacy records against the legacy source';

    public function handle(ReconcileLegacyImportService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $actorId = $this->option('actor');
        $signOffId = $this->option('sign-off');

        $actor = null;

        if ($actorId !== null && $actorId !== '') {
            $actor = User::query()->find($actorId);

            if ($actor === null) {
                $this->error('No staff user exists with id '.$actorId.'.');

                return self::FAILURE;
            }
        }

        try {
            if ($signOffId !== null && $signOffId !== '') {
                if ($actor === null) {
                    $this->error('Sign-off requires --actor.');

                    return self::FAILURE;
                }

                $run = LegacyReconciliationRun::query()->find($signOffId);

                if ($run === null) {
                    $this->error('No reconciliation run exists with id '.$signOffId.'.');

                    return self::FAILURE;
                }

                $result = $service->signOff($actor, $run, $this->option('notes'));

                if ($this->option('json')) {
                    $this->line(json_encode($result, JSON_PRETTY_PRINT) ?: '{}');

                    return self::SUCCESS;
                }

                $this->info($result['dual_sign_off_complete']
                    ? 'Reconciliation run '.$result['run_id'].' dual sign-off complete (staff '.$result['signed_off_by'].' and '.$result['second_signed_off_by'].').'
                    : 'Reconciliation run '.$result['run_id'].' first sign-off recorded by staff '.$result['signed_off_by'].'; a second, different accountable staff member must sign off.');

                return self::SUCCESS;
            }

            $report = $service->reconcile($actor, $dryRun);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Legacy reconciliation failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT) ?: '{}');

            return self::SUCCESS;
        }

        $this->info($dryRun ? 'Legacy reconciliation dry run complete (no target records written).' : 'Legacy reconciliation complete.');

        $this->table(
            ['Source', 'Legacy', 'Migrated'],
            [
                ['diagnostics', $report['sources']['diagnostics']['source'], $report['sources']['diagnostics']['target']],
                ['packages', $report['sources']['packages']['source'], $report['sources']['packages']['target']],
                ['examinations', $report['sources']['examinations']['source'], $report['sources']['examinations']['target']],
            ],
        );

        $this->line('Verdict: '.$report['verdict']);
        $this->line('Pending exceptions: '.count($report['exceptions']));
        $this->line('Unexplained differences: '.count($report['unexplained_differences']));
        $this->line('Source drift entries: '.count($report['source_drift']));
        $this->line('Duplicate-patient candidate groups: '.count($report['duplicate_candidates']));
        $this->line('Legacy users inventoried (not imported): '.$report['legacy_users_count']);
        $this->line('Legacy results rows inventoried (unsupported, not imported): '.$report['legacy_results_count']);

        foreach ($report['unexplained_differences'] as $difference) {
            $this->warn('['.$difference['code'].'] '.$difference['message']);
        }

        foreach ($report['exceptions'] as $exception) {
            $this->warn('['.$exception['source_table'].'] '.$exception['source_key'].' ('.$exception['status'].')');
        }

        return self::SUCCESS;
    }
}
