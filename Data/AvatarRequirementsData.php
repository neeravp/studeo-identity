<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

/**
 * The size of the picture that a frontend crops to (the largest the store keeps) and the most
 * bytes it accepts. The store holds its own sizes; nothing here is read from a request.
 */
final readonly class AvatarRequirementsData extends OutputData
{
    public function __construct(
        public int $width,
        public int $height,
        public int $maxBytes,
    ) {}
}
