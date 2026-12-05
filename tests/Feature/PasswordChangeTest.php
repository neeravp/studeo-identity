<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\ChangePasswordAction;
use Studeo\Identity\Data\ChangePasswordInput;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUserWithoutPasswordCast;
use Studeo\Identity\Tests\TestCase;

it('updates the user password when provided the correct current password and a valid new password', function () {
    $user = HostUser::factory()->create([
        'password' => Hash::make('CurrentValidPassword123'),
    ]);

    $model = HostUserWithoutPasswordCast::query()->findOrFail((int) $user->getKey());

    $action = app(ChangePasswordAction::class);
    $action($model, $model, ChangePasswordInput::fromValidated([
        'current_password' => 'CurrentValidPassword123',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ]));

    $storedPassword = (string) DB::table($model->getTable())
        ->where($model->getKeyName(), $model->getKey())
        ->value('password');

    expect($storedPassword)->not->toBe('NewValidPassword123')
        ->and(Hash::check('NewValidPassword123', $storedPassword))->toBeTrue();
});

it('rejects a password change when the current password is wrong', function () {
    $user = HostUser::factory()->create([
        'password' => Hash::make('CurrentValidPassword123'),
    ]);

    $action = app(ChangePasswordAction::class);

    $errors = null;
    try {
        $action($user, $user, ChangePasswordInput::fromValidated([
            'current_password' => 'WrongCurrentPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toHaveKey('current_password');
});

it('rejects a password change when the new password fails the password rules', function () {
    $user = HostUser::factory()->create([
        'password' => Hash::make('CurrentValidPassword123'),
    ]);

    $action = app(ChangePasswordAction::class);

    $errors = null;
    try {
        $action($user, $user, ChangePasswordInput::fromValidated([
            'current_password' => 'CurrentValidPassword123',
            'password' => 'short1',
            'password_confirmation' => 'short1',
        ]));
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }

    expect($errors)->toHaveKey('password');
});

it('refuses to change the password of a user other than the actor', function () {
    $actor = HostUser::factory()->create([
        'password' => Hash::make('ActorPassword123'),
    ]);
    $target = HostUser::factory()->create([
        'password' => Hash::make('TargetPassword123'),
    ]);

    $action = app(ChangePasswordAction::class);

    expect(fn () => $action($actor, $target, ChangePasswordInput::fromValidated([
        'current_password' => 'TargetPassword123',
        'password' => 'NewValidPassword123',
        'password_confirmation' => 'NewValidPassword123',
    ])))->toThrow(AuthorizationException::class);
});

it('updates the password through the password update route', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'password' => Hash::make('CurrentValidPassword123'),
    ]);

    $timestamp = (int) now()->timestamp;

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => $timestamp])
        ->putJson('/user/password', [
            'current_password' => 'CurrentValidPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ]);

    $response->assertOk();

    $model = HostUserWithoutPasswordCast::query()->findOrFail((int) $user->getKey());
    $stored = (string) DB::table($model->getTable())
        ->where($model->getKeyName(), $model->getKey())
        ->value('password');

    expect($stored)->not->toBe('NewValidPassword123')
        ->and(Hash::check('NewValidPassword123', $stored))->toBeTrue();
});

it('refuses the password update route without recent confirmation', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->create([
        'password' => Hash::make('CurrentValidPassword123'),
    ]);

    $response = $this->actingAs($user)
        ->putJson('/user/password', [
            'current_password' => 'CurrentValidPassword123',
            'password' => 'NewValidPassword123',
            'password_confirmation' => 'NewValidPassword123',
        ]);

    $response->assertStatus(423);
});
