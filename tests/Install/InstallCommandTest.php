<?php

declare(strict_types=1);

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessDescription;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\PendingCommand;
use Laravel\Fortify\Features;
use Studeo\Identity\Support\AuthScaffolding;
use Studeo\Identity\Support\FrontendConstraint;
use Studeo\Identity\Support\InstalledPackages;
use Studeo\Identity\Tests\Support\InstallTestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * @param  array<string, mixed>  $options
 */
function installCommand(InstallTestCase $test, array $options = []): PendingCommand
{
    $command = $test->artisan('identity:install', $options);

    if (! $command instanceof PendingCommand) {
        throw new RuntimeException('The command did not return a pending command.');
    }

    return $command;
}

/**
 * Run the command on a host whose Fortify configuration does not yet turn confirmation on.
 *
 * @param  array<string, mixed>  $options
 */
function installOnAFreshHost(InstallTestCase $test, array $options = []): PendingCommand
{
    config()->set('fortify-options.two-factor-authentication', []);

    return installCommand($test, ['--frontend' => 'none', ...$options]);
}

function hostFile(InstallTestCase $test, string $relative): string
{
    return $test->hostPath.'/'.$relative;
}

/**
 * @return list<string>
 */
function publishedMigrations(InstallTestCase $test): array
{
    return array_map(
        fn (string|false $path): string => basename((string) $path),
        glob(hostFile($test, 'database/migrations/*.php')) ?: [],
    );
}

/**
 * Replace the migrate command, so that a test sees whether the install command ran it.
 */
function fakeTheMigrateCommand(): void
{
    Artisan::command('migrate', fn () => config()->set('install_test.migrated', true));
}

it('refuses in the production environment, with or without --force, and changes nothing', function (array $options) {
    /** @var InstallTestCase $this */
    $this->application()->detectEnvironment(fn () => 'production');

    installOnAFreshHost($this, $options)
        ->expectsOutputToContain('does not run in the production environment')
        ->assertFailed();

    expect(is_file(hostFile($this, 'config/fortify.php')))->toBeFalse()
        ->and(publishedMigrations($this))->toBe([]);
})->with([
    'plain' => [[]],
    'forced' => [['--force' => true]],
]);

it('refuses when other sign-in code is found, names it, and changes nothing', function () {
    /** @var InstallTestCase $this */
    $this->application()->instance(AuthScaffolding::class, new AuthScaffolding(['pestphp/pest'], 'Studeo\\Identity\\IdentityServiceProvider'));

    installOnAFreshHost($this)
        ->expectsOutputToContain('the package pestphp/pest is installed')
        ->expectsOutputToContain('the application has its own Studeo\\Identity\\IdentityServiceProvider')
        ->expectsOutputToContain('--force')
        ->assertFailed();

    expect(is_file(hostFile($this, 'config/fortify.php')))->toBeFalse()
        ->and(publishedMigrations($this))->toBe([]);
});

it('goes on with --force although other sign-in code is found', function () {
    /** @var InstallTestCase $this */
    $this->application()->instance(AuthScaffolding::class, new AuthScaffolding(['pestphp/pest'], 'Studeo\\Identity\\IdentityServiceProvider'));

    installOnAFreshHost($this, ['--force' => true])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    expect(is_file(hostFile($this, 'config/fortify.php')))->toBeTrue();
});

it('finds nothing to refuse on a clean host', function () {
    expect((new AuthScaffolding)->found())->toBe([]);
});

it('publishes the Fortify configuration, which turns confirmation on, and the Fortify and Passkeys migrations', function () {
    /** @var InstallTestCase $this */
    installOnAFreshHost($this)
        ->expectsOutputToContain('Published config/fortify.php.')
        ->expectsOutputToContain('Two-factor confirmation is on.')
        ->expectsOutputToContain('Published the migrations of Fortify and Passkeys.')
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain('Run `php artisan migrate`')
        ->assertSuccessful();

    expect((string) file_get_contents(hostFile($this, 'config/fortify.php')))->toContain("'confirm' => true")
        ->and(publishedMigrations($this))->toHaveCount(2);
});

it('turns email verification on in the Fortify configuration that it publishes, and says so', function () {
    /** @var InstallTestCase $this */
    installOnAFreshHost($this)
        ->expectsOutputToContain('Published config/fortify.php.')
        ->expectsOutputToContain('Turned email verification on in config/fortify.php.')
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    $published = (string) file_get_contents(hostFile($this, 'config/fortify.php'));

    expect($published)->toContain("        Features::emailVerification(),\n")
        ->and($published)->not->toContain('// Features::emailVerification(),');
});

