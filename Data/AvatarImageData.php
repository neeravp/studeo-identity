<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class AvatarImageData extends OutputData
{
    public function __construct(
        public ?string $url,
        public ?string $srcset,
    ) {}
}
