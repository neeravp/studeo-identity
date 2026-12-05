<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class CreateUserInput extends InputData
{
    /**
     * @param  list<string>  $roles
     */
    protected function __construct(
        public string $name,
        public string $email,
        public array $roles,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        /** @var list<string> $roles */
        $roles = array_values(array_filter(
            (array) ($payload['roles'] ?? []),
            static fn (mixed $role): bool => is_string($role)
        ));

        return new self(
            name: (string) ($payload['name'] ?? ''),
            email: (string) ($payload['email'] ?? ''),
            roles: $roles,
        );
    }
}
