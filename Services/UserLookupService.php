<?php

declare(strict_types=1);

namespace Studeo\Identity\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Contracts\UserLookupContract;
use Studeo\Identity\Data\AuthorData;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\UserKey;

final class UserLookupService implements UserLookupContract
{
    public function __construct(
        private AvatarStorage $avatars,
    ) {}

    public function findAuthor(int|string $id): ?AuthorData
    {
        $user = UserKey::find((string) $id);
        if ($user === null) {
            return null;
        }

        $profile = UserProfile::query()->forUser($user)->first();
        if ($profile === null) {
            return null;
        }

        return $this->buildAuthor($user, $profile);
    }

    public function findAuthorByUsername(string $username): ?AuthorData
    {
        $profile = $this->findActiveProfile($username);
        if ($profile === null) {
            return null;
        }

        $user = $profile->user;
        if (! $user instanceof Model) {
            return null;
        }

        return $this->buildAuthor($user, $profile);
    }

    public function hasRole(int|string $id, string $roleSlug): bool
    {
        if ($roleSlug === '') {
            return false;
        }

        $user = UserKey::find((string) $id);
        if ($user === null) {
            return false;
        }

        return Role::query()
            ->forSlug($roleSlug)
            ->whereHas('users', fn (Builder $query) => $query->whereKey($user->getKey()))
            ->exists();
    }

    private function findActiveProfile(string $username): ?UserProfile
    {
        $profile = UserProfile::query()->forUsername(trim($username))->first();
        if ($profile === null) {
            return null;
        }

        if ($profile->isSuspended()) {
            return null;
        }

        return $profile;
    }

    private function buildAuthor(Model $user, UserProfile $profile): AuthorData
    {
        $avatar = $this->avatars->present($profile->avatar);

        return new AuthorData(
            id: (string) $user->getKey(),
            name: (string) $user->getAttribute('name'),
            username: $profile->username,
            avatar: $avatar->url,
            avatarSrcset: $avatar->srcset,
        );
    }
}
