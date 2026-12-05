<?php

declare(strict_types=1);

namespace Studeo\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Laravel\Fortify\Features;
use Studeo\Identity\Support\AuthScaffolding;
use Studeo\Identity\Support\Frontend;
use Studeo\Identity\Support\FrontendCatalogue;
use Studeo\Identity\Support\FrontendConstraint;
use Studeo\Identity\Support\InstalledPackages;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;

final class InstallCommand extends Command
{
    private const CONFIRM_LINE = "Features::twoFactorAuthentication(['confirm' => true]),";

    private const EMAIL_VERIFICATION_LINE = 'Features::emailVerification(),';

    /** The home that Fortify publishes: a page that a new Laravel application does not have. */
    private const FORTIFY_PLACEHOLDER_HOME = '/home';

    private const REQUIRE_TIMEOUT_SECONDS = 600;

    private const MIGRATION_NAMES = ['add_two_factor_columns_to_users_table', 'create_passkeys_table'];

    protected $signature = 'identity:install {--force : Go on although other sign-in code was found} {--frontend= : The frontend to require: none, livewire or inertia}';

    protected $description = 'Set the application up for Identity.';

    /**
     * @param  string  $screenAfterSignIn  The path of the screen that follows a sign-in, which the provider gives from `Screens`.
     */
    public function __construct(private readonly string $screenAfterSignIn)
    {
        parent::__construct();
    }

    public function handle(
        AuthScaffolding $scaffolding,
        FrontendCatalogue $catalogue,
        FrontendConstraint $constraint,
        InstalledPackages $installed,
    ): int {
        if ($this->laravel->environment('production')) {
            $this->error('identity:install does not run in the production environment.');

            return Command::FAILURE;
        }

        if ($this->refusedBecauseOfFrontendOption($catalogue) || $this->refusedBecauseOfScaffolding($scaffolding)) {
            return Command::FAILURE;
        }

        $this->setUpFortifyConfiguration();
        $this->publishFortifyMigrations();
        $this->offerToMigrate();

        return $this->installFrontend($catalogue, $constraint, $installed);
    }

    private function refusedBecauseOfFrontendOption(FrontendCatalogue $catalogue): bool
    {
        $option = $this->option('frontend');

        if (! is_string($option) || $option === 'none' || $catalogue->find($option) !== null) {
            return false;
        }

        $this->error("Unknown frontend [{$option}]. Use none, livewire or inertia.");

        return true;
    }

    private function refusedBecauseOfScaffolding(AuthScaffolding $scaffolding): bool
    {
        $found = $scaffolding->found();

        if ($found === [] || $this->option('force')) {
            return false;
        }

        foreach ($found as $description) {
            $this->error("Found: {$description}.");
        }

        $this->error('Identity would build on top of it. Run the command again with --force to go on anyway.');

        return true;
    }

    /**
     * A published file is never rewritten. A file that this run publishes is the one Fortify ships,
     * which already turns confirmation on, and it is read back so that the check below sees it.
     */
    private function setUpFortifyConfiguration(): void
    {
        $path = config_path('fortify.php');

        if (is_file($path)) {
            $this->line('config/fortify.php exists; it is not changed.');
        } else {
            $this->callSilently('vendor:publish', ['--tag' => 'fortify-config']);
            $turnedOn = $this->turnEmailVerificationOn($path);
            $homeSet = $this->setHomeToTheScreenAfterSignIn($path);
            config()->set('fortify', require $path);
            $this->line('Published config/fortify.php.');
            $turnedOn && $this->line('Turned email verification on in config/fortify.php.');
            $homeSet && $this->line("Set home to '{$this->screenAfterSignIn}' in config/fortify.php: a user who signs in, registers or verifies the address lands there. Change it to land elsewhere.");
        }

        $this->reportTwoFactorConfirmation();
        $this->reportEmailVerification();
        $this->reportHome();
    }

    /**
     * Fortify publishes the home of a new application, which has no such page. The file that this run has just published gets the screen that follows a
     * sign-in; the host changes it there.
     */
    private function setHomeToTheScreenAfterSignIn(string $path): bool
    {
        $published = (string) file_get_contents($path);
        $changed = str_replace("'home' => '".self::FORTIFY_PLACEHOLDER_HOME."',", "'home' => '{$this->screenAfterSignIn}',", $published);

        file_put_contents($path, $changed);

        return $changed !== $published;
    }

    private function reportHome(): void
    {
        if (config('fortify.home') !== self::FORTIFY_PLACEHOLDER_HOME) {
            return;
        }

        $this->warn("home is '".self::FORTIFY_PLACEHOLDER_HOME."' in config/fortify.php, a page that a new application lacks. The profile screen of Identity is '{$this->screenAfterSignIn}'.");
    }

