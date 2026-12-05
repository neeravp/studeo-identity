<?php

declare(strict_types=1);

namespace Studeo\Identity\Models\Concerns;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Slug;
use Studeo\Identity\Support\Tables;

trait HasRoles
{
    /**
     * @return BelongsToMany<Role, $this>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Role::class,
            Tables::name('role_user'),
            'user_id',
            'role_id'
        )->withTimestamps();
    }

    public function hasRole(string $slug): bool
    {
        $roleSlug = Slug::normalize($slug);

        if ($this->relationLoaded('roles')) {
            return $this->roles->contains(fn (Role $role): bool => $role->slug === $roleSlug);
        }

        return $this->roles()->where('slug', $roleSlug)->exists();
    }
}
