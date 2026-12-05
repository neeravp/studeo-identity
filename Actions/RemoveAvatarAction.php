<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Events\UserProfileUpdated;
use Studeo\Identity\Jobs\DeleteStoredAvatar;
use Studeo\Identity\Models\UserProfile;

/**
 * Removes the avatar of a user, whether it is an uploaded picture or an https address. The
 * files of an uploaded picture are removed by a queued job after the change has committed.
 */
final readonly class RemoveAvatarAction
{
    public function __construct(
        private AvatarStorage $avatars,
    ) {}

    public function __invoke(Authenticatable&Model $actor, Authenticatable&Model $user): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        $previous = DB::transaction(fn (): ?string => $this->clearAvatar($user));

        if ($previous === null) {
            return;
        }

        DeleteStoredAvatar::releasing($previous, $this->avatars);

        $this->dispatchProfileUpdatedEvent($user);
    }

    /**
     * @return string|null the avatar that was removed, null when there was none
     */
    private function clearAvatar(Model $user): ?string
    {
        $profile = UserProfile::query()->forUser($user)->lockForUpdate()->first();

        if ($profile === null) {
            return null;
        }

        $previous = $profile->avatar;

        if ($previous === null) {
            return null;
        }

        $profile->forceFill(['avatar' => null])->save();

        return $previous;
    }

    private function dispatchProfileUpdatedEvent(Model $user): void
    {
        /** @var int|string $userId */
        $userId = $user->getKey();

        event(new UserProfileUpdated($userId, ['avatar']));
    }
}
