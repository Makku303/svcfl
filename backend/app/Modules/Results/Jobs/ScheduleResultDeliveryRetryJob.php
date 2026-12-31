<?php

namespace App\Modules\Results\Jobs;

use App\Modules\Results\Models\ResultDeliveryAttempt;
use App\Modules\Results\Services\ManageResultDeliveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ScheduleResultDeliveryRetryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(
        public int $attemptId,
    ) {}

    public function handle(ManageResultDeliveryService $delivery): void
    {
        $attempt = ResultDeliveryAttempt::query()->find($this->attemptId);

        if ($attempt !== null) {
            $delivery->scheduleRetry($attempt);
        }
    }
}
