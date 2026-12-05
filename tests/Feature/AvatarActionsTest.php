<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\RemoveAvatarAction;
use Studeo\Identity\Actions\UpdateAvatarAction;
use Studeo\Identity\Actions\UpdateProfileAction;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Data\UpdateProfileInput;
use Studeo\Identity\Events\UserProfileUpdated;
use Studeo\Identity\Jobs\DeleteStoredAvatar;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\AvatarPictures;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
    Storage::fake('public');
});

function avatarUser(?string $avatar = null): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'avatar_'.$user->getKey().'_'.uniqid(),
        'avatar' => $avatar,
    ]);

    return $user;
}

function avatarOf(HostUser $user): ?string
{
    return UserProfile::query()->forUser($user)->value('avatar');
}

/**
 * @return list<string> the files that the disk holds
 */
function avatarFiles(): array
{
    return array_values(Storage::disk('public')->allFiles());
}

it('stores an uploaded picture in every size of the preset and keeps only the directory in the profile', function () {
    Event::fake([UserProfileUpdated::class]);
    $user = avatarUser();

    app(UpdateAvatarAction::class)($user, $user, AvatarPictures::file(300, 200));

    $directory = avatarOf($user);
    expect($directory)->toMatch('#^images/[0-9a-z]{26}-64-\d+$#')
        ->and(avatarFiles())->toHaveCount(2)
        ->and(Storage::disk('public')->exists($directory.'/64.webp'))->toBeTrue();
    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->changedFields === ['avatar'] && $event->userId === $user->getKey());
});

it('creates the profile of a user that has none', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    app(UpdateAvatarAction::class)($user, $user, AvatarPictures::file());

    expect(avatarOf($user))->not->toBeNull();
});

it('queues the removal of the picture that a new picture replaces', function () {
    Queue::fake();
    $user = avatarUser();
    $action = app(UpdateAvatarAction::class);
    $action($user, $user, AvatarPictures::file());
    $first = avatarOf($user);

    $action($user, $user, AvatarPictures::file());

    expect(avatarOf($user))->not->toBe($first);
    Queue::assertPushed(DeleteStoredAvatar::class, 1);
    Queue::assertPushed(DeleteStoredAvatar::class, fn (DeleteStoredAvatar $job): bool => $job->avatar === $first);
});

it('queues no removal when the avatar that is replaced is an https address', function () {
    Queue::fake();
    $user = avatarUser('https://example.com/old.png');

    app(UpdateAvatarAction::class)($user, $user, AvatarPictures::file());

    Queue::assertNothingPushed();
});

it('refuses a file that is not a picture with an error under avatar, writes nothing and keeps the old avatar', function () {
    Queue::fake();
    Event::fake([UserProfileUpdated::class]);
    $user = avatarUser('https://example.com/old.png');

    expect(fn () => app(UpdateAvatarAction::class)($user, $user, AvatarPictures::notAPicture()))
        ->toThrow(fn (ValidationException $e) => expect(array_keys($e->errors()))->toBe(['avatar']));

    expect(avatarOf($user))->toBe('https://example.com/old.png')
        ->and(avatarFiles())->toBe([]);
    Queue::assertNothingPushed();
    Event::assertNotDispatched(UserProfileUpdated::class);
});

it('queues the removal of the new files when the profile cannot be saved and keeps the old avatar', function () {
    Queue::fake();
    $user = avatarUser('https://example.com/old.png');
    UserProfile::saving(fn () => throw new RuntimeException('the database refused'));

    try {
        expect(fn () => app(UpdateAvatarAction::class)($user, $user, AvatarPictures::file()))
            ->toThrow(RuntimeException::class, 'the database refused');
    } finally {
        UserProfile::flushEventListeners();
    }

    expect(avatarOf($user))->toBe('https://example.com/old.png');
    Queue::assertPushed(DeleteStoredAvatar::class, function (DeleteStoredAvatar $job): bool {
        return Storage::disk('public')->exists($job->avatar.'/64.webp');
    });
});

it('refuses to set the avatar of another user and stores nothing', function () {
    $actor = avatarUser();
    $other = avatarUser();

    expect(fn () => app(UpdateAvatarAction::class)($actor, $other, AvatarPictures::file()))
        ->toThrow(AuthorizationException::class);

    expect(avatarFiles())->toBe([]);
});

it('removes an uploaded avatar, queues the removal of its files and dispatches the event', function () {
    Queue::fake();
    Event::fake([UserProfileUpdated::class]);
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file());
    $user = avatarUser($directory);

    app(RemoveAvatarAction::class)($user, $user);

    expect(avatarOf($user))->toBeNull();
    Queue::assertPushed(DeleteStoredAvatar::class, fn (DeleteStoredAvatar $job): bool => $job->avatar === $directory);
    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->changedFields === ['avatar']);
});

it('removes an https avatar without queueing anything', function () {
    Queue::fake();
    $user = avatarUser('https://example.com/old.png');

    app(RemoveAvatarAction::class)($user, $user);

    expect(avatarOf($user))->toBeNull();
    Queue::assertNothingPushed();
});

it('does nothing and dispatches no event when there is no avatar to remove', function () {
    Event::fake([UserProfileUpdated::class]);
    $user = avatarUser();

    app(RemoveAvatarAction::class)($user, $user);

    Event::assertNotDispatched(UserProfileUpdated::class);
});

it('refuses to remove the avatar of another user', function () {
    $actor = avatarUser();
    $other = avatarUser('https://example.com/old.png');

    expect(fn () => app(RemoveAvatarAction::class)($actor, $other))->toThrow(AuthorizationException::class);

    expect(avatarOf($other))->toBe('https://example.com/old.png');
});

it('does not queue a removal when the profile changes another field', function () {
    Queue::fake();
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file());
    $user = avatarUser($directory);

    app(UpdateProfileAction::class)($user, $user, UpdateProfileInput::fromValidated(['bio' => 'A new bio']));

    expect(avatarOf($user))->toBe($directory);
    Queue::assertNothingPushed();
});

it('says in plain words why a picture was refused', function (string $case, string $message) {
    $user = avatarUser();
    $file = match ($case) {
        'unreadable' => AvatarPictures::notAPicture(),
        'type' => AvatarPictures::file(100, 100, 'jpeg'),
        'bytes' => AvatarPictures::file(300, 200),
        'pixels' => AvatarPictures::file(300, 200),
        default => throw new InvalidArgumentException("Unknown case [{$case}]."),
    };

    match ($case) {
        'type' => config()->set('images.presets.avatar.accept', ['png']),
        'bytes' => config()->set('images.presets.avatar.max_bytes', 10),
        'pixels' => config()->set('images.presets.avatar.max_pixels', 100),
        default => null,
    };

    try {
        app(UpdateAvatarAction::class)($user, $user, $file);
        $errors = [];
    } catch (ValidationException $exception) {
        $errors = $exception->errors();
    }

    expect($errors['avatar'] ?? null)->toBe([$message]);
})->with([
    'a file that is not a picture' => ['unreadable', 'The file is not a picture that can be read.'],
    'a kind that is not accepted' => ['type', 'This kind of picture is not accepted.'],
    'too many bytes' => ['bytes', 'The picture is larger than the limit.'],
    'too many pixels' => ['pixels', 'The picture has too many pixels.'],
]);
