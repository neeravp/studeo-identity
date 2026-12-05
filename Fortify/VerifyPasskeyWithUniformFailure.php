<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

final class VerifyPasskeyWithUniformFailure extends VerifyPasskey
{
    public function __invoke(
        PublicKeyCredential $credential,
        PublicKeyCredentialRequestOptions $options,
        ?PasskeyUser $user = null
    ): Passkey {
        try {
            return parent::__invoke($credential, $options, $user);
        } catch (WebauthnException|InvalidPasskeyException) {
            throw InvalidPasskeyException::make('Unable to verify passkey. Please try again.');
        }
    }
}
