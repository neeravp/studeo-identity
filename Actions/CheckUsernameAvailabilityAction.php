<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\Availability;
use Studeo\Identity\Support\AvailabilityLimit;
use Studeo\Identity\Support\UsernameFormat;

final readonly class CheckUsernameAvailabilityAction
{
    public function __construct(
        private UsernameFormat $format,
        private AvailabilityLimit $limit,
    ) {}

    /**
     * Answers as the Action that changes the username would, for the same user: the reserved words, the format, the own name, the cooldown and the names that others hold.
     */
    public function __invoke(Authenticatable $actor, Model $user, string $username): Availability
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);
        $this->limit->consume();

        return $this->answer($user, $this->format->normalize($username));
    }

    private function answer(Model $user, string $username): Availability
    {
        $refusal = $this->ofFormat($username);

        if ($refusal !== null) {
            return $refusal;
        }

        $profile = UserProfile::query()->forUser($user)->first();

        return match (true) {
            $profile?->username === $username => Availability::Unchanged,
            $profile?->isInUsernameCooldown() === true => Availability::Cooldown,
            UserProfile::isUsernameTaken($username, $user) => Availability::Taken,
            default => Availability::Available,
        };
    }

    private function ofFormat(string $username): ?Availability
    {
        return match (true) {
            $this->format->isReserved($username) => Availability::Reserved,
            ! $this->format->isValid($username) => Availability::InvalidFormat,
            default => null,
        };
    }
}
