<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ListUsersAction;
use Studeo\Identity\Data\AdminUserListItemData;
use Studeo\Identity\Data\UserListInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\UserListLimits;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function listUsersAdmin(string $name = 'Zed Admin'): HostUser
{
    $role = Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    $admin = HostUser::factory()->create(['name' => $name, 'email' => 'admin@example.com']);
    $role->users()->attach($admin->getKey());

    return $admin;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function listUsersMember(string $name, array $attributes = []): HostUser
{
    return HostUser::factory()->create([
        'name' => $name,
        'email' => strtolower(str_replace(' ', '.', $name)).'@example.com',
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function listUsersProfile(HostUser $user, string $username, array $attributes = []): UserProfile
{
    return UserProfile::factory()->create(['user_id' => $user->getKey(), 'username' => $username, ...$attributes]);
}

function listUsersGiveRole(HostUser $user, string $slug): void
{
    Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)])->users()->attach($user->getKey());
}

/**
 * @param  array<string, mixed>  $payload
 * @return LengthAwarePaginator<int, AdminUserListItemData>
 */
function listUsersRun(HostUser $actor, array $payload = []): LengthAwarePaginator
{
    return app(ListUsersAction::class)($actor, UserListInput::fromValidated($payload));
}

/**
 * @param  array<string, mixed>  $payload
 * @return list<string>
 */
function listUsersNames(HostUser $actor, array $payload = []): array
{
    return array_values(array_map(
        fn (AdminUserListItemData $item): string => $item->name,
        listUsersRun($actor, $payload)->items(),
    ));
}

/**
 * @param  array<string, mixed>  $payload
 */
function listUsersItem(HostUser $actor, string $name, array $payload = []): AdminUserListItemData
{
    foreach (listUsersRun($actor, $payload)->items() as $item) {
        if ($item->name === $name) {
            return $item;
        }
    }

    throw new RuntimeException("The list holds no user named [{$name}].");
}

/**
 * @param  array<string, mixed>  $payload
 * @return list<string>
 */
function listUsersErrorKeys(HostUser $actor, array $payload): array
{
    try {
        listUsersRun($actor, $payload);
    } catch (ValidationException $exception) {
        return array_keys($exception->errors());
    }

    return [];
}

it('refuses a signed-in user who does not hold the administrator role', function () {
    listUsersAdmin();
    $user = listUsersMember('Plain User');

    expect(fn () => listUsersRun($user))->toThrow(AuthorizationException::class);
});

it('refuses the holder of a role other than the administrator role', function () {
    listUsersAdmin();
    $editor = listUsersMember('Edith Editor');
    listUsersGiveRole($editor, 'editor');

    expect(fn () => listUsersRun($editor))->toThrow(AuthorizationException::class);
});

it('lists the details of a user for the administrator', function () {
    $admin = listUsersAdmin();
    $bea = listUsersMember('Beatrice', ['email_verified_at' => now()]);
    listUsersProfile($bea, 'bea');
    listUsersGiveRole($bea, 'writer');
    listUsersGiveRole($bea, 'editor');

    $item = listUsersItem($admin, 'Beatrice');

    expect($item->id)->toBe((string) $bea->getKey())
        ->and($item->username)->toBe('bea')
        ->and($item->email)->toBe('beatrice@example.com')
        ->and($item->emailVerified)->toBeTrue()
        ->and($item->roles)->toBe(['editor', 'writer'])
        ->and($item->status)->toBe('active')
        ->and($item->invitationStatus)->toBe('none')
        ->and($item->createdAt)->toBeString();
});

it('marks a user whose address is not verified', function () {
    $admin = listUsersAdmin();
    listUsersMember('Unverified', ['email_verified_at' => null]);

    expect(listUsersItem($admin, 'Unverified')->emailVerified)->toBeFalse();
});

it('lists a user who has no profile as active, with no invitation and no username', function () {
    $admin = listUsersAdmin();
    listUsersMember('Profileless');

    $item = listUsersItem($admin, 'Profileless');

    expect($item->username)->toBeNull()
        ->and($item->status)->toBe('active')
        ->and($item->invitationStatus)->toBe('none');
});

it('orders by name by default and by the key for equal names', function () {
    $admin = listUsersAdmin();
    $firstCara = listUsersMember('Cara', ['email' => 'cara.1@example.com']);
    $secondCara = listUsersMember('Cara', ['email' => 'cara.2@example.com']);
    listUsersMember('Abe');
    $firstCara->forceFill(['updated_at' => now()->addMinute()])->save();

    $items = listUsersRun($admin)->items();

    expect(array_map(fn (AdminUserListItemData $item): string => $item->name, $items))->toBe(['Abe', 'Cara', 'Cara', 'Zed Admin'])
        ->and([$items[1]->id, $items[2]->id])->toBe([(string) $firstCara->getKey(), (string) $secondCara->getKey()]);
});

it('orders descending when the sort has a leading minus', function () {
    $admin = listUsersAdmin();
    listUsersMember('Abe');
    listUsersMember('Cara');

    expect(listUsersNames($admin, ['sort' => '-name']))->toBe(['Zed Admin', 'Cara', 'Abe']);
});

it('orders by each column the list offers', function (string $sort, array $expected) {
    $admin = listUsersAdmin();
    $first = listUsersMember('Aa', ['email' => 'c@x.test', 'created_at' => '2026-01-03 00:00:00']);
    $second = listUsersMember('Bb', ['email' => 'a@x.test', 'created_at' => '2026-01-02 00:00:00']);
    $third = listUsersMember('Cc', ['email' => 'b@x.test', 'created_at' => '2026-01-01 00:00:00']);
    listUsersProfile($first, 'mmm');
    listUsersProfile($second, 'zzz');
    listUsersProfile($third, 'aaa');

    expect(listUsersNames($admin, ['sort' => $sort, 'q' => '@x.test']))->toBe($expected);
})->with([
    'email' => ['email', ['Bb', 'Cc', 'Aa']],
    'email descending' => ['-email', ['Aa', 'Cc', 'Bb']],
    'username' => ['username', ['Cc', 'Aa', 'Bb']],
    'creation date' => ['created_at', ['Cc', 'Bb', 'Aa']],
    'creation date descending' => ['-created_at', ['Aa', 'Bb', 'Cc']],
]);

it('answers the page asked for with the total and the last page', function () {
    $admin = listUsersAdmin();

    foreach (['Abe', 'Bea', 'Cara', 'Dan', 'Eve'] as $name) {
        listUsersMember($name);
    }

    $page = listUsersRun($admin, ['page' => 2, 'per_page' => 2]);

    expect(array_map(fn (AdminUserListItemData $item): string => $item->name, $page->items()))->toBe(['Cara', 'Dan'])
        ->and($page->total())->toBe(6)
        ->and($page->lastPage())->toBe(3)
        ->and($page->currentPage())->toBe(2)
        ->and($page->perPage())->toBe(2);
});

it('refuses a value the list does not know', function (string $key, array $payload) {
    $admin = listUsersAdmin();

    expect(listUsersErrorKeys($admin, $payload))->toBe([$key]);
})->with([
    'page below one' => ['page', ['page' => 0]],
    'page above the largest' => ['page', ['page' => UserListLimits::MAXIMUM_PAGE + 1]],
    'page near the largest integer' => ['page', ['page' => PHP_INT_MAX]],
    'page size below one' => ['per_page', ['per_page' => 0]],
    'page size above the largest' => ['per_page', ['per_page' => 101]],
    'a column that is not offered' => ['sort', ['sort' => 'password']],
    'a descending column that is not offered' => ['sort', ['sort' => '-remember_token']],
    'a status that does not exist' => ['status', ['status' => 'banned']],
    'an invitation state that does not exist' => ['invitation', ['invitation' => 'sent']],
    'a role that does not exist' => ['role', ['role' => 'ghost']],
    'a search text that is too short' => ['q', ['q' => 'a']],
    'a search text that is too long' => ['q', ['q' => str_repeat('a', 101)]],
]);

it('accepts the largest page size and the shortest search text', function () {
    $admin = listUsersAdmin();

    expect(listUsersErrorKeys($admin, ['per_page' => 100, 'q' => 'ze']))->toBe([]);
});

it('accepts the largest page and answers it empty', function () {
    $admin = listUsersAdmin();

    $page = listUsersRun($admin, ['page' => UserListLimits::MAXIMUM_PAGE, 'per_page' => UserListLimits::MAXIMUM_PER_PAGE]);

    expect($page->items())->toBe([])
        ->and($page->currentPage())->toBe(UserListLimits::MAXIMUM_PAGE);
});

it('lists only the users with the status asked for', function (string $status, array $expected) {
    $admin = listUsersAdmin();
    listUsersMember('Plain');
    listUsersProfile(listUsersMember('Barred'), 'barred', ['suspended_at' => now()]);

    expect(listUsersNames($admin, ['status' => $status]))->toBe($expected);
})->with([
    'active' => ['active', ['Plain', 'Zed Admin']],
    'suspended' => ['suspended', ['Barred']],
]);

it('lists only the users with the invitation state asked for', function (string $invitation, array $expected) {
    $admin = listUsersAdmin();
    listUsersProfile(listUsersMember('Waiting'), 'waiting', ['invited_at' => now()]);
    listUsersProfile(listUsersMember('Joined'), 'joined', ['invited_at' => now(), 'invitation_accepted_at' => now()]);
    listUsersProfile(listUsersMember('Walkin'), 'walkin');
    listUsersMember('Profileless');

    expect(listUsersNames($admin, ['invitation' => $invitation]))->toBe($expected);
})->with([
    'none' => ['none', ['Profileless', 'Walkin', 'Zed Admin']],
    'pending' => ['pending', ['Waiting']],
    'accepted' => ['accepted', ['Joined']],
]);

it('lists only the holders of the role asked for, whatever the case of the slug', function () {
    $admin = listUsersAdmin();
    listUsersGiveRole(listUsersMember('Edith'), 'editor');
    listUsersGiveRole(listUsersMember('Author'), 'writer');
    listUsersMember('Nobody');

    expect(listUsersNames($admin, ['role' => ' Editor ']))->toBe(['Edith']);
});

it('finds a user by part of the name, the address or the username without regard to case', function (string $text) {
    $admin = listUsersAdmin();
    listUsersProfile(listUsersMember('Beatrice', ['email' => 'queen@example.com']), 'hive');
    listUsersMember('Other');

    expect(listUsersNames($admin, ['q' => $text]))->toBe(['Beatrice']);
})->with([
    'part of the name' => 'ATRI',
    'part of the address' => 'QUEEN@',
    'part of the username' => 'Hive',
]);

it('reads a percent sign and an underscore in the search text as plain characters', function (string $text, array $expected) {
    $admin = listUsersAdmin();
    listUsersMember('a_b');
    listUsersMember('axb');
    listUsersMember('100%');
    listUsersMember('1000');

    expect(listUsersNames($admin, ['q' => $text]))->toBe($expected);
})->with([
    'an underscore' => ['a_', ['a_b']],
    'a percent sign' => ['0%', ['100%']],
]);

it('offers every action on an active user who holds no special role', function () {
    $admin = listUsersAdmin();
    listUsersMember('Plain');

    $can = listUsersItem($admin, 'Plain')->can;

    expect([$can->suspend, $can->reinstate, $can->delete, $can->changeEmail])->toBe([true, false, true, true]);
});

it('offers reinstatement and not suspension for a suspended user', function () {
    $admin = listUsersAdmin();
    listUsersProfile(listUsersMember('Barred'), 'barred', ['suspended_at' => now()]);

    $can = listUsersItem($admin, 'Barred')->can;

    expect([$can->suspend, $can->reinstate])->toBe([false, true]);
});

it('offers no action on the administrator who is asking', function () {
    $admin = listUsersAdmin();

    $can = listUsersItem($admin, 'Zed Admin')->can;

    expect([$can->suspend, $can->reinstate, $can->delete, $can->changeEmail])->toBe([false, false, false, false]);
});

it('asks the database the same number of questions however many users it lists', function () {
    $admin = listUsersAdmin();
    listUsersMember('Abe');
    $count = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        listUsersRun(HostUser::query()->whereKey($admin->getKey())->firstOrFail());

        return count(DB::getQueryLog());
    };

    $few = $count();

    foreach (['Bea', 'Cara', 'Dan', 'Eve'] as $name) {
        listUsersMember($name);
    }

    expect($few)->toBeGreaterThan(0)->and($count())->toBe($few);
});
