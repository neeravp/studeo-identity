<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Database\Eloquent\Model;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Studeo\Identity\Actions\RegisterUserAction;
use Studeo\Identity\Data\RegisterUserInput;

final class CreateNewUserAdapter implements CreatesNewUsers
{
    public function __construct(
        private RegisterUserAction $registerUserAction,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): Model
    {
        return ($this->registerUserAction)(
            RegisterUserInput::fromValidated($input)
        );
    }
}
