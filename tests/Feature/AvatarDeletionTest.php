<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Studeo\Identity\Actions\DeleteAccountAction;
use Studeo\Identity\Actions\DeleteUserAction;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Events\DeletingAccount;
use Studeo\Identity\Jobs\DeleteStoredAvatar;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\AvatarPictures;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('auth.providers.users.model', HostUser::class);
    Storage::fake('public');
    Notification::fake();
});

function avatarDeletionUser(?string $avatar): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'avatar_del_'.$user->getKey(),
        'avatar' => $avatar,
    ]);

    return $user;
}

it('queues the removal of the uploaded avatar of an account that its owner deletes', function () {
    Queue::fake();
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file());
    $user = avatarDeletionUser($directory);

    app(DeleteAccountAction::class)($user, $user);

    Queue::assertPushed(DeleteStoredAvatar::class, fn (DeleteStoredAvatar $job): bool => $job->avatar === $directory);
});

it('queues the removal of the uploaded avatar of a user that the administrator deletes', function () {
    Queue::fake();
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    /** @var HostUser $admin */
    $admin = HostUser::factory()->create();
    $role->users()->attach($admin->getKey());
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file());
    $target = avatarDeletionUser($directory);

    app(DeleteUserAction::class)($admin, $target);

    Queue::assertPushed(DeleteStoredAvatar::class, fn (DeleteStoredAvatar $job): bool => $job->avatar === $directory);
});

it('queues nothing when the account has an https avatar or none', function (?string $avatar) {
    Queue::fake();
    $user = avatarDeletionUser($avatar);

    app(DeleteAccountAction::class)($user, $user);

    Queue::assertNothingPushed();
})->with([
    'an https avatar' => ['https://example.com/a.png'],
    'no avatar' => [null],
]);

it('keeps the avatar when a listener vetoes the deletion', function () {
    Queue::fake();
    Event::listen(DeletingAccount::class, fn (DeletingAccount $event) => $event->veto('not now'));
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file());
    $user = avatarDeletionUser($directory);

    expect(fn () => app(DeleteAccountAction::class)($user, $user))->toThrow(Exception::class);

    Queue::assertNothingPushed();
});

it('queues nothing when the deletion fails and is rolled back after the avatar was read', function () {
    Queue::fake();
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file());
    $user = avatarDeletionUser($directory);
    HostUser::deleting(fn () => throw new RuntimeException('the database refused'));

    try {
        expect(fn () => app(DeleteAccountAction::class)($user, $user))->toThrow(RuntimeException::class);
    } finally {
        HostUser::flushEventListeners();
    }

    Queue::assertNothingPushed();
    expect(UserProfile::query()->forUser($user)->value('avatar'))->toBe($directory);
});

it('removes every file of the avatar when the job runs and leaves anything else alone', function () {
    $storage = app(AvatarStorage::class);
    $mine = $storage->store(AvatarPictures::file());
    $other = $storage->store(AvatarPictures::file());

    (new DeleteStoredAvatar($mine))->handle($storage);

    expect(Storage::disk('public')->exists($mine.'/64.webp'))->toBeFalse()
        ->and(Storage::disk('public')->exists($other.'/64.webp'))->toBeTrue();
});

it('lets the job leave a value that the store did not write untouched', function (string $value) {
    Storage::disk('public')->put('keep/me.txt', 'x');

    (new DeleteStoredAvatar($value))->handle(app(AvatarStorage::class));

    expect(Storage::disk('public')->exists('keep/me.txt'))->toBeTrue();
})->with([
    'an https address' => ['https://example.com/a.png'],
    'a folder of the disk' => ['keep'],
    'a path that climbs' => ['images/../keep'],
]);

it('carries only the string of the avatar and runs after the commit with repeated tries', function () {
    $job = new DeleteStoredAvatar('images/'.str_repeat('a', 26).'-64-256');

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->afterCommit)->toBeTrue()
        ->and($job->tries)->toBeGreaterThan(1)
        ->and($job->backoff)->not->toBeEmpty()
        ->and(array_keys(get_object_vars($job)))->toContain('avatar');
});
