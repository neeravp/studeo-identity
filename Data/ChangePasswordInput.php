<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class ChangePasswordInput extends InputData
{
    protected function __construct(
        public string $currentPassword,
        public string $password,
        public string $passwordConfirmation,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            currentPassword: (string) ($payload['current_password'] ?? $payload['currentPassword'] ?? ''),
            password: (string) ($payload['password'] ?? ''),
            passwordConfirmation: (string) ($payload['password_confirmation'] ?? $payload['passwordConfirmation'] ?? ''),
        );
    }
}
