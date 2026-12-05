<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class RegisterUserInput extends InputData
{
    protected function __construct(
        public string $name,
        public string $email,
        public string $password,
        public string $passwordConfirmation,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            name: (string) ($payload['name'] ?? ''),
            email: (string) ($payload['email'] ?? ''),
            password: (string) ($payload['password'] ?? ''),
            passwordConfirmation: (string) ($payload['password_confirmation'] ?? $payload['passwordConfirmation'] ?? ''),
        );
    }
}
