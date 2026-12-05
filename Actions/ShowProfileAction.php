<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Data\PendingEmailData;
use Studeo\Identity\Data\UserData;
use Studeo\Identity\Models\PendingEmailChange;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\SecondFactor;

final class ShowProfileAction
{
    public function __construct(
        private AvatarStorage $avatars,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user): UserData
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        /** @var UserProfile $profile */
        $profile = UserProfile::query()->forUser($user)->firstOrFail();

        return $this->buildUserData($user, $profile);
    }

    private function buildUserData(Model $user, UserProfile $profile): UserData
    {
        $avatar = $this->avatars->present($profile->avatar);

        return new UserData(
            id: (string) $user->getKey(),
            name: (string) $user->getAttribute('name'),
            username: $profile->username,
            email: (string) $user->getAttribute('email'),
            emailVerified: $user->getAttribute('email_verified_at') !== null,
            twoFactorEnabled: SecondFactor::hasConfirmedSecret($user),
            hasPasskeys: SecondFactor::hasPasskey($user),
            roles: $this->resolveRoleSlugs($user),
            bio: $profile->bio,
            phone: $profile->phone,
            avatar: $avatar->url,
            avatarSrcset: $avatar->srcset,
            timezone: $profile->timezone,
            pendingEmail: $this->pendingEmail($user),
        );
    }

    private function pendingEmail(Model $user): ?PendingEmailData
    {
        $change = PendingEmailChange::query()->pending()->forUser($user)->latest('id')->first();

        return $change === null ? null : new PendingEmailData(
            address: $change->new_email,
            confirmed: $change->confirmed_at !== null,
            appliesAt: $change->apply_after?->toIso8601String(),
        );
    }

    /**
     * @return list<string>
     */
    private function resolveRoleSlugs(Model $user): array
    {
        /** @var list<string> $slugs */
        $slugs = Role::query()
            ->whereHas('users', fn ($query) => $query->whereKey($user->getKey()))
            ->orderBy('slug')
            ->pluck('slug')
            ->values()
            ->all();

        return $slugs;
    }
}
