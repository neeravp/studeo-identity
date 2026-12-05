<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\InputData;

final readonly class UpdateProfileInput extends InputData
{
    private const array SUPPORTED_FIELDS = ['bio', 'phone', 'timezone'];

    /**
     * @param  list<string>  $provided
     */
    protected function __construct(
        public ?string $bio = null,
        public ?string $phone = null,
        public ?string $timezone = null,
        public array $provided = [],
    ) {}

    public function has(string $field): bool
    {
        return in_array($field, $this->provided, true);
    }

    /**
     * @return array<string, string|null>
     */
    public function payload(): array
    {
        $payload = [];

        foreach ($this->provided as $field) {
            $payload[$field] = $this->fieldValue($field);
        }

        return $payload;
    }

    private function fieldValue(string $field): ?string
    {
        return match ($field) {
            'bio' => $this->bio,
            'phone' => $this->phone,
            'timezone' => $this->timezone,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromValidated(array $payload): self
    {
        $provided = array_values(array_intersect(array_keys($payload), self::SUPPORTED_FIELDS));

        return new self(
            bio: self::nullableString($payload['bio'] ?? null),
            phone: self::nullableString($payload['phone'] ?? null),
            timezone: self::nullableString($payload['timezone'] ?? null),
            provided: $provided,
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
