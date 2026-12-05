<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use Studeo\Identity\Actions\ChangePasswordAction;
use Studeo\Identity\Data\ChangePasswordInput;

final class ChangePasswordAdapter implements UpdatesUserPasswords
{
    public function __construct(
        private ChangePasswordAction $changePasswordAction,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Model&Authenticatable $user, array $input): void
    {
        ($this->changePasswordAction)(
            $user,
            $user,
            ChangePasswordInput::fromValidated($input),
        );
    }
}
