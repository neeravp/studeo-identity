<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class UpdateAccountDetailsInput extends InputData
{
    protected function __construct(
        public ?string $name = null,
        public ?string $email = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            name: isset($payload['name']) ? (string) $payload['name'] : null,
            email: isset($payload['email']) ? (string) $payload['email'] : null,
        );
    }
}
