<?php

declare(strict_types=1);

namespace Studeo\Identity\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

final class UserAccountPolicy
{
    public function updateAccountDetails(Authenticatable $actor, Model $target): bool
    {
        return $actor instanceof Model && $actor->is($target);
    }

    public function updatePassword(Authenticatable $actor, Model $target): bool
    {
        return $actor instanceof Model && $actor->is($target);
    }

    public function updateProfile(Authenticatable $actor, Model $target): bool
    {
        return $actor instanceof Model && $actor->is($target);
    }
}
