<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Studeo\Identity\Support\ApiRoutes;
use Studeo\Identity\Support\PasswordConfirmation;

/**
 * @param  array<string, mixed>  $api
 */
function apiRoutesFor(array $api, ?string $fortifyGuard = 'web'): ApiRoutes
{
    $config = new Repository(['identity' => ['api' => $api, 'confirmation_timeout' => 900], 'fortify' => ['guard' => $fortifyGuard]]);

    return new ApiRoutes($config, new PasswordConfirmation($config));
}

it('takes the prefix of the configuration without the slashes around it', function (string $configured, string $prefix) {
    expect(apiRoutesFor(['prefix' => $configured, 'guard' => null])->prefix())->toBe($prefix);
})->with([
    'plain' => ['api', 'api'],
    'with slashes' => ['/v1/', 'v1'],
    'nested' => ['api/v2', 'api/v2'],
]);

it('refuses a prefix that is empty or not a string', function (mixed $configured) {
    expect(fn () => apiRoutesFor(['prefix' => $configured, 'guard' => null])->prefix())
        ->toThrow(InvalidArgumentException::class, 'identity.api.prefix');
})->with([
    'empty' => [''],
    'only slashes' => ['//'],
    'not a string' => [7],
    'null' => [null],
]);

it('uses the guard of Fortify unless the configuration names another', function () {
    expect(apiRoutesFor(['prefix' => 'api', 'guard' => null])->guard())->toBe('web')
        ->and(apiRoutesFor(['prefix' => 'api', 'guard' => 'sanctum'])->guard())->toBe('sanctum');
});

it('refuses a guard that is not null or a non-empty string', function (mixed $configured) {
    expect(fn () => apiRoutesFor(['prefix' => 'api', 'guard' => $configured])->guard())
        ->toThrow(InvalidArgumentException::class, 'identity.api.guard');
})->with([
    'empty' => [''],
    'a number' => [3],
    'a list' => [['sanctum']],
]);

it('names the confirmation middleware of the API with the time limit of the configuration', function () {
    expect(apiRoutesFor(['prefix' => 'api', 'guard' => null])->confirmation())->toBe('identity.confirm:900');
});
