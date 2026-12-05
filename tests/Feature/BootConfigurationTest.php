<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Studeo\Identity\Exceptions\FortifyGuardMismatchException;
use Studeo\Identity\Exceptions\FortifyMiddlewareGroupMissingException;
use Studeo\Identity\Exceptions\TwoFactorConfirmationRequiredException;
use Studeo\Identity\IdentityServiceProvider;
use Studeo\Identity\Tests\TestCase;

it('refuses to boot when the fortify middleware does not contain the web group', function () {
    /** @var TestCase $this */
    $originalMiddleware = config('fortify.middleware');

    try {
        config()->set('fortify.middleware', ['api']);

        $app = $this->app ?? throw new RuntimeException('Application not initialised.');

        expect(fn () => (new IdentityServiceProvider($app))->boot())
            ->toThrow(FortifyMiddlewareGroupMissingException::class, 'fortify.middleware');
    } finally {
        config()->set('fortify.middleware', $originalMiddleware);
    }
});

it('refuses to boot when the fortify guard is not the default guard and the sessions are in the database', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    $originalDefaultGuard = config('auth.defaults.guard');
    $originalGuard = config('fortify.guard');

    try {
        config()->set('session.driver', 'database');
        config()->set('auth.defaults.guard', 'web');
        config()->set('fortify.guard', 'other');

        $app = $this->app ?? throw new RuntimeException('Application not initialised.');

        expect(fn () => (new IdentityServiceProvider($app))->boot())
            ->toThrow(FortifyGuardMismatchException::class, 'fortify.guard');
    } finally {
        config()->set('session.driver', $originalDriver);
        config()->set('auth.defaults.guard', $originalDefaultGuard);
        config()->set('fortify.guard', $originalGuard);
    }
});

it('boots with another fortify guard when the sessions are not in the database', function () {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    $originalDefaultGuard = config('auth.defaults.guard');
    $originalGuard = config('fortify.guard');

    try {
        config()->set('session.driver', 'array');
        config()->set('auth.defaults.guard', 'web');
        config()->set('fortify.guard', 'other');

        $app = $this->app ?? throw new RuntimeException('Application not initialised.');

        $thrown = null;

        try {
            (new IdentityServiceProvider($app))->boot();
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown?->getMessage())->toBeNull();
    } finally {
        config()->set('session.driver', $originalDriver);
        config()->set('auth.defaults.guard', $originalDefaultGuard);
        config()->set('fortify.guard', $originalGuard);
    }
});

it('boots with the database sessions when the fortify guard is the default guard or unset', function (?string $guard) {
    /** @var TestCase $this */
    $originalDriver = config('session.driver');
    $originalDefaultGuard = config('auth.defaults.guard');
    $originalGuard = config('fortify.guard');

    try {
        config()->set('session.driver', 'database');
        config()->set('auth.defaults.guard', 'web');
        config()->set('fortify.guard', $guard);

        $app = $this->app ?? throw new RuntimeException('Application not initialised.');

        $thrown = null;

        try {
            (new IdentityServiceProvider($app))->boot();
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown?->getMessage())->toBeNull();
    } finally {
        config()->set('session.driver', $originalDriver);
        config()->set('auth.defaults.guard', $originalDefaultGuard);
        config()->set('fortify.guard', $originalGuard);
    }
})->with([
    'no guard set' => [null],
    'the default guard' => ['web'],
]);

/**
 * Boot the provider with the confirm option of two-factor authentication off, as if `php artisan <command>` had started the process.
 *
 * @return class-string<Throwable>|null the class of the exception the boot threw, or null when it booted
 */
function bootWithoutTheConfirmOption(string $command, bool $console = true): ?string
{
    $originalOption = config('fortify-options.two-factor-authentication');
    $originalArgv = $_SERVER['argv'] ?? null;
    $flag = new ReflectionProperty(Application::class, 'isRunningInConsole');
    $originalFlag = $flag->getValue(app());

    try {
        config()->set('fortify-options.two-factor-authentication', []);
        $_SERVER['argv'] = ['artisan', $command];
        $flag->setValue(app(), $console);

        (new IdentityServiceProvider(app()))->boot();

        return null;
    } catch (Throwable $exception) {
        return $exception::class;
    } finally {
        config()->set('fortify-options.two-factor-authentication', $originalOption);
        $_SERVER['argv'] = $originalArgv;
        $flag->setValue(app(), $originalFlag);
    }
}

it('boots without the confirm option while artisan runs a command that sets the application up', function (string $command) {
    expect(bootWithoutTheConfirmOption($command))->toBeNull();
})->with([
    'package discovery after composer require' => ['package:discover'],
    'publishing the fortify configuration' => ['vendor:publish'],
    'the install command' => ['identity:install'],
]);

it('still refuses to boot without the confirm option while artisan runs any other command', function (string $command) {
    expect(bootWithoutTheConfirmOption($command))->toBe(TwoFactorConfirmationRequiredException::class);
})->with([
    'migrating' => ['migrate'],
    'a worker process' => ['octane:start'],
    'a name that only starts like a setup command' => ['package:discover-all'],
]);

it('refuses to boot without the confirm option in a web process even when the arguments name a setup command', function () {
    expect(bootWithoutTheConfirmOption('package:discover', console: false))->toBe(TwoFactorConfirmationRequiredException::class);
});
