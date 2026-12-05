<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Studeo\Identity\Actions\UpdateAccountDetailsAction;
use Studeo\Identity\Data\UpdateAccountDetailsInput;

final class UpdateAccountDetailsAdapter implements UpdatesUserProfileInformation
{
    public function __construct(
        private UpdateAccountDetailsAction $updateAccountDetailsAction,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(Model&Authenticatable $user, array $input): void
    {
        ($this->updateAccountDetailsAction)(
            $user,
            $user,
            UpdateAccountDetailsInput::fromValidated($input),
        );
    }
}
