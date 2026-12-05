<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\CheckRoleSlugAvailabilityAction;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function roleSlugCheckAdmin(): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $role->users()->attach($user->getKey());

    return $user;
}

beforeEach(function () {
    config()->set('identity.rate_limits.availability', ['attempts' => 1000, 'decay_seconds' => 60]);
    config()->set('identity.owner_role', 'admin');
    app()->instance('request', Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.3.0.1']));
});

it('answers for the administrator: available, taken, not valid, reserved', function (string $slug, string $answer) {
    $admin = roleSlugCheckAdmin();
    Role::create(['name' => 'Editor', 'slug' => 'editor']);

    expect(app(CheckRoleSlugAvailabilityAction::class)($admin, $slug)->value)->toBe($answer);
})->with([
    'a free slug' => ['reviewer', 'available'],
    'a free slug in capitals, which the Action normalizes' => ['  Reviewer ', 'available'],
    'a taken slug' => ['editor', 'taken'],
    'one letter' => ['a', 'invalid_format'],
    'a space inside' => ['two words', 'invalid_format'],
    'a double hyphen' => ['two--words', 'invalid_format'],
    'the administrator role' => ['admin', 'reserved'],
]);

it('refuses a user who is not an administrator', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    expect(fn () => app(CheckRoleSlugAvailabilityAction::class)($user, 'reviewer'))->toThrow(AuthorizationException::class);
});

it('writes nothing and dispatches no event', function () {
    $admin = roleSlugCheckAdmin();
    $identityEvents = [];
    Event::listen('*', function (string $name) use (&$identityEvents): void {
        if (str_starts_with($name, 'Studeo\\Identity\\Events\\')) {
            $identityEvents[] = $name;
        }
    });
    DB::enableQueryLog();

    app(CheckRoleSlugAvailabilityAction::class)($admin, 'reviewer');

    $writes = array_filter(DB::getQueryLog(), fn (array $query): bool => ! str_starts_with(strtolower(ltrim($query['query'])), 'select'));

    expect($writes)->toBe([]);
    expect($identityEvents)->toBe([]);
});

it('takes one attempt of the limiter for every check', function () {
    config()->set('identity.rate_limits.availability', ['attempts' => 1, 'decay_seconds' => 60]);
    $admin = roleSlugCheckAdmin();
    $action = app(CheckRoleSlugAvailabilityAction::class);

    $action($admin, 'reviewer');

    expect(fn () => $action($admin, 'reviewer'))->toThrow(ThrottleRequestsException::class);
});
