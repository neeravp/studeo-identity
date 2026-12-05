<?php

declare(strict_types=1);

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Studeo\Identity\Actions\CheckEmailAvailabilityAction;
use Studeo\Identity\Support\Availability;
use Studeo\Identity\Support\PublicAction;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.rate_limits.availability', ['attempts' => 1000, 'decay_seconds' => 60]);
    app()->instance('request', Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.1.0.1']));
});

it('can be called by a guest, and says why', function () {
    $reason = (new ReflectionClass(CheckEmailAvailabilityAction::class))->getAttributes(PublicAction::class)[0]->newInstance()->reason;

    expect($reason)->not->toBeEmpty()
        ->and(app(CheckEmailAvailabilityAction::class)('free@example.com'))->toBe(Availability::Available);
});

it('answers for a guest: available, taken or not an address', function (string $address, string $answer) {
    HostUser::factory()->create(['email' => 'taken@example.com']);

    expect(app(CheckEmailAvailabilityAction::class)($address)->value)->toBe($answer);
})->with([
    'a free address' => ['free@example.com', 'available'],
    'a taken address' => ['taken@example.com', 'taken'],
    'a taken address in capitals and padded' => ['  TAKEN@Example.COM ', 'taken'],
    'no at sign' => ['free.example.com', 'invalid_format'],
    'empty' => ['', 'invalid_format'],
    'too long' => [str_repeat('a', 250).'@example.com', 'invalid_format'],
]);

it('says that the own address of the user is unchanged and another one taken', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create(['email' => 'mine@example.com']);
    HostUser::factory()->create(['email' => 'theirs@example.com']);
    $action = app(CheckEmailAvailabilityAction::class);

    expect($action('mine@example.com', $user))->toBe(Availability::Unchanged)
        ->and($action(' Mine@Example.com', $user))->toBe(Availability::Unchanged)
        ->and($action('theirs@example.com', $user))->toBe(Availability::Taken)
        ->and($action('new@example.com', $user))->toBe(Availability::Available)
        ->and($action('nope', $user))->toBe(Availability::InvalidFormat);
});

it('writes nothing and dispatches no event', function () {
    $identityEvents = [];
    Event::listen('*', function (string $name) use (&$identityEvents): void {
        if (str_starts_with($name, 'Studeo\\Identity\\Events\\')) {
            $identityEvents[] = $name;
        }
    });
    DB::enableQueryLog();
    HostUser::factory()->create(['email' => 'taken@example.com']);
    DB::flushQueryLog();

    app(CheckEmailAvailabilityAction::class)('taken@example.com');
    app(CheckEmailAvailabilityAction::class)('free@example.com');

    $writes = array_filter(DB::getQueryLog(), fn (array $query): bool => ! str_starts_with(strtolower(ltrim($query['query'])), 'select'));

    expect($writes)->toBe([]);
    expect($identityEvents)->toBe([]);
});

it('takes one attempt of the limiter for every check', function () {
    config()->set('identity.rate_limits.availability', ['attempts' => 2, 'decay_seconds' => 60]);
    $action = app(CheckEmailAvailabilityAction::class);

    $action('a@example.com');
    $action('b@example.com');

    expect(fn () => $action('c@example.com'))->toThrow(ThrottleRequestsException::class);
});
