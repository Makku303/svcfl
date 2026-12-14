<?php

namespace App\Modules\IdentityAccess\Events;

use App\Modules\IdentityAccess\Enums\RoleName;
use App\Modules\IdentityAccess\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class StaffRoleChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public User $actor,
        public User $subject,
        public ?RoleName $previousRole,
        public RoleName $newRole,
    ) {}
}
