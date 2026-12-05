<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use InvalidArgumentException;
use ReflectionClass;
use Studeo\Identity\Support\PublicAction;

final class PublicActionReasons
{
    /**
     * @param  list<class-string>  $classes
     * @return list<class-string>
     */
    public static function invalidClasses(array $classes): array
    {
        $invalid = [];

        foreach ($classes as $className) {
            if (self::hasInvalidReason($className)) {
                $invalid[] = $className;
            }
        }

        return $invalid;
    }

    /**
     * @param  class-string  $className
     */
    public static function hasInvalidReason(string $className): bool
    {
        if (! class_exists($className)) {
            return false;
        }

        $ref = new ReflectionClass($className);
        $attributes = $ref->getAttributes(PublicAction::class);

        foreach ($attributes as $attribute) {
            try {
                $attribute->newInstance();
            } catch (InvalidArgumentException) {
                return true;
            }
        }

        return false;
    }
}
