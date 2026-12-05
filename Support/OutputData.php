<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Str;
use JsonSerializable;
use ReflectionClass;
use ReflectionProperty;

/**
 * @implements Arrayable<string, mixed>
 */
abstract readonly class OutputData implements Arrayable, JsonSerializable
{
    /**
     * Convert the OutputData instance to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $reflection = new ReflectionClass($this);
        $properties = $reflection->getProperties(ReflectionProperty::IS_PUBLIC);
        $array = [];

        foreach ($properties as $property) {
            $value = $property->getValue($this);
            $key = Str::snake($property->getName());
            $array[$key] = $value instanceof Arrayable ? $value->toArray() : $value;
        }

        return $array;
    }

    /**
     * Serialize the OutputData to JSON.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
