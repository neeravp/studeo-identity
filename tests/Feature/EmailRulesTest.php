<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Rules\EmailRules;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('checks the format of an address without asking the database', function (string $address, bool $valid) {
    DB::enableQueryLog();

    $passes = Validator::make(['email' => $address], ['email' => EmailRules::format()])->passes();

    expect($passes)->toBe($valid)
        ->and(DB::getQueryLog())->toBe([]);
})->with([
    'a plain address' => ['jane@example.com', true],
    'a long local part' => [str_repeat('a', 64).'@example.com', true],
    'no at sign' => ['jane.example.com', false],
    'no domain' => ['jane@', false],
    'empty' => ['', false],
    'longer than 255 characters' => [str_repeat('a', 250).'@example.com', false],
]);

it('refuses a taken address for a new user and lets a user keep their own', function () {
    $user = HostUser::factory()->create(['email' => 'taken@example.com']);

    expect(Validator::make(['email' => 'taken@example.com'], ['email' => EmailRules::forNewUser()])->passes())->toBeFalse()
        ->and(Validator::make(['email' => 'taken@example.com'], ['email' => EmailRules::forUser($user)])->passes())->toBeTrue()
        ->and(Validator::make(['email' => 'free@example.com'], ['email' => EmailRules::forNewUser()])->passes())->toBeTrue();
});

it('builds the rules for a new user and for a user from the format and the question whether the address is taken', function () {
    $user = HostUser::factory()->create();

    expect(array_slice(EmailRules::forNewUser(), 0, count(EmailRules::format())))->toBe(EmailRules::format())
        ->and(array_slice(EmailRules::forUser($user), 0, count(EmailRules::format())))->toBe(EmailRules::format())
        ->and(count(EmailRules::forNewUser()))->toBe(count(EmailRules::format()) + 1);
});

it('normalizes an address by trimming and lower-casing', function () {
    expect(EmailRules::normalize('  Jane@Example.COM '))->toBe('jane@example.com');
});
