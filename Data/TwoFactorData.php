<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

/**
 * What a user may see of their own two-factor authentication. The secret key and the QR code are given only while the secret is NOT confirmed (the
 * set-up); the recovery codes are given as long as the user has a secret.
 */
final readonly class TwoFactorData extends OutputData
{
    /**
     * @param  list<string>  $recoveryCodes
     */
    public function __construct(
        public bool $enabled,
        public bool $confirmed,
        public ?string $qrCodeSvg,
        public ?string $qrCodeUrl,
        public ?string $secretKey,
        public array $recoveryCodes,
    ) {}
}
