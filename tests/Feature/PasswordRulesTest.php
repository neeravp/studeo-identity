<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Rules\PasswordRules;

beforeEach(function () {
    config()->set('identity.password.min_length', 10);
    config()->set('identity.password.require_letters', true);
    config()->set('identity.password.require_numbers', true);
    config()->set('identity.password.require_symbols', false);
    config()->set('identity.password.uncompromised', true);
});

it('checks the local rules of a password without asking a service', function (string $password, bool $valid) {
    Http::fake();

    $passes = Validator::make(['password' => $password], ['password' => app(PasswordRules::class)->local()])->passes();

    expect($passes)->toBe($valid);
    Http::assertNothingSent();
})->with([
    'long enough with letters and numbers' => ['correcthorse9battery', true],
    'too short' => ['abc123', false],
    'no numbers' => ['correcthorsebattery', false],
    'no letters' => ['12345678901234', false],
]);

it('asks the service about a password only in the rule that saves one', function () {
    Http::fake(['*' => Http::response('', 200)]);

    Validator::make(['password' => 'correcthorse9battery'], ['password' => app(PasswordRules::class)->make()])->passes();

    Http::assertSentCount(1);
});

it('builds the rule that saves a password on the local rules', function () {
    config()->set('identity.password.uncompromised', false);
    Http::fake();

    $local = Validator::make(['password' => 'abc123'], ['password' => app(PasswordRules::class)->local()])->errors()->all();
    $made = Validator::make(['password' => 'abc123'], ['password' => app(PasswordRules::class)->make()])->errors()->all();

    expect($made)->toBe($local)->and($made)->not->toBeEmpty();
});

it('lists the requirements that the configuration puts on a password, in the order to show them', function () {
    expect(app(PasswordRules::class)->requirements())->toBe([
        ['rule' => 'length', 'min' => 10],
        ['rule' => 'letters', 'min' => null],
        ['rule' => 'numbers', 'min' => null],
    ]);
});

it('lists a kind of character only when the configuration asks for it', function (bool $letters, bool $numbers, bool $symbols, array $expected) {
    config()->set('identity.password.require_letters', $letters);
    config()->set('identity.password.require_numbers', $numbers);
    config()->set('identity.password.require_symbols', $symbols);

    expect(array_column(app(PasswordRules::class)->requirements(), 'rule'))->toBe($expected);
})->with([
    'none' => [false, false, false, ['length']],
    'letters' => [true, false, false, ['length', 'letters']],
    'numbers and symbols' => [false, true, true, ['length', 'numbers', 'symbols']],
    'all three' => [true, true, true, ['length', 'letters', 'numbers', 'symbols']],
]);

it('does not list the check against known breaches as a requirement', function () {
    config()->set('identity.password.uncompromised', true);

    expect(array_column(app(PasswordRules::class)->requirements(), 'rule'))->not->toContain('uncompromised');
});

it('says which requirements a password meets', function (string $password, array $expected) {
    expect(app(PasswordRules::class)->evaluate($password))->toBe($expected);
})->with([
    'nothing typed' => ['', ['length' => false, 'letters' => false, 'numbers' => false]],
    'letters only' => ['abc', ['length' => false, 'letters' => true, 'numbers' => false]],
    'long, with letters and numbers' => ['correcthorse9battery', ['length' => true, 'letters' => true, 'numbers' => true]],
    'long, with numbers only' => ['12345678901234', ['length' => true, 'letters' => false, 'numbers' => true]],
    'letters of another script' => ['пароль12345', ['length' => true, 'letters' => true, 'numbers' => true]],
    'long in bytes but short in characters' => ['ééééééééé', ['length' => false, 'letters' => true, 'numbers' => false]],
]);

it('says that a password meets every requirement exactly when the rule that is checked as the user types accepts it', function () {
    $passwords = ['a', 'abc', 'abcdefghij', '1234567890', 'abcdefghi1', 'abcdefghij1!', 'abc 123 def 456', 'пароль12345', 'ééééééééé', '!!!!!!!!!!!!', 'correct-horse-battery-9'];

    foreach ([false, true] as $letters) {
        foreach ([false, true] as $numbers) {
            foreach ([false, true] as $symbols) {
                config()->set('identity.password.require_letters', $letters);
                config()->set('identity.password.require_numbers', $numbers);
                config()->set('identity.password.require_symbols', $symbols);

                foreach ($passwords as $password) {
                    $local = Validator::make(['password' => $password], ['password' => app(PasswordRules::class)->local()])->passes();
                    $all = ! in_array(false, app(PasswordRules::class)->evaluate($password), true);

                    expect($all)->toBe($local, "letters {$letters}, numbers {$numbers}, symbols {$symbols}, password {$password}");
                }
            }
        }
    }
});

it('asks no service and no database while it tells which requirements a password meets', function () {
    config()->set('identity.password.uncompromised', true);
    Http::fake();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    app(PasswordRules::class)->evaluate('correcthorse9battery');

    Http::assertNothingSent();
    expect($queries)->toBe(0);
});
