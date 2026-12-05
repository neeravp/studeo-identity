<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class CreateRoleInput extends InputData
{
    protected function __construct(
        public string $name,
        public string $slug,
        public ?string $description = null,
        public ?string $tier = null,
        public ?string $domain = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            name: (string) ($payload['name'] ?? ''),
            slug: (string) ($payload['slug'] ?? ''),
            description: isset($payload['description']) && is_string($payload['description'])
                ? $payload['description']
                : null,
            tier: isset($payload['tier']) && is_string($payload['tier']) ? $payload['tier'] : null,
            domain: isset($payload['domain']) && is_string($payload['domain']) ? $payload['domain'] : null,
        );
    }
}
