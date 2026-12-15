<?php

namespace App\Modules\Operations\Console\Commands;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Services\LegacyRollbackService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Guarded legacy rollback command (B3-T3).
 *
 * Usage:
 *   php artisan legacy:rollback --actor=<user id> --dry-run [--json]
 *   php artisan legacy:rollback --actor=<user id> [--source-key=...] [--json]
 *
 * A dry run lists what would be deleted and every guard blocking it.
 * A real run deletes child-first per record in its own transaction,
 * refuses records with live dependents or workflow progress, and
 * marks import records rolled_back. See
 * docs/B3-T3-RECONCILIATION-AND-CUTOVER.md.
 */
class RollbackLegacyImportCommand extends Command
{
    protected $signature = 'legacy:rollback
                            {--dry-run : List the plan and guards without deleting anything}
                            {--actor= : Accountable staff user id (required)}
                            {--source-key= : Restrict to one source key}
                            {--json : Output the plan/result as JSON}';

    protected $description = 'Roll back migrated legacy records (guarded, child-first)';

    public function handle(LegacyRollbackService $service): int
    {
        $actorId = $this->option('actor');

        if ($actorId === null || $actorId === '') {
            $this->error('Rollback requires --actor.');

            return self::FAILURE;
        }

        $actor = User::query()->find($actorId);

        if ($actor === null) {
            $this->error('No staff user exists with id '.$actorId.'.');

            return self::FAILURE;
        }

        $sourceKey = $this->option('source-key');
        $sourceKeys = ($sourceKey !== null && $sourceKey !== '') ? [$sourceKey] : null;

        try {
            $result = $service->rollback($actor, (bool) $this->option('dry-run'), $sourceKeys);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Legacy rollback failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT) ?: '{}');

            return self::SUCCESS;
        }

        $this->info($result['dry_run'] ? 'Legacy rollback dry run complete (nothing deleted).' : 'Legacy rollback complete.');

        $this->line('Planned records: '.count($result['planned']));
        $this->line('Blocked records: '.count($result['blocked']));

        foreach ($result['blocked'] as $blocked) {
            foreach ($blocked['guards'] as $guard) {
                $this->warn('['.$blocked['source_key'].'] ['.$guard['code'].'] '.$guard['message']);
            }
        }

        if (! $result['dry_run']) {
            $this->line('Deleted: '.json_encode($result['deleted']));
        }

        return self::SUCCESS;
    }
}
