<?php

declare(strict_types=1);

namespace Studeo\Identity\Database\Seeders;

use Illuminate\Database\Seeder;
use Studeo\Identity\Actions\DefineRolesAction;
use Studeo\Identity\Data\RoleDefinitionInput;

abstract class RoleDefinitionsSeeder extends Seeder
{
    public function __construct(
        private DefineRolesAction $defineRoles,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    abstract protected function roles(): array;

    public function run(): void
    {
        $definitions = [];

        foreach ($this->roles() as $role) {
            $definitions[] = RoleDefinitionInput::fromValidated($role);
        }

        ($this->defineRoles)($definitions);
    }
}
