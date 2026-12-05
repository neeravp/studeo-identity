<?php

declare(strict_types=1);

use Studeo\Identity\IdentityServiceProvider;

function configureFortifyAgain(): void
{
    $provider = app()->resolveProvider(IdentityServiceProvider::class);

    (new ReflectionMethod($provider, 'configureFortify'))->invoke($provider);
}

it('takes the target from the key of Fortify, which follows the path that the host gave the sign-in', function () {
    config()->set('fortify.paths.login', '/signin');
    config()->set('fortify.redirects.password-reset', null);
    configureFortifyAgain();

    expect(config('fortify.redirects.password-reset'))->toBe('/signin');
});

it('keeps the target that the host set', function () {
    config()->set('fortify.redirects.password-reset', '/welcome-back');
    configureFortifyAgain();

    expect(config('fortify.redirects.password-reset'))->toBe('/welcome-back');
});
