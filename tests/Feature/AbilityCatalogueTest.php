<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityRegistry;

beforeEach(function () {
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();
});

it('lists the registered abilities sorted and without duplicates', function () {
    $registry = app(AbilityRegistry::class);
    $registry->register(['forum.topics.move', 'forum.topics.pin', 'forum.topics.move', 'blog.posts.publish']);

    $catalogue = app(AbilityCatalogue::class);

    expect($catalogue->all())->toBe([
        'blog.posts.publish',
        'forum.topics.move',
        'forum.topics.pin',
    ]);
});

it('lists the abilities that a registered closure returns', function () {
    $registry = app(AbilityRegistry::class);
    $registry->register(fn () => ['forum.topics.pin', 'forum.topics.move']);

    $catalogue = app(AbilityCatalogue::class);

    expect($catalogue->all())->toBe([
        'forum.topics.move',
        'forum.topics.pin',
    ]);
});

it('combines several registrations of arrays and closures', function () {
    $registry = app(AbilityRegistry::class);
    $registry->register(['forum.topics.pin']);
    $registry->register(fn () => ['blog.posts.publish', 'forum.topics.move']);
    $registry->register(['blog.posts.publish']);

    $catalogue = app(AbilityCatalogue::class);

    expect($catalogue->all())->toBe([
        'blog.posts.publish',
        'forum.topics.move',
        'forum.topics.pin',
    ]);
});

it('refuses to register an ability reserved by Identity', function (string $ability) {
    $registry = app(AbilityRegistry::class);

    expect(fn () => $registry->register([$ability]))
        ->toThrow(InvalidArgumentException::class, 'reserved');
})->with([
    'identity.update-password',
    'identity.x',
]);

it('refuses to register an invalid ability name', function (string $ability) {
    $registry = app(AbilityRegistry::class);

    expect(fn () => $registry->register([$ability]))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'upper case' => 'Forum.pin',
    'space' => 'forum pin',
    'empty' => '',
    'leading dot' => '.pin',
    'too long' => str_repeat('a', 256),
]);

it('fails closed when a closure does not return a list of valid abilities', function (mixed $invalid) {
    $registry = app(AbilityRegistry::class);
    $registry->register(['forum.topics.pin']);
    $registry->register(fn (): mixed => $invalid);

    $catalogue = app(AbilityCatalogue::class);

    expect(fn () => $catalogue->all())->toThrow(InvalidArgumentException::class);
})->with([
    'a string' => 'forum.topics.pin',
    'an integer' => 123,
    'a list that holds an integer' => fn () => ['valid.ability', 123],
    'a list that holds identity.x' => fn () => ['valid.ability', 'identity.x'],
]);

it('runs a registered closure once for the whole request', function () {
    $count = 0;
    $registry = app(AbilityRegistry::class);
    $registry->register(function () use (&$count) {
        $count++;

        return ['forum.topics.pin'];
    });

    $catalogue = app(AbilityCatalogue::class);
    $catalogue->all();
    $catalogue->all();
    $catalogue->has('forum.topics.pin');

    expect($count)->toBe(1);
});

it('runs the closure again in the next request', function () {
    $count = 0;
    $registry = app(AbilityRegistry::class);
    $registry->register(function () use (&$count) {
        $count++;

        return ['forum.topics.pin'];
    });

    $catalogue1 = app(AbilityCatalogue::class);
    $catalogue1->all();
    expect($count)->toBe(1);

    $application = app();
    assert($application instanceof Application);
    $application->forgetScopedInstances();

    $catalogue2 = app(AbilityCatalogue::class);
    $catalogue2->all();
    expect($count)->toBe(2);
});

it('refuses a closure that asks the catalogue for abilities while it is being built', function () {
    $catalogue = app(AbilityCatalogue::class);
    $registry = app(AbilityRegistry::class);
    $registry->register(function () use ($catalogue) {
        $catalogue->all();

        return ['forum.topics.pin'];
    });

    expect(fn () => $catalogue->all())
        ->toThrow(LogicException::class, 'the catalogue cannot be used while it is being built');
});

it('says whether an ability is in the catalogue', function () {
    $registry = app(AbilityRegistry::class);
    $registry->register(['forum.topics.pin', 'blog.posts.publish']);

    $catalogue = app(AbilityCatalogue::class);

    expect($catalogue->has('forum.topics.pin'))->toBeTrue()
        ->and($catalogue->has('unknown.ability'))->toBeFalse();
});
