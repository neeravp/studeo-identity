<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class AuthorData extends OutputData
{
    public function __construct(
        public string $id,
        public string $name,
        public string $username,
        public ?string $avatar,
        public ?string $avatarSrcset,
    ) {}
}
