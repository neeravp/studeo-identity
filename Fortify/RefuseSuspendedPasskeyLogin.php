<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Laravel\Passkeys\Passkey;
use Studeo\Identity\Exceptions\AccountSuspendedException;
use Studeo\Identity\Models\UserProfile;

final class RefuseSuspendedPasskeyLogin
{
    public function __invoke(Request $request, mixed $user, Passkey $passkey): bool
    {
        if ($this->isSuspended($user)) {
            throw AccountSuspendedException::onPasskey();
        }

        return true;
    }

    private function isSuspended(mixed $user): bool
    {
        return $user instanceof Model && UserProfile::isUserSuspended($user);
    }
}
