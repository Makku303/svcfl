<?php

namespace App\Modules\IdentityAccess\Events;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class StaffAccountDeactivated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public User $actor,
        public User $subject,
        public string $reason,
    ) {}
}
