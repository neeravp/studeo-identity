<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Studeo\Identity\Actions\CreateAdminAction;
use Studeo\Identity\Data\CreateAdminInput;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUserWithoutVerification;
use Studeo\Identity\Tests\Support\ApiPath;
use Studeo\Identity\Tests\TestCase;

it('answers 428 with a code to a JSON request of a user who has not verified the email address', function () {
    /** @var TestCase $this */
    $this->actingAs(HostUser::factory()->unverified()->create(), (string) config('fortify.guard'));

    $this->getJson(ApiPath::of('/identity/passkeys'))
        ->assertStatus(428)
        ->assertExactJson([
            'message' => __('You must verify your email address before you continue.'),
            'code' => 'email_verification_required',
        ]);
});

it('lets a user who has verified the email address through', function () {
    /** @var TestCase $this */
    $this->actingAs(HostUser::factory()->create(), (string) config('fortify.guard'));

    $this->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
});

it('lets a user who has not verified the email address through when the requirement is switched off', function () {
    /** @var TestCase $this */
    config()->set('identity.require_verified_email', false);
    $this->actingAs(HostUser::factory()->unverified()->create(), (string) config('fortify.guard'));

    $this->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
});

it('answers the 428 status page to a page request when no redirect route is configured', function () {
    /** @var TestCase $this */
    $this->actingAs(HostUser::factory()->unverified()->create(), (string) config('fortify.guard'));

    $this->get(ApiPath::of('/identity/passkeys'))->assertStatus(428);
});

it('sends a page request to the configured route and lets that route through', function () {
    /** @var TestCase $this */
    Route::middleware('web')->get('/host/verify', fn (): string => 'host page')->name('host.verify');
    app('router')->getRoutes()->refreshNameLookups();
    config()->set('identity.redirect_routes.for_email_verification', 'host.verify');
    $this->actingAs(HostUser::factory()->unverified()->create(), (string) config('fortify.guard'));

    $this->get('/user/two-factor-secret-key')->assertRedirect(route('host.verify'));
    $this->get('/host/verify')->assertOk();
});

it('names the password change first when the user must change the password and has not verified the address', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->unverified()->create();
    UserProfile::query()->create([
        'user_id' => $user->getKey(),
        'username' => 'restricted_both',
        'password_change_required_at' => now(),
    ]);
    $this->actingAs($user, (string) config('fortify.guard'));

    $this->getJson('/user/confirmed-password-status')->assertOk();
    $this->postJson('/email/verification-notification')->assertStatus(428)->assertJson(['code' => 'password_change_required']);
    $this->getJson(ApiPath::of('/identity/profile'))->assertStatus(428)->assertJson(['code' => 'password_change_required']);
});

it('ends the restriction when the user verifies the email address through the signed link', function () {
    /** @var TestCase $this */
    $user = HostUser::factory()->unverified()->create();
    $this->actingAs($user, (string) config('fortify.guard'));
    $this->getJson(ApiPath::of('/identity/passkeys'))->assertStatus(428);

    $url = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
    );
    $this->getJson($url)->assertNoContent();

    $this->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
});

it('does not restrict the first administrator, whose address the Action marks verified', function () {
    /** @var TestCase $this */
    Role::create(['name' => 'Admin', 'slug' => 'admin']);

    /** @var HostUser $admin */
    $admin = app(CreateAdminAction::class)(CreateAdminInput::fromValidated([
        'name' => 'First Admin',
        'email' => 'first-admin@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));
    $this->actingAs($admin, (string) config('fortify.guard'));

    expect($admin->hasVerifiedEmail())->toBeTrue();
    $this->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
});

it('neither marks nor requires the verification of a user model that cannot verify the address', function () {
    /** @var TestCase $this */
    config()->set('identity.user_model', HostUserWithoutVerification::class);
    config()->set('auth.providers.users.model', HostUserWithoutVerification::class);
    Role::create(['name' => 'Admin', 'slug' => 'admin']);

    /** @var HostUserWithoutVerification $admin */
    $admin = app(CreateAdminAction::class)(CreateAdminInput::fromValidated([
        'name' => 'First Admin',
        'email' => 'first-admin@example.com',
        'password' => 'ValidPassword123',
        'password_confirmation' => 'ValidPassword123',
    ]));
    $this->actingAs($admin, (string) config('fortify.guard'));

    expect($admin)->toBeInstanceOf(HostUserWithoutVerification::class)
        ->and($admin->getAttribute('email_verified_at'))->toBeNull();
    $this->getJson(ApiPath::of('/identity/passkeys'))->assertOk();
});