it('publishes the Fortify configuration with the profile screen as the home, and says how to change it', function () {
    /** @var InstallTestCase $this */
    installOnAFreshHost($this)
        ->expectsOutputToContain("Set home to '/identity/account/profile' in config/fortify.php: a user who signs in, registers or verifies the address lands there. Change it to land elsewhere.")
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    $published = (string) file_get_contents(hostFile($this, 'config/fortify.php'));

    expect($published)->toContain("'home' => '/identity/account/profile',")
        ->and($published)->not->toContain("'home' => '/home',");
});

it('names the profile screen when a configuration that the host already has keeps the home that Fortify publishes, and changes nothing', function () {
    /** @var InstallTestCase $this */
    $own = "<?php\n\nreturn [\n    'home' => '/home',\n];\n";
    file_put_contents(hostFile($this, 'config/fortify.php'), $own);
    config()->set('fortify.home', '/home');

    installCommand($this, ['--frontend' => 'none'])
        ->expectsOutputToContain("home is '/home' in config/fortify.php, a page that a new application lacks. The profile screen of Identity is '/identity/account/profile'.")
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    expect((string) file_get_contents(hostFile($this, 'config/fortify.php')))->toBe($own);
});

it('says nothing about the home when a configuration that the host already has names its own', function () {
    /** @var InstallTestCase $this */
    file_put_contents(hostFile($this, 'config/fortify.php'), "<?php\n\nreturn ['home' => '/dashboard'];\n");
    config()->set('fortify.home', '/dashboard');

    installCommand($this, ['--frontend' => 'none'])
        ->doesntExpectOutputToContain('a page that a new application lacks')
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();
});

it('never rewrites a Fortify configuration the host already has, and prints the line that turns email verification on', function () {
    /** @var InstallTestCase $this */
    $own = "<?php\n\nreturn ['features' => [Features::twoFactorAuthentication(), // Features::emailVerification(),\n]];\n";
    file_put_contents(hostFile($this, 'config/fortify.php'), $own);
    config()->set('fortify.features', [Features::twoFactorAuthentication(['confirm' => true])]);

    installCommand($this, ['--frontend' => 'none'])
        ->expectsOutputToContain('Email verification is off in config/fortify.php; a signed-in user whose address is not verified has no screen to be sent to. Add to the features:')
        ->expectsOutputToContain('Features::emailVerification(),')
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    expect((string) file_get_contents(hostFile($this, 'config/fortify.php')))->toBe($own);
});

it('says nothing about email verification when a configuration that the host already has turns it on', function () {
    /** @var InstallTestCase $this */
    file_put_contents(hostFile($this, 'config/fortify.php'), "<?php\n\nreturn [];\n");
    config()->set('fortify.features', [Features::emailVerification(), Features::twoFactorAuthentication(['confirm' => true])]);

    installCommand($this, ['--frontend' => 'none'])
        ->doesntExpectOutputToContain('Email verification is off')
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();
});

it('changes nothing on a second run', function () {
    /** @var InstallTestCase $this */
    installOnAFreshHost($this)->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')->assertSuccessful();

    $fileBefore = (string) file_get_contents(hostFile($this, 'config/fortify.php'));
    $migrationsBefore = publishedMigrations($this);

    installCommand($this, ['--frontend' => 'none'])
        ->expectsOutputToContain('config/fortify.php exists; it is not changed.')
        ->expectsOutputToContain('Two-factor confirmation is on.')
        ->expectsOutputToContain('already published')
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    expect((string) file_get_contents(hostFile($this, 'config/fortify.php')))->toBe($fileBefore)
        ->and(publishedMigrations($this))->toBe($migrationsBefore);
});

it('never rewrites a Fortify configuration the host already has, and prints the line to use', function () {
    /** @var InstallTestCase $this */
    $own = "<?php\n\nreturn ['features' => [Features::twoFactorAuthentication(),]];\n";
    file_put_contents(hostFile($this, 'config/fortify.php'), $own);

    installOnAFreshHost($this)
        ->expectsOutputToContain('config/fortify.php exists; it is not changed.')
        ->expectsOutputToContain("Features::twoFactorAuthentication(['confirm' => true]),")
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    expect((string) file_get_contents(hostFile($this, 'config/fortify.php')))->toBe($own);
});

