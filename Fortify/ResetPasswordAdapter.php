<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Database\Eloquent\Model;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Studeo\Identity\Actions\ResetPasswordAction;
use Studeo\Identity\Data\ResetPasswordInput;

final class ResetPasswordAdapter implements ResetsUserPasswords
{
    public function __construct(
        private ResetPasswordAction $resetPasswordAction,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function reset(Model $user, array $input): void
    {
        ($this->resetPasswordAction)(
            $user,
            ResetPasswordInput::fromValidated($input),
        );
    }
}
