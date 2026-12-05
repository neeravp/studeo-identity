<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS)]
final class PublicAction
{
    public function __construct(
        public string $reason,
    ) {
        if (trim($this->reason) === '') {
            throw new InvalidArgumentException('PublicAction requires a non-empty reason.');
        }
    }
}
