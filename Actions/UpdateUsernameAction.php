<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Events\UsernameChanged;
use Studeo\Identity\Models\UsernameReservation;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\UsernameFormat;
use Studeo\Identity\Support\UserProfileAllocator;

final readonly class UpdateUsernameAction
{
    public function __construct(
        private UsernameFormat $format,
        private UserProfileAllocator $allocator,
    ) {}

    public function __invoke(Authenticatable $actor, Model $user, string $username): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        $new = $this->format->normalize($username);
        $this->ensureValidFormat($new);

        $old = $this->performUpdate($user, $new);

        $this->dispatchChangedEvent($user, $old, $new);
    }

    private function ensureValidFormat(string $username): void
    {
        if (! $this->format->isValid($username)) {
            throw ValidationException::withMessages([
                'username' => ['The username is not valid.'],
            ]);
        }
    }

    private function performUpdate(Model $user, string $new): ?string
    {
        try {
            return DB::transaction(fn (): ?string => $this->updateProfileTransaction($user, $new));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'username' => ['The username has already been taken.'],
            ]);
        }
    }

    private function updateProfileTransaction(Model $user, string $new): ?string
    {
        $this->allocator->ensureFor($user);
        $profile = UserProfile::query()->forUser($user)->lockForUpdate()->firstOrFail();

        if ($profile->username === $new) {
            return null;
        }

        $this->ensureCooldownElapsed($profile);
        $this->ensureNotTaken($user, $new);

        return $this->transitionUsername($user, $profile, $new);
    }

    private function transitionUsername(Model $user, UserProfile $profile, string $new): string
    {
        $old = $profile->username;
        UsernameReservation::reserve($old, $user);
        $this->applyUsername($profile, $new);
        $this->releaseOwnReservation($user, $new);

        return $old;
    }

    private function applyUsername(UserProfile $profile, string $new): void
    {
        $profile->username = $new;
        $profile->username_changed_at = now();
        $profile->save();
    }

    private function releaseOwnReservation(Model $user, string $new): void
    {
        UsernameReservation::query()->forUsername($new)->heldBy($user)->delete();
    }

    private function ensureCooldownElapsed(UserProfile $profile): void
    {
        if ($profile->isInUsernameCooldown()) {
            throw ValidationException::withMessages([
                'username' => ['You can change your username again later.'],
            ]);
        }
    }

    private function ensureNotTaken(Model $user, string $new): void
    {
        if (UserProfile::isUsernameTaken($new, $user)) {
            throw ValidationException::withMessages([
                'username' => ['The username has already been taken.'],
            ]);
        }
    }

    private function dispatchChangedEvent(Model $user, ?string $old, string $new): void
    {
        if ($old === null) {
            return;
        }

        event(new UsernameChanged($user, $old, $new));
    }
}
