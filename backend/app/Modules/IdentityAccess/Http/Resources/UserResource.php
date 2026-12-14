<?php

namespace App\Modules\IdentityAccess\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Staff-account representation for API responses (B1-T2).
 *
 * Exposes identity, role, account status, and the permission names the
 * account currently holds. Never exposes password hashes or tokens.
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->resource;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->name->value,
            'account_status' => $user->account_status->value,
            'permissions' => $user->isActive() && $user->role !== null
                ? $user->role->permissions->map(fn ($permission) => $permission->name->value)->values()->all()
                : [],
            'activated_at' => $user->activated_at?->toISOString(),
            'deactivated_at' => $user->deactivated_at?->toISOString(),
            'created_at' => $user->created_at?->toISOString(),
            'updated_at' => $user->updated_at?->toISOString(),
        ];
    }
}
