<?php

declare(strict_types=1);

namespace Studeo\Identity\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\DefaultRole;
use Studeo\Identity\Support\OwnerRole;

final class IdentityRolesSeeder extends Seeder
{
    public function __construct(
        private DefaultRole $defaultRole,
        private OwnerRole $ownerRole,
    ) {}

    public function run(): void
    {
        $this->seedAdminRole();
        $this->seedDefaultRole();
    }

    private function seedAdminRole(): void
    {
        $this->ensureRoleExists($this->ownerRole->slug());
    }

    private function seedDefaultRole(): void
    {
        $defaultSlug = $this->defaultRole->slug();

        if ($defaultSlug === null) {
            return;
        }

        $this->ensureRoleExists($defaultSlug);
    }

    private function ensureRoleExists(string $slug): void
    {
        Role::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => Str::headline($slug)]
        );
    }
}
