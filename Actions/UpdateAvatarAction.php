<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use SplFileInfo;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Events\UserProfileUpdated;
use Studeo\Identity\Exceptions\AvatarRejectedException;
use Studeo\Identity\Jobs\DeleteStoredAvatar;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\UserProfileAllocator;
use Throwable;

/**
 * Sets the avatar of a user to an uploaded picture. The store re-encodes the picture; the
 * profile keeps only the string that the store returns, and the picture it replaces is removed
 * by a queued job after the change has committed.
 */
final readonly class UpdateAvatarAction
{
    public function __construct(
        private UserProfileAllocator $allocator,
        private AvatarStorage $avatars,
    ) {}

    public function __invoke(Authenticatable&Model $actor, Authenticatable&Model $user, SplFileInfo $file): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        $stored = $this->storePicture($file);

        $this->keepOrDiscard($user, $stored);

        $this->dispatchProfileUpdatedEvent($user);
    }

    private function storePicture(SplFileInfo $file): string
    {
        try {
            return $this->avatars->store($file);
        } catch (AvatarRejectedException $rejected) {
            throw ValidationException::withMessages(['avatar' => $rejected->getMessage()]);
        }
    }

    private function keepOrDiscard(Model $user, string $stored): void
    {
        try {
            $previous = DB::transaction(fn (): ?string => $this->replaceAvatar($user, $stored));
        } catch (Throwable $failure) {
            DeleteStoredAvatar::dispatch($stored);

            throw $failure;
        }

        DeleteStoredAvatar::releasing($previous, $this->avatars);
    }

    private function replaceAvatar(Model $user, string $stored): ?string
    {
        $this->allocator->ensureFor($user);

        $profile = UserProfile::query()->forUser($user)->lockForUpdate()->firstOrFail();
        $previous = $profile->avatar;

        $profile->forceFill(['avatar' => $stored])->save();

        return $previous;
    }

    private function dispatchProfileUpdatedEvent(Model $user): void
    {
        /** @var int|string $userId */
        $userId = $user->getKey();

        event(new UserProfileUpdated($userId, ['avatar']));
    }
}
