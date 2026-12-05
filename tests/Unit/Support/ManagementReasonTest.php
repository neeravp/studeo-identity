<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Studeo\Identity\Support\ManagementReason;

it('returns null for null', function () {
    $checker = app(ManagementReason::class);

    expect($checker->check(null))->toBeNull();
});

it('returns null for a reason that is empty after trimming', function () {
    $checker = app(ManagementReason::class);

    expect($checker->check('   '))->toBeNull();
});

it('trims a reason', function () {
    $checker = app(ManagementReason::class);

    expect($checker->check('  valid reason  '))->toBe('valid reason');
});

it('accepts a reason of exactly 500 characters', function () {
    $checker = app(ManagementReason::class);
    $reason = str_repeat('a', 500);

    expect($checker->check($reason))->toBe($reason);
});

it('refuses a reason of 501 characters with a validation error on reason', function () {
    $checker = app(ManagementReason::class);
    $reason = str_repeat('a', 501);

    $caught = null;

    try {
        $checker->check($reason);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('reason');
});

it('counts characters, not bytes', function () {
    $checker = app(ManagementReason::class);
    $reason = str_repeat('é', 500);

    expect($checker->check($reason))->toBe($reason);
});
