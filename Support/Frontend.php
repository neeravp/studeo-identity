<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

final readonly class Frontend
{
    public function __construct(
        public string $key,
        public string $label,
        public string $package,
        public string $installCommand,
    ) {}
}
