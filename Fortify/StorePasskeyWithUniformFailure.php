<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

final class StorePasskeyWithUniformFailure extends StorePasskey
{
    public function __invoke(
        Authenticatable $user,
        string $name,
        PublicKeyCredential $credential,
        PublicKeyCredentialCreationOptions $options
    ): Passkey {
        try {
            return parent::__invoke($user, $name, $credential, $options);
        } catch (WebauthnException|InvalidPasskeyException) {
            throw InvalidPasskeyException::make('Unable to register passkey. Please try again.');
        }
    }
}
