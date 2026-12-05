<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
});

function preloadedRolesHolder(string ...$slugs): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    foreach ($slugs as $slug) {
        Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)])->users()->attach($user->getKey());
    }

    return $user;
}

function preloadedRolesQueries(Closure $work): int
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $work();

    return count(DB::getQueryLog());
}

it('reads the roles of a preloaded user in order without a query', function () {
    $user = preloadedRolesHolder('writer', 'editor');
    Role::preloadFor([$user]);
    $slugs = [];

    $queries = preloadedRolesQueries(function () use ($user, &$slugs): void {
        $slugs = Role::slugsHeldBy($user);
    });

    expect($slugs)->toBe(['editor', 'writer'])->and($queries)->toBe(0);
});

it('gives a preloaded user who holds no role an empty set', function () {
    $user = preloadedRolesHolder();
    Role::preloadFor([$user]);

    expect(Role::slugsHeldBy($user))->toBe([]);
});

it('loads the roles of several users with one query and keeps each user\'s own', function () {
    $first = preloadedRolesHolder('editor');
    $second = preloadedRolesHolder('writer', 'owner');
    $third = preloadedRolesHolder();

    $queries = preloadedRolesQueries(fn () => Role::preloadFor([$first, $second, $third]));

    expect($queries)->toBe(1)
        ->and([Role::slugsHeldBy($first), Role::slugsHeldBy($second), Role::slugsHeldBy($third)])->toBe([['editor'], ['owner', 'writer'], []]);
});

it('asks no question when the policy judges users whose roles are preloaded', function () {
    $admin = preloadedRolesHolder('admin');
    $target = preloadedRolesHolder('editor');
    Role::preloadFor([$admin, $target]);
    $answers = [];

    $queries = preloadedRolesQueries(function () use ($admin, $target, &$answers): void {
        $gate = Gate::forUser($admin);
        $answers = [
            $gate->allows('identity.suspend-user', $target),
            $gate->allows('identity.delete-user', $target),
            $gate->allows('identity.change-user-email', $target),
        ];
    });

    expect($answers)->toBe([true, true, true])->and($queries)->toBe(0);
});

it('asks the database for the roles of a user who was not preloaded, in order', function () {
    $user = preloadedRolesHolder('writer', 'editor');
    $slugs = [];

    $queries = preloadedRolesQueries(function () use ($user, &$slugs): void {
        $slugs = Role::slugsHeldBy($user);
    });

    expect($slugs)->toBe(['editor', 'writer'])->and($queries)->toBe(1);
});

it('sees a role granted after the first answer for a user who was not preloaded', function () {
    $user = preloadedRolesHolder();
    $before = Role::slugsHeldBy($user);
    Role::firstOrCreate(['slug' => 'editor'], ['name' => 'Editor'])->users()->attach($user->getKey());

    expect($before)->toBe([])->and(Role::slugsHeldBy($user))->toBe(['editor']);
});
