<?php

declare(strict_types=1);

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Studeo\Identity\Http\Middleware\EnsureUserIsOwner;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Support\Tiers;
use Studeo\Identity\Tests\TestCase;

beforeEach(function () {
    Tiers::configure();
    Route::middleware('identity.owner')->get('/test-owner-only', fn () => response()->json(['status' => 'ok']));
});

it('registers the alias of the owner middleware', function () {
    expect(app(Router::class)->getMiddleware()['identity.owner'])->toBe(EnsureUserIsOwner::class);
});

it('lets the owner through', function () {
    /** @var TestCase $this */
    $this->actingAs(Tiers::owner())->getJson('/test-owner-only')->assertOk()->assertJson(['status' => 'ok']);
});

it('refuses with 403 every user who is not the owner, a global admin included', function (string $kind) {
    /** @var TestCase $this */
    $user = match ($kind) {
        'global admin' => Tiers::globalAdmin(),
        'domain admin' => Tiers::domainAdmin('forum'),
        'ordinary' => Tiers::ordinary(),
        'no role' => Tiers::user(),
        default => throw new InvalidArgumentException("Unknown kind [{$kind}]"),
    };

    $this->actingAs($user)->getJson('/test-owner-only')->assertForbidden();
})->with(['global admin', 'domain admin', 'ordinary', 'no role']);

it('answers 401 to a guest', function () {
    /** @var TestCase $this */
    $this->getJson('/test-owner-only')->assertUnauthorized();
});

it('refuses a user who held the owner role and handed it over', function () {
    /** @var TestCase $this */
    $former = Tiers::owner();
    $heir = Tiers::user();
    $role = Tiers::role('admin');

    $role->users()->detach($former->getKey());
    $role->users()->attach($heir->getKey());

    $this->actingAs(HostUser::query()->whereKey($former->getKey())->firstOrFail())->getJson('/test-owner-only')->assertForbidden();
    $this->actingAs(HostUser::query()->whereKey($heir->getKey())->firstOrFail())->getJson('/test-owner-only')->assertOk();
});
