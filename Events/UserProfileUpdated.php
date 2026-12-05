<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

final readonly class UserProfileUpdated
{
    /**
     * @param  list<string>  $changedFields
     */
    public function __construct(
        public int|string $userId,
        public array $changedFields,
    ) {}
}
