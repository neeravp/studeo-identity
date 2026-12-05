<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Studeo\Identity\Actions\ShowProfileAction;
use Studeo\Identity\Contracts\AvatarStorage;
use Studeo\Identity\Contracts\UserLookupContract;
use Studeo\Identity\Data\AvatarImageData;
use Studeo\Identity\Data\AvatarRequirementsData;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\AvatarPictures;

beforeEach(function () {
    config()->set('auth.providers.users.model', HostUser::class);
    Storage::fake('public');
});

function presentedUser(?string $avatar): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'presented_'.$user->getKey(),
        'avatar' => $avatar,
    ]);

    return $user;
}

it('presents an uploaded avatar as the address of its largest size and a srcset of every size', function () {
    $storage = app(AvatarStorage::class);
    $directory = $storage->store(AvatarPictures::file(600, 600));
    $user = presentedUser($directory);

    $profile = app(ShowProfileAction::class)($user, $user);

    expect($profile->avatar)->toEndWith($directory.'/256.webp')
        ->and($profile->avatarSrcset)->toBe(Storage::disk('public')->url($directory.'/64.webp').' 64w, '.Storage::disk('public')->url($directory.'/256.webp').' 256w');
});

it('presents an https avatar as it is with no srcset and a missing avatar as nothing', function (?string $avatar) {
    $user = presentedUser($avatar);

    $profile = app(ShowProfileAction::class)($user, $user);

    expect($profile->avatar)->toBe($avatar)
        ->and($profile->avatarSrcset)->toBeNull();
})->with([
    'an https address' => ['https://example.com/a.png'],
    'no avatar' => [null],
]);

it('gives the author of a user the same picture and srcset as the profile', function () {
    $directory = app(AvatarStorage::class)->store(AvatarPictures::file(600, 600));
    $user = presentedUser($directory);

    $author = app(UserLookupContract::class)->findAuthor($user->getKey());
    $profile = app(ShowProfileAction::class)($user, $user);

    expect($author?->avatar)->toBe($profile->avatar)
        ->and($author?->avatarSrcset)->toBe($profile->avatarSrcset);
});

it('tells the largest size and the byte limit of the preset to a frontend that crops', function () {
    $requirements = app(AvatarStorage::class)->requirements();

    expect($requirements->width)->toBe(256)
        ->and($requirements->height)->toBe(256)
        ->and($requirements->maxBytes)->toBe(5 * 1024 * 1024)
        ->and($requirements->toArray())->toBe(['width' => 256, 'height' => 256, 'max_bytes' => 5242880]);
});

it('follows the preset that the configuration names and its ratio', function () {
    config()->set('images.presets.wide', ['ratio' => 2, 'widths' => [100, 400], 'quality' => 80, 'max_bytes' => 1000]);
    config()->set('identity.avatar.preset', 'wide');

    $requirements = app(AvatarStorage::class)->requirements();

    expect([$requirements->width, $requirements->height, $requirements->maxBytes])->toBe([400, 200, 1000]);
});

it('uses a store that the host binds in its place', function () {
    app()->bind(AvatarStorage::class, fn () => new class implements AvatarStorage
    {
        public function store(SplFileInfo $file): string
        {
            return 'mine';
        }

        public function delete(string $avatar): void {}

        public function isStored(string $avatar): bool
        {
            return $avatar === 'mine';
        }

        public function present(?string $avatar): AvatarImageData
        {
            return new AvatarImageData($avatar === null ? null : "https://cdn.example/{$avatar}", null);
        }

        public function requirements(): AvatarRequirementsData
        {
            return new AvatarRequirementsData(10, 10, 10);
        }
    });
    $user = presentedUser('mine');

    expect(app(ShowProfileAction::class)($user, $user)->avatar)->toBe('https://cdn.example/mine');
});
