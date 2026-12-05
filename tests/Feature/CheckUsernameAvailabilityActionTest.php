<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\CheckUsernameAvailabilityAction;
use Studeo\Identity\Models\UsernameReservation;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\Availability;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function usernameCheckUser(string $username, ?string $changedAt = null): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    UserProfile::query()->create(['user_id' => $user->getKey(), 'username' => $username, 'username_changed_at' => $changedAt]);

    return $user;
}

beforeEach(function () {
    config()->set('identity.rate_limits.availability', ['attempts' => 1000, 'decay_seconds' => 60]);
    config()->set('identity.username.min_length', 5);
    config()->set('identity.username.max_length', 12);
    config()->set('identity.username.pattern', '/^[a-z0-9_-]+$/');
    config()->set('identity.username.reserved', ['admin', 'support']);
    config()->set('identity.username.cooldown_days', 30);
    app()->instance('request', Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.2.0.1']));
});

it('answers for the signed-in user: available, not valid, reserved, taken, their own name', function (string $candidate, string $answer) {
    $user = usernameCheckUser('current_name');
    usernameCheckUser('other_name');

    expect(app(CheckUsernameAvailabilityAction::class)($user, $user, $candidate)->value)->toBe($answer);
})->with([
    'a free name' => ['free_name', 'available'],
    'padded and in capitals' => ['  Free_Name ', 'available'],
    'too short' => ['abc', 'invalid_format'],
    'a character outside the pattern' => ['not valid!', 'invalid_format'],
    'a reserved word' => ['support', 'reserved'],
    'a reserved word in capitals' => ['ADMIN', 'reserved'],
    'the name of another user' => ['other_name', 'taken'],
    'the own name' => ['current_name', 'unchanged'],
    'the own name in capitals' => ['Current_Name', 'unchanged'],
]);

it('says that a name that another user left is taken while the reservation lasts, and that one of the own is available', function () {
    $user = usernameCheckUser('current_name');
    $other = usernameCheckUser('other_name');
    UsernameReservation::reserve('left_name', $other);
    UsernameReservation::reserve('mine_before', $user);
    $action = app(CheckUsernameAvailabilityAction::class);

    expect($action($user, $user, 'left_name'))->toBe(Availability::Taken)
        ->and($action($user, $user, 'mine_before'))->toBe(Availability::Available);
});

it('says that the cooldown has not elapsed, as the Action that changes the name does', function () {
    $user = usernameCheckUser('current_name', now()->subDays(5)->toDateTimeString());
    $later = usernameCheckUser('later_name', now()->subDays(31)->toDateTimeString());

    expect(app(CheckUsernameAvailabilityAction::class)($user, $user, 'free_name'))->toBe(Availability::Cooldown)
        ->and(app(CheckUsernameAvailabilityAction::class)($later, $later, 'free_name'))->toBe(Availability::Available);
});

it('refuses a user who may not change the profile of the other', function () {
    $user = usernameCheckUser('current_name');
    $other = usernameCheckUser('other_name');

    expect(fn () => app(CheckUsernameAvailabilityAction::class)($user, $other, 'free_name'))->toThrow(AuthorizationException::class);
});

it('writes nothing and dispatches no event', function () {
    $identityEvents = [];
    Event::listen('*', function (string $name) use (&$identityEvents): void {
        if (str_starts_with($name, 'Studeo\\Identity\\Events\\')) {
            $identityEvents[] = $name;
        }
    });
    $user = usernameCheckUser('current_name');
    DB::enableQueryLog();

    app(CheckUsernameAvailabilityAction::class)($user, $user, 'free_name');

    $writes = array_filter(DB::getQueryLog(), fn (array $query): bool => ! str_starts_with(strtolower(ltrim($query['query'])), 'select'));

    expect($writes)->toBe([]);
    expect($identityEvents)->toBe([]);
});

it('takes one attempt of the limiter for every check', function () {
    config()->set('identity.rate_limits.availability', ['attempts' => 1, 'decay_seconds' => 60]);
    $user = usernameCheckUser('current_name');
    $action = app(CheckUsernameAvailabilityAction::class);

    $action($user, $user, 'free_name');

    expect(fn () => $action($user, $user, 'free_name'))->toThrow(ThrottleRequestsException::class);
});
