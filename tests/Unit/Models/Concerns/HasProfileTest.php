<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\HasOne;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('defines hasOne relationship to UserProfile model', function () {
    $user = HostUser::factory()->create();
    $profile = $user->profile()->create(['username' => 'elena']);

    $relationship = $user->profile();

    expect($relationship)->toBeInstanceOf(HasOne::class)
        ->and($user->profile)->not->toBeNull()
        ->and($user->profile?->username)->toBe('elena')
        ->and($user->profile?->getKey())->toBe($profile->getKey());
});
