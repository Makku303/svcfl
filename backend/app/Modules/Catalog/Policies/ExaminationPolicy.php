<?php

namespace App\Modules\Catalog\Policies;

use App\Modules\Catalog\Models\Examination;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Models\User;

/**
 * Server-side authorization for examinations (C2-T1).
 *
 * Catalog administration requires the manage_catalog permission
 * (catalog_administrator only, B1-T1 matrix). Viewing the catalog
 * requires manage_catalog or place_orders: ordering staff must be
 * able to browse selectable examinations, while catalog managers
 * administer them. Deletion is never permitted through the catalog
 * API: entries are deactivated instead, preserving history and
 * order references. hasPermissionTo() fails closed for
 * inactive/role-less accounts.
 */
class ExaminationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo(PermissionName::ManageCatalog)
            || $user->hasPermissionTo(PermissionName::PlaceOrders);
    }

    public function view(User $user, Examination $examination): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermissionTo(PermissionName::ManageCatalog);
    }

    public function update(User $user, Examination $examination): bool
    {
        return $user->hasPermissionTo(PermissionName::ManageCatalog);
    }

    public function delete(User $user, Examination $examination): bool
    {
        return false;
    }

    public function restore(User $user, Examination $examination): bool
    {
        return false;
    }

    public function forceDelete(User $user, Examination $examination): bool
    {
        return false;
    }
}
