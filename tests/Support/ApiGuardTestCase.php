<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

/**
 * A test case for a host that authenticates the API by a token header and not by the session: the guard of the API is named by the
 * configuration, the `api` group starts no session and a request names its user in the header `X-Test-User`.
 */
abstract class ApiGuardTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.guards.token', ['driver' => 'token-header', 'provider' => 'users']);
        $app['config']->set('identity.api.guard', 'token');
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(Router::class)->middlewareGroup('api', []);
        Auth::viaRequest('token-header', fn (Request $request): ?HostUser => HostUser::query()->find($request->header('X-Test-User')));
    }
}
