<?php

declare(strict_types=1);

namespace Studeo\Identity\Data;

use Studeo\Identity\Support\OutputData;

final readonly class UserData extends OutputData
{
    /**
     * @param  list<string>  $roles
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $username,
        public string $email,
        public bool $emailVerified,
        public bool $twoFactorEnabled,
        public bool $hasPasskeys,
        public array $roles,
        public ?string $bio,
        public ?string $phone,
        public ?string $avatar,
        public ?string $avatarSrcset,
        public ?string $timezone,
        public ?PendingEmailData $pendingEmail,
    ) {}
}
