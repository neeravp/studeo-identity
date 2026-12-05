<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccountCreator
{
    public function __construct(
        private UserProfileAllocator $profileAllocator,
    ) {}

    /**
     * Creates the host user and its profile in one transaction and runs $within on the new user
     * inside it. A duplicate address that slips past the validation is answered as a validation
     * error on `email`.
     *
     * @param  Closure(Model): void  $within
     */
    public function create(
        string $name,
        string $email,
        string $passwordHash,
        Closure $within,
        ?CarbonInterface $invitedAt = null,
    ): Model {
        try {
            return DB::transaction(function () use ($name, $email, $passwordHash, $within, $invitedAt) {
                $user = UserKey::model()->newQuery()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $passwordHash,
                ]);
                $this->profileAllocator->allocate($user, $invitedAt);
                $within($user);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => [trans('validation.unique', ['attribute' => 'email'])],
            ]);
        }
    }
}
