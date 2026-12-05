<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class UserProfileAllocator
{
    private const int MAX_PROFILE_ATTEMPTS = 5;

    public function __construct(
        private UsernameGenerator $usernameGenerator,
    ) {}

    public function allocate(Model $user, ?CarbonInterface $invitedAt = null): void
    {
        $this->createProfileWithUniqueUsername($user, $invitedAt);
    }

    public function ensureFor(Model $user): void
    {
        if (DB::table(Tables::name('user_profiles'))->where('user_id', $user->getKey())->exists()) {
            return;
        }

        $this->allocate($user);
    }

    private function createProfileWithUniqueUsername(
        Model $user,
        ?CarbonInterface $invitedAt,
        int $attemptsLeft = self::MAX_PROFILE_ATTEMPTS,
    ): void {
        if ($attemptsLeft <= 0) {
            throw new RuntimeException(
                'Failed to allocate a unique username after maximum attempts.'
            );
        }

        if ($this->attemptProfileCreation($user, $invitedAt)) {
            return;
        }

        $this->createProfileWithUniqueUsername($user, $invitedAt, $attemptsLeft - 1);
    }

    private function attemptProfileCreation(Model $user, ?CarbonInterface $invitedAt): bool
    {
        $username = strtolower($this->usernameGenerator->generate());

        if ($this->isUsernameReservedInDatabase($username)) {
            return false;
        }

        return $this->tryInsertProfile($user, $username, $invitedAt);
    }

    private function isUsernameReservedInDatabase(string $username): bool
    {
        return DB::table(Tables::name('username_reservations'))
            ->where('username', $username)
            ->where('reserved_until', '>', now())
            ->exists();
    }

    private function tryInsertProfile(Model $user, string $username, ?CarbonInterface $invitedAt): bool
    {
        try {
            DB::transaction(function () use ($user, $username, $invitedAt) {
                $timestamp = now();

                DB::table(Tables::name('user_profiles'))->insert([
                    'user_id' => $user->getKey(),
                    'username' => $username,
                    'invited_at' => $invitedAt,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            });

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}
