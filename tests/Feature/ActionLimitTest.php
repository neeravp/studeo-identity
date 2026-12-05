<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Studeo\Identity\Support\ActionLimit;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\TestCase;

function actionLimitFrom(string $address): void
{
    app()->instance('request', Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $address]));
}

beforeEach(function () {
    config()->set('identity.rate_limits.sensitive', ['attempts' => 3, 'decay_seconds' => 60]);
    config()->set('identity.rate_limits.password_change', ['attempts' => 2, 'decay_seconds' => 60]);
    RateLimiter::clear('identity-sensitive:10.1.0.1');
    RateLimiter::clear('identity-password-change:10.1.0.1');
});

it('takes the attempts of the limiter that the logical name stands for and refuses the next one with the exception of a route limiter', function () {
    actionLimitFrom('10.1.0.1');

    foreach ([1, 2, 3] as $attempt) {
        app(ActionLimit::class)->consume('sensitive');
    }

    expect(fn () => app(ActionLimit::class)->consume('sensitive'))->toThrow(ThrottleRequestsException::class);
});

it('keeps one limit apart from another: each logical name has its own rate and its own attempts', function () {
    actionLimitFrom('10.1.0.1');

    foreach ([1, 2] as $attempt) {
        app(ActionLimit::class)->consume('password_change');
    }

    expect(fn () => app(ActionLimit::class)->consume('password_change'))->toThrow(ThrottleRequestsException::class);

    app(ActionLimit::class)->consume('sensitive');
});

it('uses the limiter that the configuration names', function () {
    config()->set('identity.limiters.sensitive', 'my-own-limiter');
    RateLimiter::for('my-own-limiter', fn () => Limit::perMinute(1)->by('fixed-key'));
    RateLimiter::clear('my-own-limiter:fixed-key');

    app(ActionLimit::class)->consume('sensitive');

    expect(fn () => app(ActionLimit::class)->consume('sensitive'))->toThrow(ThrottleRequestsException::class);
});

it('refuses a logical name that the configuration does not know', function () {
    expect(fn () => app(ActionLimit::class)->consume('nothing-like-it'))->toThrow(RuntimeException::class, 'identity.limiters.nothing-like-it');
});

it('keys a signed-in user by the user and not by the address', function () {
    /** @var TestCase $this */
    /** @var HostUser $first */
    $first = HostUser::factory()->create();
    /** @var HostUser $second */
    $second = HostUser::factory()->create();
    actionLimitFrom('10.1.0.1');

    $this->actingAs($first);

    foreach ([1, 2, 3] as $attempt) {
        app(ActionLimit::class)->consume('sensitive');
    }

    expect(fn () => app(ActionLimit::class)->consume('sensitive'))->toThrow(ThrottleRequestsException::class);

    $this->actingAs($second);
    app(ActionLimit::class)->consume('sensitive');
});

it('tells the client when to try again', function () {
    /** @var TestCase $this */
    actionLimitFrom('10.1.0.1');

    foreach ([1, 2, 3] as $attempt) {
        app(ActionLimit::class)->consume('sensitive');
    }

    try {
        app(ActionLimit::class)->consume('sensitive');
    } catch (ThrottleRequestsException $exception) {
        expect($exception->getHeaders())->toHaveKey('Retry-After');

        return;
    }

    $this->fail('The limit was not used up.');
});
