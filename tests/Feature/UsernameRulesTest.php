<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Rules\UsernameRules;
use Studeo\Identity\Support\UsernameFormat;

beforeEach(function () {
    config()->set('identity.username.min_length', 5);
    config()->set('identity.username.max_length', 12);
    config()->set('identity.username.pattern', '/^[a-z0-9_-]+$/');
    config()->set('identity.username.reserved', ['admin', 'support', 'helpdesk']);
});

it('agrees with the format of the Action on every candidate, and asks the database nothing', function (string $candidate) {
    $format = app(UsernameFormat::class);
    DB::enableQueryLog();

    $passes = Validator::make(['username' => $candidate], ['username' => app(UsernameRules::class)->format()])->passes();

    expect($passes)->toBe($candidate !== '' && $format->isValid($format->normalize($candidate)))
        ->and(DB::getQueryLog())->toBe([]);
})->with([
    'a plain name' => ['alice_1'],
    'padded and in capitals, which the Action normalizes' => ['  Alice_1 '],
    'shorter than the minimum' => ['user'],
    'longer than the maximum' => ['user123456789'],
    'a character outside the pattern' => ['ali@ce'],
    'a non-ASCII letter' => ['alíce'],
    'a reserved word' => ['support'],
    'a reserved word in capitals' => ['HELPDESK'],
    'the minimum length' => ['abcde'],
    'the maximum length' => ['abcdefghijkl'],
    'empty' => [''],
]);

it('refuses a value that is not a string', function () {
    expect(Validator::make(['username' => 12345], ['username' => app(UsernameRules::class)->format()])->passes())->toBeFalse();
});

it('follows the configuration of the package', function () {
    config()->set('identity.username.reserved', ['alice_1']);

    expect(Validator::make(['username' => 'alice_1'], ['username' => app(UsernameRules::class)->format()])->passes())->toBeFalse();
});
