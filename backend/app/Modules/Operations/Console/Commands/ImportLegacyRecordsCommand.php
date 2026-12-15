<?php

namespace App\Modules\Operations\Console\Commands;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Services\ImportLegacyRecordsService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Repeatable legacy import command (B3-T2).
 *
 * Usage:
 *   php artisan legacy:import --dry-run [--json]
 *   php artisan legacy:import --actor=<user id> [--json]
 *
 * A dry run reports what would be imported and every exception
 * (unsupported/ambiguous records) without writing target records.
 * A real run requires --actor: an active staff account recorded as
 * the importing actor (registered_by/ordered_by and audit actor).
 * Rerunning is safe: imported records are skipped, exception rows
 * are retried additively. See
 * docs/B3-T2-LEGACY-RECORD-MAPPING-AND-IMPORT.md.
 */
class ImportLegacyRecordsCommand extends Command
{
    protected $signature = 'legacy:import
                            {--dry-run : Report mapping and exceptions without writing target records}
                            {--actor= : Importing staff user id (required unless --dry-run)}
                            {--json : Output the run summary as JSON}';

    protected $description = 'Import legacy snapshot records (catalog and diagnostics intakes) into the LIS';

    public function handle(ImportLegacyRecordsService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $actorId = $this->option('actor');

        $actor = null;

        if ($actorId !== null && $actorId !== '') {
            $actor = User::query()->find($actorId);

            if ($actor === null) {
                $this->error('No staff user exists with id '.$actorId.'.');

                return self::FAILURE;
            }
        }

        try {
            $summary = $service->import($actor, $dryRun);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Legacy import failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT) ?: '{}');

            return self::SUCCESS;
        }

        $this->info($dryRun ? 'Legacy import dry run complete (no target records written).' : 'Legacy import complete.');

        $this->table(
            ['Source', 'Read', 'Imported', 'Skipped', 'Exceptions'],
            [
                ['packages', $summary['packages']['read'], $summary['packages']['imported'], $summary['packages']['skipped'], $summary['packages']['exceptions']],
                ['individualtest', $summary['examinations']['read'], $summary['examinations']['imported'], $summary['examinations']['skipped'], $summary['examinations']['exceptions']],
                ['diagnostics', $summary['diagnostics']['read'], $summary['diagnostics']['imported'], $summary['diagnostics']['skipped'], $summary['diagnostics']['exceptions']],
            ],
        );

        $this->line('Legacy users inventoried (not imported): '.$summary['legacy_users_count']);
        $this->line('Legacy results rows inventoried (unsupported, not imported): '.$summary['legacy_results_count']);

        foreach ($summary['exceptions'] as $exception) {
            $this->warn('['.$exception['code'].'] '.$exception['message']);
        }

        return self::SUCCESS;
    }
}
