<?php

namespace App\Modules\IdentityAccess\Events;

use App\Modules\IdentityAccess\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Domain event emitted by ManageStaffAccountService.
 *
 * B1-T3 attaches audit-event persistence by listening to these events;
 * no audit table is written in B1-T1.
 */
class StaffAccountCreated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public User $actor,
        public User $subject,
    ) {}
}
