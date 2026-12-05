<?php

declare(strict_types=1);

use Studeo\Identity\Contracts\UserLookupContract;
use Studeo\Identity\Data\AuthorData;

it('declares exactly the three lookup methods with their signatures', function () {
    $reflection = new ReflectionClass(UserLookupContract::class);

    expect($reflection->isInterface())->toBeTrue();

    $methods = $reflection->getMethods(ReflectionMethod::IS_PUBLIC);
    $methodNames = array_map(fn (ReflectionMethod $method) => $method->getName(), $methods);
    expect($methodNames)->toBe(['findAuthor', 'findAuthorByUsername', 'hasRole']);

    $findAuthor = $reflection->getMethod('findAuthor');
    $findAuthorParams = $findAuthor->getParameters();
    expect($findAuthorParams)->toHaveCount(1);
    expect($findAuthorParams[0]->getName())->toBe('id');
    $findAuthorIdType = $findAuthorParams[0]->getType();
    expect($findAuthorIdType instanceof ReflectionUnionType)->toBeTrue();
    assert($findAuthorIdType instanceof ReflectionUnionType);
    $findAuthorIdTypes = array_map(fn (ReflectionType $t) => (string) $t, $findAuthorIdType->getTypes());
    sort($findAuthorIdTypes);
    expect($findAuthorIdTypes)->toBe(['int', 'string']);
    $findAuthorReturn = $findAuthor->getReturnType();
    expect($findAuthorReturn instanceof ReflectionNamedType)->toBeTrue();
    assert($findAuthorReturn instanceof ReflectionNamedType);
    expect($findAuthorReturn->getName())->toBe(AuthorData::class);
    expect($findAuthorReturn->allowsNull())->toBeTrue();

    $findAuthorByUsername = $reflection->getMethod('findAuthorByUsername');
    $findAuthorByUsernameParams = $findAuthorByUsername->getParameters();
    expect($findAuthorByUsernameParams)->toHaveCount(1);
    expect($findAuthorByUsernameParams[0]->getName())->toBe('username');
    $usernameType = $findAuthorByUsernameParams[0]->getType();
    expect($usernameType instanceof ReflectionNamedType)->toBeTrue();
    assert($usernameType instanceof ReflectionNamedType);
    expect($usernameType->getName())->toBe('string');
    expect($usernameType->allowsNull())->toBeFalse();
    $findAuthorByUsernameReturn = $findAuthorByUsername->getReturnType();
    expect($findAuthorByUsernameReturn instanceof ReflectionNamedType)->toBeTrue();
    assert($findAuthorByUsernameReturn instanceof ReflectionNamedType);
    expect($findAuthorByUsernameReturn->getName())->toBe(AuthorData::class);
    expect($findAuthorByUsernameReturn->allowsNull())->toBeTrue();

    $hasRole = $reflection->getMethod('hasRole');
    $hasRoleParams = $hasRole->getParameters();
    expect($hasRoleParams)->toHaveCount(2);
    expect($hasRoleParams[0]->getName())->toBe('id');
    $hasRoleIdType = $hasRoleParams[0]->getType();
    expect($hasRoleIdType instanceof ReflectionUnionType)->toBeTrue();
    assert($hasRoleIdType instanceof ReflectionUnionType);
    $hasRoleIdTypes = array_map(fn (ReflectionType $t) => (string) $t, $hasRoleIdType->getTypes());
    sort($hasRoleIdTypes);
    expect($hasRoleIdTypes)->toBe(['int', 'string']);
    expect($hasRoleParams[1]->getName())->toBe('roleSlug');
    $roleSlugType = $hasRoleParams[1]->getType();
    expect($roleSlugType instanceof ReflectionNamedType)->toBeTrue();
    assert($roleSlugType instanceof ReflectionNamedType);
    expect($roleSlugType->getName())->toBe('string');
    expect($roleSlugType->allowsNull())->toBeFalse();
    $hasRoleReturn = $hasRole->getReturnType();
    expect($hasRoleReturn instanceof ReflectionNamedType)->toBeTrue();
    assert($hasRoleReturn instanceof ReflectionNamedType);
    expect($hasRoleReturn->getName())->toBe('bool');
    expect($hasRoleReturn->allowsNull())->toBeFalse();
});