it('says so when two-factor authentication is off in a configuration the host already has', function () {
    /** @var InstallTestCase $this */
    file_put_contents(hostFile($this, 'config/fortify.php'), "<?php\n\nreturn [];\n");
    config()->set('fortify.features', []);

    installCommand($this, ['--frontend' => 'none'])
        ->expectsOutputToContain('Two-factor authentication is off')
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();
});

it('runs the migrations when the answer is yes', function () {
    /** @var InstallTestCase $this */
    fakeTheMigrateCommand();

    installOnAFreshHost($this)
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'yes')
        ->assertSuccessful();

    expect(config('install_test.migrated'))->toBeTrue();
});

it('does not run the migrations, and prints the command, when the answer is no', function () {
    /** @var InstallTestCase $this */
    fakeTheMigrateCommand();

    installOnAFreshHost($this)
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain('Run `php artisan migrate`')
        ->assertSuccessful();

    expect(config('install_test.migrated'))->toBeNull();
});

it('does not run the migrations without interaction', function () {
    /** @var InstallTestCase $this */
    fakeTheMigrateCommand();
    config()->set('fortify-options.two-factor-authentication', []);

    $exitCode = Artisan::call('identity:install', ['--no-interaction' => true]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('Run `php artisan migrate`')
        ->and(config('install_test.migrated'))->toBeNull();
});

const FRONTEND_PROMPT = 'Which frontend do you want?';

const FRONTEND_CHOICES = ['none' => 'None (headless only)', 'livewire' => 'Livewire', 'inertia' => 'Inertia with Vue'];

/**
 * Pretend that Composer starts and that the require gives the result named.
 */
function fakeComposer(ProcessResult|FakeProcessDescription|null $require = null, int $probeExit = 0): void
{
    Process::fake([
        '*composer*--version*' => Process::result('Composer version 2', exitCode: $probeExit),
        '*composer*require*' => $require ?? Process::describe()->output('Installing the package'),
    ]);
}

/**
 * @param  list<string>  $command
 */
function assertComposerRan(array $command): void
{
    Process::assertRan(fn (PendingProcess $process): bool => $process->command === $command && $process->timeout === 600);
}

/**
 * @param  list<string>  $command
 */
function assertComposerDidNotRun(array $command): void
{
    Process::assertDidntRun(fn (PendingProcess $process): bool => $process->command === $command);
}

/**
 * Run the command with no --frontend option, on a host whose Fortify configuration does not yet turn confirmation on.
 */
function installAskingForTheFrontend(InstallTestCase $test): PendingCommand
{
    config()->set('fortify-options.two-factor-authentication', []);

    return installCommand($test);
}

function bindIdentityVersion(InstallTestCase $test, string $version): void
{
    $test->application()->instance(FrontendConstraint::class, new FrontendConstraint($version));
}

it('fails before anything runs when the frontend is not one of the known keys', function () {
    /** @var InstallTestCase $this */
    fakeComposer();

    installCommand($this, ['--frontend' => 'vue'])
        ->expectsOutputToContain('Unknown frontend [vue]. Use none, livewire or inertia.')
        ->assertFailed();

    expect(is_file(hostFile($this, 'config/fortify.php')))->toBeFalse();
    Process::assertNothingRan();
});

it('requires nothing for the frontend none and says so', function () {
    /** @var InstallTestCase $this */
    fakeComposer();

    installOnAFreshHost($this, ['--frontend' => 'none'])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain('No frontend was installed.')
        ->assertSuccessful();

    Process::assertNothingRan();
});

it('requires the package of the chosen frontend at the constraint of the installed Identity and names its install command', function (string $key, string $package, string $installCommand) {
    /** @var InstallTestCase $this */
    fakeComposer();
    bindIdentityVersion($this, '0.1.3');

    installOnAFreshHost($this, ['--frontend' => $key])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain("Command: composer require {$package}:^0.1")
        ->expectsOutputToContain('Installing the package')
        ->expectsOutputToContain("Now run: php artisan {$installCommand}")
        ->assertSuccessful();

    assertComposerRan(['composer', 'require', "{$package}:^0.1"]);
})->with([
    'Livewire' => ['livewire', 'studeo/identity-livewire', 'identity-livewire:install'],
    'Inertia with Vue' => ['inertia', 'studeo/identity-inertia-vue', 'identity-inertia-vue:install'],
]);

it('requires a development version of Identity as @dev', function () {
    /** @var InstallTestCase $this */
    fakeComposer();
    bindIdentityVersion($this, 'dev-main');

    installOnAFreshHost($this, ['--frontend' => 'livewire'])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->assertSuccessful();

    assertComposerRan(['composer', 'require', 'studeo/identity-livewire:@dev']);
});

it('does not require a frontend that is already installed and names its install command', function () {
    /** @var InstallTestCase $this */
    fakeComposer();
    $this->application()->instance(InstalledPackages::class, new InstalledPackages(['studeo/identity-livewire']));

    installOnAFreshHost($this, ['--frontend' => 'livewire'])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain('studeo/identity-livewire is already installed. Run: php artisan identity-livewire:install')
        ->assertSuccessful();

    Process::assertNothingRan();
});

it('prints the command and ends with success when Composer cannot be started', function () {
    /** @var InstallTestCase $this */
    fakeComposer(probeExit: 127);
    bindIdentityVersion($this, '0.1.3');

    installOnAFreshHost($this, ['--frontend' => 'livewire'])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain('Composer could not be started')
        ->expectsOutputToContain('composer require studeo/identity-livewire:^0.1')
        ->expectsOutputToContain('php artisan identity-livewire:install')
        ->assertSuccessful();

    assertComposerDidNotRun(['composer', 'require', 'studeo/identity-livewire:^0.1']);
});

it('ends with failure and says nothing else was done when the require fails', function () {
    /** @var InstallTestCase $this */
    fakeComposer(Process::result('', 'Your requirements could not be resolved', exitCode: 2));
    bindIdentityVersion($this, '0.1.3');

    installOnAFreshHost($this, ['--frontend' => 'inertia'])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain('composer require failed; nothing else was done.')
        ->doesntExpectOutputToContain('Now run:')
        ->assertFailed();
});

it('ends with failure when the require times out', function () {
    /** @var InstallTestCase $this */
    Process::fake([
        '*composer*--version*' => Process::result('Composer version 2'),
        '*composer*require*' => fn () => throw new ProcessTimedOutException(
            new SymfonyTimedOut(new SymfonyProcess(['composer']), SymfonyTimedOut::TYPE_GENERAL),
            Process::result(),
        ),
    ]);
    bindIdentityVersion($this, '0.1.3');

    installOnAFreshHost($this, ['--frontend' => 'livewire'])
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsOutputToContain('composer require timed out; nothing else was done.')
        ->assertFailed();
});

it('offers the frontends, and runs the require after a yes', function () {
    /** @var InstallTestCase $this */
    fakeComposer();
    bindIdentityVersion($this, '0.1.3');

    installAskingForTheFrontend($this)
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsChoice(FRONTEND_PROMPT, 'livewire', FRONTEND_CHOICES)
        ->expectsOutputToContain('Command: composer require studeo/identity-livewire:^0.1')
        ->expectsConfirmation('Run this command?', 'yes')
        ->expectsOutputToContain('Now run: php artisan identity-livewire:install')
        ->assertSuccessful();

    assertComposerRan(['composer', 'require', 'studeo/identity-livewire:^0.1']);
});

it('does not run the require after a no, and names what to run', function () {
    /** @var InstallTestCase $this */
    fakeComposer();
    bindIdentityVersion($this, '0.1.3');

    installAskingForTheFrontend($this)
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsChoice(FRONTEND_PROMPT, 'inertia', FRONTEND_CHOICES)
        ->expectsConfirmation('Run this command?', 'no')
        ->expectsOutputToContain('Not run. Run it yourself, then: php artisan identity-inertia-vue:install')
        ->assertSuccessful();

    assertComposerDidNotRun(['composer', 'require', 'studeo/identity-inertia-vue:^0.1']);
});

it('requires nothing when the prompt is answered with none', function () {
    /** @var InstallTestCase $this */
    fakeComposer();

    installAskingForTheFrontend($this)
        ->expectsConfirmation('Run the database migrations now? (creates the tables Identity, Fortify and Passkeys need)', 'no')
        ->expectsChoice(FRONTEND_PROMPT, 'none', FRONTEND_CHOICES)
        ->expectsOutputToContain('No frontend was installed.')
        ->assertSuccessful();

    Process::assertNothingRan();
});

it('chooses none without interaction and without the option', function () {
    /** @var InstallTestCase $this */
    fakeComposer();
    config()->set('fortify-options.two-factor-authentication', []);

    $exitCode = Artisan::call('identity:install', ['--no-interaction' => true]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('No frontend was installed.');
    Process::assertNothingRan();
});
