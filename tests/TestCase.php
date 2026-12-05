<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\PasskeysServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Studeo\Identity\IdentityServiceProvider;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\TestDatabase;
use Studeo\Images\ImagesServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(Router::class)->pushMiddlewareToGroup('api', StartSession::class);
    }

    protected function getPackageProviders($app): array
    {
        return [
            FortifyServiceProvider::class,
            PasskeysServiceProvider::class,
            ImagesServiceProvider::class,
            IdentityServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $connection = TestDatabase::connection();
        TestDatabase::assertSafe($connection['host'], $connection['database']);

        $app['config']->set('database.default', TestDatabase::driver());
        $app['config']->set('database.connections.'.TestDatabase::driver(), $connection);

        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('identity.user_model', HostUser::class);
        $app['config']->set('identity.password.uncompromised', false);
        $app['config']->set('identity.require_second_factor', false);
        // The package ships `identity-user`, which needs the seeder; the tests that do not seed the roles register without one.
        $app['config']->set('identity.default_role', null);
        $app['config']->set('fortify-options.two-factor-authentication', ['confirm' => true]);
        $app['config']->set('auth.providers.users.model', HostUser::class);
        $app['config']->set('passkeys.user_handle_secret', 'test-user-handle-secret-32-bytes');
        Passkeys::useUserModel(HostUser::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing()
    {
        return [
            '--drop-views' => true,
            ...(TestDatabase::driver() === 'pgsql' ? ['--drop-types' => true] : []),
            '--path' => [
                (string) realpath(__DIR__.'/Fixtures/database/migrations'),
                (string) realpath(Passkeys::migrationPath()),
                (string) realpath(__DIR__.'/../database/migrations'),
            ],
            '--realpath' => true,
        ];
    }
}
