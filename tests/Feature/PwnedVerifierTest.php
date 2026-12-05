<?php

declare(strict_types=1);

use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Rules\PasswordRules;
use Studeo\Identity\Support\PasswordBreachCheck;
use Studeo\Identity\Support\ReportingPwnedVerifier;

/**
 * The line of the range answer of the service that says the password was seen $count times.
 */
function pwnedLine(string $password, int $count): string
{
    return substr(strtoupper(sha1($password)), 5).':'.$count;
}

function pwnedPrefix(string $password): string
{
    return substr(strtoupper(sha1($password)), 0, 5);
}

/**
 * @return array{0: bool, 1: bool} whether the verifier calls the password clean, and whether the check could not run
 */
function pwnedVerdict(string $password): array
{
    $clean = null;

    $failed = app(PasswordBreachCheck::class)->watch(function () use ($password, &$clean): void {
        $clean = app(UncompromisedVerifier::class)->verify(['value' => $password, 'threshold' => 0]);
    });

    return [(bool) $clean, $failed];
}

/**
 * @return array{0: bool, 1: bool} whether the password rule of the package refuses the password, and whether the check could not run
 */
function pwnedRuleVerdict(string $password): array
{
    config()->set('identity.password.uncompromised', true);

    $refused = null;

    $failed = app(PasswordBreachCheck::class)->watch(function () use ($password, &$refused): void {
        $refused = Validator::make(['password' => $password], ['password' => [app(PasswordRules::class)->make()]])->fails();
    });

    return [(bool) $refused, $failed];
}

it('resolves the reporting verifier for the framework contract', function () {
    expect(app(UncompromisedVerifier::class))->toBeInstanceOf(ReportingPwnedVerifier::class);
});

it('leaves a verifier that the host bound itself alone', function () {
    $custom = new class implements UncompromisedVerifier
    {
        /**
         * @param  array<string, mixed>  $data
         */
        public function verify($data)
        {
            return true;
        }
    };

    app()->singleton(UncompromisedVerifier::class, fn () => $custom);

    expect(app(UncompromisedVerifier::class))->toBe($custom);
});

it('calls a breached password compromised and reports no failure', function () {
    Http::fake(fn () => Http::response(pwnedLine('Correct-Horse-1', 12)."\n".'0000000000000000000000000000000000A:1'));

    [$clean, $failed] = pwnedVerdict('Correct-Horse-1');

    expect($clean)->toBeFalse()
        ->and($failed)->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.pwnedpasswords.com/range/'.pwnedPrefix('Correct-Horse-1')
        && $request->header('Add-Padding') === ['true']);
});

it('calls a password that is not in the answer clean and reports no failure', function () {
    Http::fake(fn () => Http::response('0000000000000000000000000000000000A:1'));

    [$clean, $failed] = pwnedVerdict('Correct-Horse-1');

    expect($clean)->toBeTrue()
        ->and($failed)->toBeFalse();
});

it('calls the password clean as before and reports a failure when the service cannot answer', function (Closure $service) {
    Http::fake($service);

    [$clean, $failed] = pwnedVerdict('Correct-Horse-1');

    expect($clean)->toBeTrue()
        ->and($failed)->toBeTrue();
})->with([
    'an answer with status 500' => [fn () => fn () => Http::response('', 500)],
    'a connection that fails' => [fn () => function (): never {
        throw new ConnectionException('The service is down.');
    }],
]);

it('hands a failed connection to the exception handler as the framework verifier does', function () {
    Exceptions::fake();
    Http::fake(function (): never {
        throw new ConnectionException('The service is down.');
    });

    pwnedVerdict('Correct-Horse-1');

    Exceptions::assertReported(ConnectionException::class);
});

it('reports a failure for the watched validation only', function () {
    Http::fake(['*' => Http::sequence()->push('', 500)->push('0000000000000000000000000000000000A:1')]);

    $first = pwnedVerdict('Correct-Horse-1');
    $second = pwnedVerdict('Correct-Horse-1');

    expect($first[1])->toBeTrue()
        ->and($second[1])->toBeFalse();
});

it('accepts the password of the package rule and reports a failure when the service is down', function () {
    Http::fake(fn () => Http::response('', 500));

    [$refused, $failed] = pwnedRuleVerdict('Correct-Horse-1');

    expect($refused)->toBeFalse()
        ->and($failed)->toBeTrue();
});

it('refuses a breached password through the package rule and reports no failure', function () {
    Http::fake(fn () => Http::response(pwnedLine('Correct-Horse-1', 12)));

    [$refused, $failed] = pwnedRuleVerdict('Correct-Horse-1');

    expect($refused)->toBeTrue()
        ->and($failed)->toBeFalse();
});