    /**
     * Fortify publishes the line commented out. Only the file that this run has just published is changed.
     */
    private function turnEmailVerificationOn(string $path): bool
    {
        $published = (string) file_get_contents($path);
        $changed = str_replace('// '.self::EMAIL_VERIFICATION_LINE, self::EMAIL_VERIFICATION_LINE, $published);

        file_put_contents($path, $changed);

        return $changed !== $published;
    }

    private function reportEmailVerification(): void
    {
        if (Features::enabled(Features::emailVerification())) {
            return;
        }

        $this->warn('Email verification is off in config/fortify.php; a signed-in user whose address is not verified has no screen to be sent to. Add to the features:');
        $this->line('    '.self::EMAIL_VERIFICATION_LINE);
    }

    private function reportTwoFactorConfirmation(): void
    {
        if (! Features::enabled(Features::twoFactorAuthentication())) {
            $this->line('Two-factor authentication is off in config/fortify.php; no confirmation option is needed.');

            return;
        }

        if (Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm')) {
            $this->line('Two-factor confirmation is on.');

            return;
        }

        $this->warn('Identity refuses to start a request until two-factor confirmation is on. In config/fortify.php use:');
        $this->line('    '.self::CONFIRM_LINE);
    }

    private function publishFortifyMigrations(): void
    {
        if ($this->fortifyMigrationsArePublished()) {
            $this->line('The migrations of Fortify and Passkeys are already published.');

            return;
        }

        $this->callSilently('vendor:publish', ['--tag' => 'fortify-migrations']);
        $this->line('Published the migrations of Fortify and Passkeys.');
    }

    private function fortifyMigrationsArePublished(): bool
    {
        foreach (self::MIGRATION_NAMES as $name) {
            if ((array) glob(database_path("migrations/*_{$name}.php")) !== []) {
                return true;
            }
        }

        return false;
    }

    private function offerToMigrate(): void
    {
        if (confirm(label: 'Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', default: false)) {
            $this->call('migrate');

            return;
        }

        $this->line('Run `php artisan migrate` when you are ready.');
    }

    private function installFrontend(FrontendCatalogue $catalogue, FrontendConstraint $constraint, InstalledPackages $installed): int
    {
        $chosenByPrompt = ! is_string($this->option('frontend')) && $this->input->isInteractive();
        $frontend = $catalogue->find($this->chosenKey($catalogue));

        if ($frontend === null) {
            $this->line('No frontend was installed.');

            return Command::SUCCESS;
        }

        if ($installed->has($frontend->package)) {
            $this->line("{$frontend->package} is already installed. Run: php artisan {$frontend->installCommand}");

            return Command::SUCCESS;
        }

        return $this->requireFrontend($frontend, $constraint, $chosenByPrompt);
    }

    private function chosenKey(FrontendCatalogue $catalogue): string
    {
        $option = $this->option('frontend');

        if (is_string($option)) {
            return $option;
        }

        if (! $this->input->isInteractive()) {
            return 'none';
        }

        $options = ['none' => 'None (headless only)'];

        foreach ($catalogue->all() as $frontend) {
            $options[$frontend->key] = $frontend->label;
        }

        return (string) select(label: 'Which frontend do you want?', options: $options, default: 'none');
    }

    private function requireFrontend(Frontend $frontend, FrontendConstraint $constraint, bool $chosenByPrompt): int
    {
        $command = ['composer', 'require', $frontend->package.':'.$constraint->forInstalledIdentity()];
        $line = implode(' ', $command);
        $next = "php artisan {$frontend->installCommand}";

        if (Process::run(['composer', '--version'])->failed()) {
            $this->warn('Composer could not be started. Run this yourself, then the install command:');
            $this->line("    {$line}");
            $this->line("    {$next}");

            return Command::SUCCESS;
        }

        $this->line("Command: {$line}");

        if ($chosenByPrompt && ! confirm(label: 'Run this command?', default: true)) {
            $this->line("Not run. Run it yourself, then: {$next}");

            return Command::SUCCESS;
        }

        return $this->runRequire($command, $frontend, $next);
    }

    /**
     * @param  list<string>  $command
     */
    private function runRequire(array $command, Frontend $frontend, string $next): int
    {
        try {
            $result = Process::timeout(self::REQUIRE_TIMEOUT_SECONDS)
                ->start($command, fn (string $type, string $output) => $this->output->write($output))
                ->wait();
        } catch (ProcessTimedOutException) {
            $this->error('composer require timed out; nothing else was done.');

            return Command::FAILURE;
        }

        if ($result->failed()) {
            $this->error('composer require failed; nothing else was done.');

            return Command::FAILURE;
        }

        $this->info("Required {$frontend->package}.");
        $this->line("Now run: {$next}");

        return Command::SUCCESS;
    }
}
