<?php

declare(strict_types=1);

namespace Studeo\Identity\Database\Seeders;

use Illuminate\Database\Seeder;
use Studeo\Identity\Actions\AdministratorExistsAction;
use Studeo\Identity\Actions\CreateAdminAction;
use Studeo\Identity\Data\CreateAdminInput;

final class IdentityAdminSeeder extends Seeder
{
    public function __construct(
        private AdministratorExistsAction $administratorExists,
        private CreateAdminAction $createAdmin,
    ) {}

    public function run(): void
    {
        $config = config('identity.initial_admin');

        if ($this->shouldSkip($config)) {
            return;
        }

        $this->createInitialAdmin($config);
    }

    private function shouldSkip(mixed $config): bool
    {
        return $this->isInvalidConfig($config) || $this->hasExistingAdministrator();
    }

    private function isInvalidConfig(mixed $config): bool
    {
        return ! is_array($config)
            || ! is_string($config['name'] ?? null)
            || ($config['name'] ?? null) === ''
            || ! is_string($config['email'] ?? null)
            || ($config['email'] ?? null) === ''
            || ! is_string($config['password'] ?? null)
            || ($config['password'] ?? null) === '';
    }

    private function hasExistingAdministrator(): bool
    {
        return ($this->administratorExists)();
    }

    /**
     * @param  array{name: string, email: string, password: string}  $config
     */
    private function createInitialAdmin(array $config): void
    {
        $password = $config['password'];

        ($this->createAdmin)(CreateAdminInput::fromValidated([
            'name' => $config['name'],
            'email' => $config['email'],
            'password' => $password,
            'password_confirmation' => $password,
        ]));
    }
}
