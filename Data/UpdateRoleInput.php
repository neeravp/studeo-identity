<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class UpdateRoleInput extends InputData
{
    protected function __construct(
        public string $name,
        public ?string $description = null,
        public ?string $tier = null,
        public ?string $domain = null,
        public bool $domainGiven = false,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        return new self(
            name: (string) ($payload['name'] ?? ''),
            description: isset($payload['description']) && is_string($payload['description'])
                ? $payload['description']
                : null,
            tier: isset($payload['tier']) && is_string($payload['tier']) ? $payload['tier'] : null,
            domain: isset($payload['domain']) && is_string($payload['domain']) ? $payload['domain'] : null,
            domainGiven: array_key_exists('domain', $payload),
        );
    }
}
