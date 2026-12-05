<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class ResetPasswordInput extends InputData
{
    protected function __construct(
        public string $password,
        public string $passwordConfirmation,
        public mixed $removePasskeys = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            password: (string) ($payload['password'] ?? ''),
            passwordConfirmation: (string) ($payload['password_confirmation'] ?? $payload['passwordConfirmation'] ?? ''),
            removePasskeys: $payload['remove_passkeys'] ?? null,
        );
    }
}
