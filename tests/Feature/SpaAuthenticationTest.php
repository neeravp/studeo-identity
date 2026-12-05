<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Laravel\Sanctum\SanctumServiceProvider;
use RuntimeException;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

function spaParseString(string $subject, string $pattern, string $key): string
{
    if (! preg_match($pattern, $subject, $matches)) {
        throw new RuntimeException($key);
    }

    return $matches[1];
}

function spaParseBool(string $subject, string $pattern, string $key): bool
{
    if (! preg_match($pattern, $subject, $matches)) {
        throw new RuntimeException($key);
    }

    return $matches[1] === 'true';
}

/**
 * @return list<string>
 */
function spaParseList(string $subject, string $pattern, string $key): array
{
    if (! preg_match($pattern, $subject, $matches)) {
        throw new RuntimeException($key);
    }

    preg_match_all("/'([^']+)'/", $matches[1], $listMatches);

    return array_values($listMatches[1]);
}

/**
 * @return array{
 *     session: array{domain: string, same_site: string, secure: bool, http_only: bool},
 *     stateful: list<string>,
 *     paths: list<string>,
 *     origins: list<string>,
 *     credentials: bool
 * }
 */
function spaRecipe(): array
{
    $content = file_get_contents(dirname(__DIR__, 2).'/SPEC.md');
    if ($content === false) {
        throw new RuntimeException('Failed to read SPEC.md');
    }

    $start = strpos($content, '## 13. Separately Hosted Frontend Recipe');
    $end = strpos($content, '## 14. Dependencies');
    if ($start === false || $end === false || $end <= $start) {
        throw new RuntimeException('section 13');
    }

    $section = substr($content, $start, $end - $start);

    return [
        'session' => [
            'domain' => spaParseString($section, "/'domain'\s*=>\s*'([^']+)'/", 'domain'),
            'same_site' => spaParseString($section, "/'same_site'\s*=>\s*'([^']+)'/", 'same_site'),
            'secure' => spaParseBool($section, "/'secure'\s*=>\s*(true|false)/", 'secure'),
            'http_only' => spaParseBool($section, "/'http_only'\s*=>\s*(true|false)/", 'http_only'),
        ],
        'stateful' => spaParseList($section, "/'stateful'\s*=>\s*\[(.*?)\]/s", 'stateful'),
        'paths' => spaParseList($section, "/'paths'\s*=>\s*\[(.*?)\]/s", 'paths'),
        'origins' => spaParseList($section, "/'allowed_origins'\s*=>\s*\[(.*?)\]/s", 'allowed_origins'),
        'credentials' => spaParseBool($section, "/'supports_credentials'\s*=>\s*(true|false)/", 'supports_credentials'),
    ];
}

/**
 * @param array{
 *     session: array{domain: string, same_site: string, secure: bool, http_only: bool},
 *     stateful: list<string>,
 *     paths: list<string>,
 *     origins: list<string>,
 *     credentials: bool
 * } $recipe
 */
function spaOrigin(array $recipe): string
{
    return $recipe['origins'][0] ?? throw new RuntimeException('No origins in recipe');
}

/**
 * @return array{
 *     session: array{domain: string, same_site: string, secure: bool, http_only: bool},
 *     stateful: list<string>,
 *     paths: list<string>,
 *     origins: list<string>,
 *     credentials: bool
 * }
 */
function spaBoot(TestCase $test): array
{
    $recipe = spaRecipe();
    Cache::flush();
    app()->register(SanctumServiceProvider::class);
    app()->instance('env', 'local');

    $router = app('router');
    $router->middlewareGroup('api', [EnsureFrontendRequestsAreStateful::class]);
    $router->get('/login', static fn (): string => 'login')->name('login');
    $router->get('/user/confirm-password', static fn (): string => 'password.confirm')->name('password.confirm');
    $router->get('/api/spa-stub', static fn () => response()->json(['id' => request()->user()?->getKey()]))
        ->middleware([EnsureFrontendRequestsAreStateful::class, 'auth:sanctum']);
    $router->getRoutes()->refreshNameLookups();

    config([
        'session.domain' => $recipe['session']['domain'],
        'session.same_site' => $recipe['session']['same_site'],
        'session.secure' => $recipe['session']['secure'],
        'session.http_only' => $recipe['session']['http_only'],
        'sanctum.stateful' => $recipe['stateful'],
        'cors.paths' => $recipe['paths'],
        'cors.allowed_origins' => $recipe['origins'],
        'cors.allowed_methods' => ['*'],
        'cors.allowed_headers' => ['*'],
        'cors.supports_credentials' => $recipe['credentials'],
    ]);

    return $recipe;
}

