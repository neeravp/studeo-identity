<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Http\Middleware\EnsureRoleIsAssignable;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Policies\RoleManagementPolicy;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function slugGuardCreateUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

function slugGuardCreateOwner(string $assignableSlug): HostUser
{
    $owner = slugGuardCreateUser();
    Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin'])->users()->attach($owner->getKey());
    Role::firstOrCreate(['slug' => $assignableSlug], ['name' => 'Role '.$assignableSlug]);

    return $owner;
}

function slugGuardMiddlewareStatus(HostUser $actor, string $typed): int
{
    $request = Request::create('/probe/'.rawurlencode($typed), 'PUT');
    $request->setUserResolver(fn () => $actor);
    $route = new Route('PUT', '/probe/{role}', fn () => null);
    $route->bind($request);
    $request->setRouteResolver(fn () => $route);

    try {
        app(EnsureRoleIsAssignable::class)->handle($request, fn (): Response => response('', 204));
    } catch (HttpException $exception) {
        return $exception->getStatusCode();
    }

    return 204;
}

it('lets the middleware pass an assignable role named with capitals or spaces', function (string $typed) {
    $owner = slugGuardCreateOwner('editor');

    expect(slugGuardMiddlewareStatus($owner, 'editor'))->toBe(204)
        ->and(slugGuardMiddlewareStatus($owner, $typed))->toBe(204);
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
]);

it('refuses in the middleware a role whose slug is only loosely equal to an assignable slug', function () {
    $owner = slugGuardCreateOwner('10');

    expect(slugGuardMiddlewareStatus($owner, '10'))->toBe(204)
        ->and(slugGuardMiddlewareStatus($owner, '1e1'))->toBe(403);
});

it('lets the assign ability pass the owner who names a role with capitals or spaces', function (string $typed) {
    $owner = slugGuardCreateOwner('editor');
    $target = slugGuardCreateUser();

    expect(Gate::forUser($owner)->allows('identity.assign-role', [$target, 'editor']))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('identity.assign-role', [$target, $typed]))->toBeTrue();
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
]);

it('tells that a user holds a role named with capitals or spaces', function (string $typed) {
    $user = slugGuardCreateUser();
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor'])->users()->attach($user->getKey());
    $policy = app(RoleManagementPolicy::class);

    expect($policy->holdsRole($user, 'editor'))->toBeTrue()
        ->and($policy->holdsRole($user, $typed))->toBeTrue();
})->with([
    'capitals' => ['Editor'],
    'spaces around it' => [' editor '],
]);
