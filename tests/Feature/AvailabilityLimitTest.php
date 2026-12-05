<?php

declare(strict_types=1);

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Studeo\Identity\Support\AvailabilityLimit;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

function availabilityLimitFrom(string $address): void
{
    app()->instance('request', Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $address]));
}

beforeEach(function () {
    config()->set('identity.rate_limits.availability', ['attempts' => 3, 'decay_seconds' => 60]);
    RateLimiter::clear('identity-availability:10.0.0.1');
});

it('registers the named limiter of the availability checks with the configured name', function () {
    expect(config('identity.limiters.availability'))->toBe('identity-availability')
        ->and(RateLimiter::limiter('identity-availability'))->not->toBeNull();
});

it('lets a guest make the configured number of checks and refuses the next with the exception that a route limiter throws', function () {
    availabilityLimitFrom('10.0.0.1');

    foreach ([1, 2, 3] as $attempt) {
        app(AvailabilityLimit::class)->consume();
    }

    expect(fn () => app(AvailabilityLimit::class)->consume())->toThrow(ThrottleRequestsException::class);
});

it('keys a guest by the address of the request: another address has its own checks', function () {
    availabilityLimitFrom('10.0.0.2');

    foreach ([1, 2, 3] as $attempt) {
        app(AvailabilityLimit::class)->consume();
    }

    availabilityLimitFrom('10.0.0.3');
    app(AvailabilityLimit::class)->consume();

    expect(true)->toBeTrue();
});

it('keys a signed-in user by the user and not by the address', function () {
    /** @var TestCase $this */
    /** @var HostUser $first */
    $first = HostUser::factory()->create();
    /** @var HostUser $second */
    $second = HostUser::factory()->create();
    availabilityLimitFrom('10.0.0.4');

    $this->actingAs($first);

    foreach ([1, 2, 3] as $attempt) {
        app(AvailabilityLimit::class)->consume();
    }

    expect(fn () => app(AvailabilityLimit::class)->consume())->toThrow(ThrottleRequestsException::class);

    $this->actingAs($second);
    app(AvailabilityLimit::class)->consume();
});

it('tells the client when to try again', function () {
    /** @var TestCase $this */
    availabilityLimitFrom('10.0.0.5');

    foreach ([1, 2, 3] as $attempt) {
        app(AvailabilityLimit::class)->consume();
    }

    try {
        app(AvailabilityLimit::class)->consume();
    } catch (ThrottleRequestsException $exception) {
        expect($exception->getHeaders())->toHaveKey('Retry-After');

        return;
    }

    $this->fail('The limit was not used up.');
});