/**
 * @param  array<string, string>  $jar
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function spaSend(
    TestCase $test,
    array $jar,
    string $method,
    string $uri,
    array $data = [],
    ?string $origin = null,
    bool $token = true,
): TestResponse {
    Auth::forgetGuards();
    $test->flushSession();

    $server = [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_SEC_FETCH_SITE' => 'same-site',
    ];

    if ($origin !== null) {
        $server['HTTP_ORIGIN'] = $origin;
    }

    if ($token && isset($jar['XSRF-TOKEN'])) {
        $server['HTTP_X_XSRF_TOKEN'] = $jar['XSRF-TOKEN'];
    }

    /** @var TestResponse<Response> */
    return $test->call($method, $uri, $data, $jar, [], $server);
}

/**
 * @param  array<string, string>  $jar
 * @param  TestResponse<Response>  $response
 * @return array<string, string>
 */
function spaJar(array $jar, TestResponse $response): array
{
    $sessionName = (string) config('session.cookie');
    $sessionCookie = $response->getCookie($sessionName, false);
    if ($sessionCookie !== null) {
        $jar[$sessionName] = (string) $sessionCookie->getValue();
    }

    $xsrfCookie = $response->getCookie('XSRF-TOKEN', false);
    if ($xsrfCookie !== null) {
        $jar['XSRF-TOKEN'] = (string) $xsrfCookie->getValue();
    }

    return $jar;
}

/**
 * @param array{
 *     session: array{domain: string, same_site: string, secure: bool, http_only: bool},
 *     stateful: list<string>,
 *     paths: list<string>,
 *     origins: list<string>,
 *     credentials: bool
 * } $recipe
 * @return array{user: HostUser, jar: array<string, string>}
 */
function spaSignIn(TestCase $test, array $recipe): array
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'alice@example.com']);
    $origin = spaOrigin($recipe);

    $csrfResponse = spaSend($test, [], 'GET', '/sanctum/csrf-cookie', [], $origin);
    $jar = spaJar([], $csrfResponse);

    $loginResponse = spaSend($test, $jar, 'POST', '/login', [
        'login_identifier' => 'alice@example.com',
        'password' => 'password',
    ], $origin);

    $loginResponse->assertStatus(200);
    $loginResponse->assertJson(['two_factor' => false]);

    $jar = spaJar($jar, $loginResponse);

    return [
        'user' => $user,
        'jar' => $jar,
    ];
}

it('lets the CORS preflight of the documented frontend origin through on every route of the package and on nothing else', function (): void {
    /** @var TestCase $this */
    $recipe = spaBoot($this);
    $origin = spaOrigin($recipe);

    /** @var list<Route> $routes */
    $routes = app('router')->getRoutes()->getRoutes();
    $webRoutes = [];
    $names = [];
    $uris = [];

    foreach ($routes as $route) {
        if (array_intersect(['web', 'identity.api'], $route->gatherMiddleware()) !== []) {
            $webRoutes[] = $route;
            if ($route->getName() !== null) {
                $names[] = $route->getName();
            }
            $uris[] = $route->uri();
        }
    }

    expect($names)->toContain('login.store', 'passkey.login', 'identity.profile.show', 'verification.verify', 'sanctum.csrf-cookie')
        ->and($uris)->not->toContain('api/spa-stub');

    $failures = [];
    foreach ($webRoutes as $route) {
        $uri = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '1', $route->uri()), '/');
        $method = $route->methods()[0];
        $response = $this->call('OPTIONS', $uri, [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
        ]);

        $allowOrigin = $response->headers->get('Access-Control-Allow-Origin');
        $allowCredentials = $response->headers->get('Access-Control-Allow-Credentials');
        if ($allowOrigin !== $origin || $allowCredentials !== 'true') {
            $identifier = $route->getName() !== null && $route->getName() !== '' ? $route->getName() : $route->uri();
            $originStr = $allowOrigin !== null && $allowOrigin !== '' ? $allowOrigin : 'none';
            $failures[] = "{$identifier}: {$response->status()}, allow-origin {$originStr}";
        }
    }

    expect($failures)->toBe([]);

    $neg1 = $this->call('OPTIONS', '/not-documented', [], [], [], [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ]);
    expect($neg1->headers->has('Access-Control-Allow-Origin'))->toBeFalse();

    $neg2 = $this->call('OPTIONS', '/login', [], [], [], [
        'HTTP_ORIGIN' => 'https://evil.example.net',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);
    expect($neg2->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example.net');
});

