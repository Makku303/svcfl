<?php

namespace App\Modules\IdentityAccess\Models;

use App\Modules\IdentityAccess\Enums\AccountStatus;
use App\Modules\IdentityAccess\Enums\PermissionName;
use App\Modules\IdentityAccess\Enums\RoleName;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'account_status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'account_status' => AccountStatus::class,
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function isActive(): bool
    {
        return $this->account_status === AccountStatus::Active;
    }

    public function isSuspended(): bool
    {
        return $this->account_status === AccountStatus::Suspended;
    }

    public function isDeactivated(): bool
    {
        return $this->account_status === AccountStatus::Deactivated;
    }

    public function isPendingActivation(): bool
    {
        return $this->account_status === AccountStatus::PendingActivation;
    }

    public function hasRole(RoleName|string $role): bool
    {
        if ($this->role === null) {
            return false;
        }

        $name = $role instanceof RoleName ? $role->value : $role;

        return $this->role->name->value === $name;
    }

    /**
     * Permission check via the user's single primary role.
     *
     * Fail-closed: inactive accounts and accounts without a role hold no
     * permissions. B1-T2 wires this into Gate/policy enforcement; the
     * service layer uses it now for lifecycle authorization.
     */
    public function hasPermissionTo(PermissionName|string $permission): bool
    {
        if (! $this->isActive() || $this->role === null) {
            return false;
        }

        return $this->role->hasPermissionTo($permission);
    }

    /**
     * Laravel authorization hook: delegate ability checks to the role matrix.
     *
     * Returning null lets normal policy resolution continue for abilities
     * that are not permission names.
     */
    public function can($abilities, $arguments = []): bool
    {
        if (is_string($abilities) && PermissionName::tryFrom($abilities) !== null) {
            return $this->hasPermissionTo($abilities);
        }

        return parent::can($abilities, $arguments);
    }
}
