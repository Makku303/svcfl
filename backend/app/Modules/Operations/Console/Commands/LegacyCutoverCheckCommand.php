<?php

namespace App\Modules\Operations\Console\Commands;

use App\Modules\IdentityAccess\Models\User;
use App\Modules\Operations\Services\LegacyCutoverCheckService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Cutover readiness check command (B3-T3).
 *
 * Usage:
 *   php artisan legacy:cutover-check [--actor=<user id>] [--json]
 *
 * Read-only: evaluates reconciliation/sign-off, pending exceptions,
 * legacy result bypass, and retired legacy routes. Exits non-zero
 * when any gate fails so cutover scripts cannot mistake a blocked
 * cutover for success. See docs/B3-T3-RECONCILIATION-AND-CUTOVER.md.
 */
class LegacyCutoverCheckCommand extends Command
{
    protected $signature = 'legacy:cutover-check
                            {--actor= : Accountable staff user id (optional)}
                            {--json : Output the check result as JSON}';

    protected $description = 'Check legacy cutover readiness gates';

    public function handle(LegacyCutoverCheckService $service): int
    {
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
            $result = $service->check($actor);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Legacy cutover check failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT) ?: '{}');

            return $result['ready'] ? self::SUCCESS : self::FAILURE;
        }

        $this->info($result['ready'] ? 'Legacy cutover check passed.' : 'Legacy cutover check FAILED.');

        foreach ($result['gates'] as $name => $gate) {
            $this->line(($gate['passed'] ? '[PASS] ' : '[FAIL] ').$name.': '.$gate['detail']);
        }

        return $result['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
