<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'username', 'email', 'phone', 'password', 'role_id', 'branch_id', 'is_active'];

    protected $hidden = ['password', 'remember_token'];

    /** @var array<string,bool>|null resolved permission map (per request) */
    protected ?array $permissionMap = null;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Extra branches the user may work in (besides the home branch). */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    /** @return int[] home branch + extra branches */
    public function branchIds(): array
    {
        return array_values(array_unique(array_filter(array_merge([(int) $this->branch_id], $this->branches()->pluck('branches.id')->map(fn ($i) => (int) $i)->all()))));
    }

    /** Per-user overrides (pivot "allowed") */
    public function permissionOverrides(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class)->withPivot('allowed');
    }

    public function isOwner(): bool
    {
        return $this->role?->slug === Role::OWNER;
    }

    public function isCashier(): bool
    {
        return $this->role?->slug === Role::CASHIER;
    }

    /** Owner & company manager see every branch */
    public function hasAllBranches(): bool
    {
        return (bool) $this->role?->all_branches;
    }

    public function canAccessBranch(?int $branchId): bool
    {
        if ($branchId === null) {
            return false;
        }

        return $this->hasAllBranches() || (int) $this->branch_id === $branchId || in_array($branchId, $this->branchIds(), true);
    }

    /**
     * Resolved permission map: key => bool for every permission in the system.
     */
    public function permissionMap(): array
    {
        if ($this->permissionMap !== null) {
            return $this->permissionMap;
        }

        $this->loadMissing(['role.permissions', 'permissionOverrides']);
        $all = Permission::query()->get(['id', 'key', 'is_sensitive']);
        $rolePerms = $this->role?->permissions->pluck('key')->flip() ?? collect();
        $overrides = $this->permissionOverrides->mapWithKeys(fn ($p) => [$p->key => (bool) $p->pivot->allowed]);

        $map = [];
        foreach ($all as $perm) {
            if ($this->isOwner()) {
                $map[$perm->key] = true;
                continue;
            }

            $allowed = $overrides->has($perm->key)
                ? $overrides[$perm->key]
                : $rolePerms->has($perm->key);

            // Hard rule: sensitive operations are never available to cashiers.
            if ($perm->is_sensitive && $this->isCashier()) {
                $allowed = false;
            }

            $map[$perm->key] = $allowed;
        }

        return $this->permissionMap = $map;
    }

    public function hasPermission(string $key): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return $this->permissionMap()[$key] ?? false;
    }

    public function flushPermissionCache(): void
    {
        $this->permissionMap = null;
        $this->unsetRelation('role');
        $this->unsetRelation('permissionOverrides');
    }
}
