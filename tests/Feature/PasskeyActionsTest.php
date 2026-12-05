<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Passkey;
use Studeo\Identity\Actions\DeletePasskeyAction;
use Studeo\Identity\Actions\ListPasskeysAction;
use Studeo\Identity\Data\PasskeyData;
use Studeo\Identity\Http\Controllers\PasskeyDeleteController;
use Studeo\Identity\Http\Controllers\PasskeyListController;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

function passkeyOf(HostUser $user, string $name, string $credential): Passkey
{
    /** @var Passkey $passkey */
    $passkey = $user->passkeys()->create(['name' => $name, 'credential_id' => $credential, 'credential' => ['key' => $credential]]);

    return $passkey;
}

it('lists the passkeys of a user, oldest first, as passkey data', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $newer = passkeyOf($user, 'Newer', 'cred-newer');
    $older = passkeyOf($user, 'Older', 'cred-older');

    DB::table('passkeys')->where('id', $newer->id)->update(['created_at' => now()->subHour(), 'last_used_at' => now()->subMinutes(30)]);
    DB::table('passkeys')->where('id', $older->id)->update(['created_at' => now()->subDays(2), 'last_used_at' => null]);

    $list = app(ListPasskeysAction::class)($user, $user);

    expect($list)->toHaveCount(2)
        ->and($list[0])->toBeInstanceOf(PasskeyData::class)
        ->and($list[0]->name)->toBe('Older')
        ->and($list[0]->id)->toBe((string) $older->id)
        ->and($list[0]->lastUsedAt)->toBeNull()
        ->and($list[1]->name)->toBe('Newer')
        ->and($list[1]->lastUsedAt)->not->toBeNull();
});

it('lists no passkey of another user and an empty list for a user without passkeys', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    passkeyOf($other, 'Not yours', 'cred-other');

    expect(app(ListPasskeysAction::class)($user, $user))->toBe([]);
});

it('refuses to list the passkeys of another user', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();

    expect(fn () => app(ListPasskeysAction::class)($other, $user))->toThrow(AuthorizationException::class);
});

it('removes the passkey that is named and no other', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    $first = passkeyOf($user, 'First', 'cred-first');
    $second = passkeyOf($user, 'Second', 'cred-second');

    app(DeletePasskeyAction::class)($user, $user, (string) $first->id);

    expect($user->passkeys()->pluck('name')->all())->toBe(['Second'])
        ->and(DB::table('passkeys')->where('id', $second->id)->exists())->toBeTrue();
});

it('answers not found, and removes nothing, for a passkey of another user and for one that does not exist', function (bool $ofAnotherUser) {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $theirs = passkeyOf($other, 'Theirs', 'cred-theirs');
    $id = $ofAnotherUser ? (string) $theirs->id : '999999';

    expect(fn () => app(DeletePasskeyAction::class)($user, $user, $id))->toThrow(ModelNotFoundException::class)
        ->and(DB::table('passkeys')->where('id', $theirs->id)->exists())->toBeTrue();
})->with(['a passkey of another user' => [true], 'a passkey that does not exist' => [false]]);

it('refuses to remove a passkey of another user when the actor is not that user', function () {
    /** @var HostUser $user */
    $user = HostUser::factory()->create();
    /** @var HostUser $other */
    $other = HostUser::factory()->create();
    $passkey = passkeyOf($user, 'Mine', 'cred-mine');

    expect(fn () => app(DeletePasskeyAction::class)($other, $user, (string) $passkey->id))->toThrow(AuthorizationException::class)
        ->and(DB::table('passkeys')->where('id', $passkey->id)->exists())->toBeTrue();
});

it('calls the Actions from the list route and from the route that deletes', function () {
    $routes = app('router')->getRoutes();

    expect($routes->getByName('passkey.destroy')?->getActionName())->toBe(PasskeyDeleteController::class)
        ->and($routes->getByName('identity.passkeys.index')?->getActionName())->toBe(PasskeyListController::class);
});