it('sends the session cookie and the XSRF-TOKEN cookie with the flags of the recipe', function (): void {
    /** @var TestCase $this */
    $recipe = spaBoot($this);

    expect($recipe['session'])->toBe([
        'domain' => '.example.com',
        'same_site' => 'lax',
        'secure' => true,
        'http_only' => true,
    ]);

    $origin = spaOrigin($recipe);
    $response = spaSend($this, [], 'GET', '/sanctum/csrf-cookie', [], $origin);
    $response->assertStatus(204);

    $sessionName = (string) config('session.cookie');
    $sessionCookie = $response->getCookie($sessionName, false) ?? throw new RuntimeException('Missing session cookie');
    $xsrfCookie = $response->getCookie('XSRF-TOKEN', false) ?? throw new RuntimeException('Missing XSRF-TOKEN cookie');

    expect($sessionCookie->getDomain())->toBe($recipe['session']['domain'])
        ->and($sessionCookie->isSecure())->toBeTrue()
        ->and($sessionCookie->getSameSite())->toBe('lax')
        ->and($sessionCookie->isHttpOnly())->toBeTrue();

    expect($xsrfCookie->getDomain())->toBe($recipe['session']['domain'])
        ->and($xsrfCookie->isSecure())->toBeTrue()
        ->and($xsrfCookie->getSameSite())->toBe('lax')
        ->and($xsrfCookie->isHttpOnly())->toBeFalse();
});

it('refuses a stateful POST /login without the XSRF token with 419 and signs the user in with it', function (): void {
    /** @var TestCase $this */
    $recipe = spaBoot($this);

    HostUser::factory()->create(['email' => 'alice@example.com']);
    $origin = spaOrigin($recipe);

    $csrfResponse = spaSend($this, [], 'GET', '/sanctum/csrf-cookie', [], $origin);
    $jar = spaJar([], $csrfResponse);

    $refusedResponse = spaSend($this, $jar, 'POST', '/login', [
        'login_identifier' => 'alice@example.com',
        'password' => 'password',
    ], $origin, false);

    $refusedResponse->assertStatus(419);
    Auth::forgetGuards();
    expect(Auth::guard('web')->check())->toBeFalse();

    $acceptedResponse = spaSend($this, $jar, 'POST', '/login', [
        'login_identifier' => 'alice@example.com',
        'password' => 'password',
    ], $origin, true);

    $acceptedResponse->assertStatus(200);
    $acceptedResponse->assertJson(['two_factor' => false]);
});

it('keeps the user signed in through the cookies alone and asks for the password confirmation until it is given', function (): void {
    /** @var TestCase $this */
    $recipe = spaBoot($this);

    $signIn = spaSignIn($this, $recipe);
    $jar = $signIn['jar'];
    $origin = spaOrigin($recipe);

    $profileResponse = spaSend($this, $jar, 'GET', ApiPath::of('/identity/passkeys'), [], $origin);
    $profileResponse->assertStatus(200);

    $unauthResponse = spaSend($this, [], 'GET', ApiPath::of('/identity/passkeys'), [], $origin, false);
    $unauthResponse->assertStatus(401);

    $unconfirmedResponse = spaSend($this, $jar, 'PUT', ApiPath::of('/identity/username'), ['username' => 'alice_new'], $origin, true);
    $unconfirmedResponse->assertStatus(423);
    $unconfirmedResponse->assertJson(['message' => 'Password confirmation required.']);
    $jar = spaJar($jar, $unconfirmedResponse);

    $statusBefore = spaSend($this, $jar, 'GET', '/user/confirmed-password-status', [], $origin, true);
    $statusBefore->assertStatus(200);
    $statusBefore->assertJson(['confirmed' => false]);
    $jar = spaJar($jar, $statusBefore);

    $confirmResponse = spaSend($this, $jar, 'POST', '/user/confirm-password', ['password' => 'password'], $origin, true);
    $confirmResponse->assertStatus(201);
    $jar = spaJar($jar, $confirmResponse);

    $statusAfter = spaSend($this, $jar, 'GET', '/user/confirmed-password-status', [], $origin, true);
    $statusAfter->assertStatus(200);
    $statusAfter->assertJson(['confirmed' => true]);
    $jar = spaJar($jar, $statusAfter);

    $putAfter = spaSend($this, $jar, 'PUT', ApiPath::of('/identity/username'), ['username' => 'alice_new'], $origin, true);
    expect($putAfter->status())->not->toBe(423);
});

it('authenticates a request to a host route by the session only when it comes from a stateful origin', function (): void {
    /** @var TestCase $this */
    $recipe = spaBoot($this);

    $signIn = spaSignIn($this, $recipe);
    $jar = $signIn['jar'];
    $user = $signIn['user'];
    $origin = spaOrigin($recipe);

    $statefulResponse = spaSend($this, $jar, 'GET', '/api/spa-stub', [], $origin, true);
    $statefulResponse->assertStatus(200);
    $statefulResponse->assertJson(['id' => $user->getKey()]);

    $evilResponse = spaSend($this, $jar, 'GET', '/api/spa-stub', [], 'https://evil.example.net', true);
    $evilResponse->assertStatus(401);

    $noOriginResponse = spaSend($this, $jar, 'GET', '/api/spa-stub', [], null, true);
    $noOriginResponse->assertStatus(401);
});
