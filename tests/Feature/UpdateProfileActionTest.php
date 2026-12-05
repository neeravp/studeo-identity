<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\UpdateProfileAction;
use Studeo\Identity\Data\UpdateProfileInput;
use Studeo\Identity\Events\UserProfileUpdated;
use Studeo\Identity\Http\Requests\UpdateProfileRequest;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

/**
 * @param  array<string, mixed>  $profileAttributes
 */
function updateProfileActionUser(array $profileAttributes = []): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'username' => 'prof_act_'.$user->getKey().'_'.uniqid(),
    ], $profileAttributes));

    return $user;
}

it('refuses an invalid value with a validation error under the field, changes nothing and dispatches no event', function (array $payload, string $errorField) {
    Event::fake([UserProfileUpdated::class]);

    $user = updateProfileActionUser([
        'bio' => 'Original bio',
        'phone' => '+1234567890',
        'avatar' => 'https://example.com/avatar.png',
        'timezone' => 'UTC',
    ]);
    $profile = $user->profile;
    assert($profile !== null);

    $action = app(UpdateProfileAction::class);
    $caught = null;

    try {
        $action($user, $user, UpdateProfileInput::fromValidated($payload));
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    assert($caught instanceof ValidationException);
    expect($caught->errors())->toHaveKey($errorField);

    $profile->refresh();
    expect($profile->bio)->toBe('Original bio')
        ->and($profile->phone)->toBe('+1234567890')
        ->and($profile->avatar)->toBe('https://example.com/avatar.png')
        ->and($profile->timezone)->toBe('UTC');

    Event::assertNotDispatched(UserProfileUpdated::class);
})->with([
    'a bio over the bound' => [['bio' => str_repeat('a', 1001)], 'bio'],
    'a phone with letters' => [['phone' => '+1234abc567'], 'phone'],
    'a timezone that does not exist' => [['timezone' => 'Atlantis/Nonexistent'], 'timezone'],
]);

it('accepts valid values and stores them', function () {
    $user = updateProfileActionUser([
        'bio' => 'Old bio',
        'phone' => '+1000000000',
        'avatar' => 'https://example.com/old.png',
        'timezone' => 'UTC',
    ]);
    $profile = $user->profile;
    assert($profile !== null);

    $action = app(UpdateProfileAction::class);
    $action($user, $user, UpdateProfileInput::fromValidated([
        'bio' => 'Short bio',
        'phone' => '+1 (555) 234-5678',
        'timezone' => 'Europe/London',
    ]));

    $profile->refresh();
    expect($profile->bio)->toBe('Short bio')
        ->and($profile->phone)->toBe('+1 (555) 234-5678')
        ->and($profile->avatar)->toBe('https://example.com/old.png')
        ->and($profile->timezone)->toBe('Europe/London');
});

it('validates only the provided fields', function () {
    $user = updateProfileActionUser([
        'bio' => 'Old bio',
        'avatar' => 'http://example.com/old.png',
    ]);
    $profile = $user->profile;
    assert($profile !== null);

    $action = app(UpdateProfileAction::class);
    $action($user, $user, UpdateProfileInput::fromValidated([
        'bio' => 'New valid bio',
    ]));

    $profile->refresh();
    expect($profile->bio)->toBe('New valid bio')
        ->and($profile->avatar)->toBe('http://example.com/old.png');
});

it('takes no avatar from the input, so that the picture changes only through the actions of the avatar', function () {
    Event::fake([UserProfileUpdated::class]);
    $user = updateProfileActionUser(['avatar' => 'https://example.com/old.png']);
    $profile = $user->profile;
    assert($profile !== null);

    $input = UpdateProfileInput::fromValidated([
        'bio' => 'A new bio',
        'avatar' => 'https://example.com/other.png',
        'avatar_url' => 'https://example.com/another.png',
    ]);

    app(UpdateProfileAction::class)($user, $user, $input);

    $profile->refresh();
    expect($input->provided)->toBe(['bio'])
        ->and($profile->bio)->toBe('A new bio')
        ->and($profile->avatar)->toBe('https://example.com/old.png');
    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->changedFields === ['bio']);
});

it('keeps the form request to the shape of the input', function () {
    expect((new UpdateProfileRequest)->rules())->toBe([
        'bio' => ['sometimes', 'nullable', 'string'],
        'phone' => ['sometimes', 'nullable', 'string'],
        'timezone' => ['sometimes', 'nullable', 'string'],
    ]);
});
