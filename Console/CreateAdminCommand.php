<?php

declare(strict_types=1);

namespace Studeo\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\AdministratorExistsAction;
use Studeo\Identity\Actions\CreateAdminAction;
use Studeo\Identity\Data\CreateAdminInput;
use Studeo\Identity\Exceptions\AdministratorExistsException;
use Studeo\Identity\Exceptions\RoleNotFoundException;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

final class CreateAdminCommand extends Command
{
    protected $signature = 'identity:admin';

    protected $description = 'Create the initial administrator account.';

    public function handle(AdministratorExistsAction $exists, CreateAdminAction $create): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('The identity:admin command requires an interactive terminal. Use IdentityAdminSeeder for unattended environments.');

            return Command::FAILURE;
        }

        if ($exists()) {
            $this->info('An administrator already exists. No action was taken.');

            return Command::SUCCESS;
        }

        $input = $this->promptForAdminDetails();

        return $this->executeAdminCreation($create, $input);
    }

    private function promptForAdminDetails(): CreateAdminInput
    {
        $name = text(label: 'Name', required: true);
        $email = text(label: 'Email', required: true);
        $password = password(label: 'Password', required: true);
        $passwordConfirmation = password(label: 'Confirm password', required: true);

        return CreateAdminInput::fromValidated([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ]);
    }

    private function executeAdminCreation(CreateAdminAction $create, CreateAdminInput $input): int
    {
        try {
            $create($input);
        } catch (ValidationException $e) {
            return $this->handleValidationError($e);
        } catch (RoleNotFoundException $e) {
            return $this->handleRoleNotFound($e);
        } catch (AdministratorExistsException) {
            return $this->handleExistingAdministrator();
        }

        $this->info('Administrator created successfully.');

        return Command::SUCCESS;
    }

    private function handleValidationError(ValidationException $e): int
    {
        $this->displayValidationErrors($e);

        return Command::FAILURE;
    }

    private function handleRoleNotFound(RoleNotFoundException $e): int
    {
        $this->error($e->getMessage().' Run Studeo\Identity\Database\Seeders\IdentityRolesSeeder first.');

        return Command::FAILURE;
    }

    private function handleExistingAdministrator(): int
    {
        $this->info('An administrator already exists. No action was taken.');

        return Command::SUCCESS;
    }

    private function displayValidationErrors(ValidationException $e): void
    {
        foreach ($e->errors() as $messages) {
            $this->displayFieldErrors($messages);
        }
    }

    /**
     * @param  list<string>  $messages
     */
    private function displayFieldErrors(array $messages): void
    {
        foreach ($messages as $message) {
            $this->error($message);
        }
    }
}
