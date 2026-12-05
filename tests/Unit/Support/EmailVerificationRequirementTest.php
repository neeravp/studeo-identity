<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Studeo\Identity\Support\EmailVerificationRequirement;
use Studeo\Identity\Tests\Fixtures\Models\HostUlidUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function emailVerificationFor(mixed $required): EmailVerificationRequirement
{
    return new EmailVerificationRequirement(new Repository(['identity' => ['require_verified_email' => $required]]));
}

it('applies to a user who must verify the email address and has not', function () {
    $requirement = emailVerificationFor(true);

    expect($requirement->appliesTo((new HostUser)->forceFill(['email_verified_at' => null])))->toBeTrue()
        ->and($requirement->appliesTo((new HostUser)->forceFill(['email_verified_at' => now()])))->toBeFalse();
});

it('does not apply when the requirement is switched off', function () {
    expect(emailVerificationFor(false)->appliesTo((new HostUser)->forceFill(['email_verified_at' => null])))->toBeFalse();
});

it('does not apply to a user model that cannot verify the email address, whatever the column holds', function () {
    expect(emailVerificationFor(true)->appliesTo((new HostUlidUser)->forceFill(['email_verified_at' => null])))->toBeFalse();
});

it('refuses a value that is not true or false', function (mixed $value) {
    expect(fn () => emailVerificationFor($value)->appliesTo(new HostUser))
        ->toThrow(RuntimeException::class, 'must be true or false');
})->with([
    'string' => ['yes'],
    'null' => [null],
    'integer' => [1],
]);
