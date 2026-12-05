<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Studeo\Identity\Support\SecondFactorRequirement;
use Studeo\Identity\Support\SecondFactorScope;

function secondFactorRequirementFor(mixed $required): SecondFactorRequirement
{
    return new SecondFactorRequirement(new Repository(['identity' => ['require_second_factor' => $required]]));
}

it('reads the scope of the requirement from the key', function (mixed $value, SecondFactorScope $scope) {
    expect(secondFactorRequirementFor($value)->scope())->toBe($scope);
})->with([
    'false' => [false, SecondFactorScope::Nobody],
    'admins' => ['admins', SecondFactorScope::Admins],
    'true' => [true, SecondFactorScope::Everybody],
]);

it('refuses a value that is not false, admins or true', function (mixed $value) {
    expect(fn () => secondFactorRequirementFor($value)->scope())
        ->toThrow(RuntimeException::class, "must be false, 'admins' or true");
})->with([
    'the former word' => ['protected'],
    'null' => [null],
    'integer' => [1],
]);
