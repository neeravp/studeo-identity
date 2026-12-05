<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\CreateRoleAction;
use Studeo\Identity\Actions\DeleteRoleAction;
use Studeo\Identity\Actions\UpdateRoleAction;
use Studeo\Identity\Data\CreateRoleInput;
use Studeo\Identity\Data\UpdateRoleInput;
use Studeo\Identity\Events\RoleCreated;
use Studeo\Identity\Events\RoleDeleted;
use Studeo\Identity\Events\RoleUpdated;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Exceptions\RoleInUseException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    config()->set('identity.default_role', null);
});

function createRoleManager(string $slug = 'admin'): HostUser
{
    config()->set('identity.owner_role', $slug);

    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $manager */
    $manager = HostUser::factory()->create();
    $role->users()->attach($manager->getKey());

    return $manager;
}

function createOrdinaryUser(): HostUser
{
    /** @var HostUser $user */
    $user = HostUser::factory()->create();

    return $user;
}

it('creates a role with a name, a slug and a description', function () {
    $manager = createRoleManager();

    $role = app(CreateRoleAction::class)(
        $manager,
        CreateRoleInput::fromValidated([
            'name' => 'Editor',
            'slug' => 'editor',
            'description' => 'Can edit content',
        ])
    );

    expect($role)->toBeInstanceOf(Role::class)
        ->and($role->name)->toBe('Editor')
        ->and($role->slug)->toBe('editor')
        ->and($role->description)->toBe('Can edit content');

    expect(Role::query()->where([
        'id' => $role->id,
        'name' => 'Editor',
        'slug' => 'editor',
        'description' => 'Can edit content',
    ])->exists())->toBeTrue();
});

it('trims the name and lower-cases and trims the slug when creating a role', function () {
    $manager = createRoleManager();

    $role = app(CreateRoleAction::class)(
        $manager,
        CreateRoleInput::fromValidated([
            'name' => '  Copy Editor  ',
            'slug' => '  COPY-EDITOR  ',
            'description' => '  Handles copywriting  ',
        ])
    );

    expect($role->name)->toBe('Copy Editor')
        ->and($role->slug)->toBe('copy-editor')
        ->and($role->description)->toBe('Handles copywriting');

    $roleWithoutDesc = app(CreateRoleAction::class)(
        $manager,
        CreateRoleInput::fromValidated([
            'name' => 'Reviewer',
            'slug' => 'reviewer',
            'description' => '   ',
        ])
    );

    expect($roleWithoutDesc->description)->toBeNull();
});

it('dispatches the role created event with the identifier, slug and name after creating a role', function () {
    Event::fake([RoleCreated::class, RoleUpdated::class, RoleDeleted::class]);

    $manager = createRoleManager();

    $role = app(CreateRoleAction::class)(
        $manager,
        CreateRoleInput::fromValidated([
            'name' => 'Moderator',
            'slug' => 'moderator',
            'description' => 'Moderates comments',
        ])
    );

    Event::assertDispatched(RoleCreated::class, function (RoleCreated $event) use ($role): bool {
        return $event->roleId === $role->id
            && $event->slug === 'moderator'
            && $event->name === 'Moderator';
    });
});

it('refuses to create a role for a user without the administrator role', function () {
    Event::fake([RoleCreated::class, RoleUpdated::class, RoleDeleted::class]);

    createRoleManager();
    $ordinary = createOrdinaryUser();

    $count = Role::count();

    expect(fn () => app(CreateRoleAction::class)(
        $ordinary,
        CreateRoleInput::fromValidated([
            'name' => 'Moderator',
            'slug' => 'moderator',
        ])
    ))->toThrow(AuthorizationException::class);

    expect(Role::count())->toBe($count);
    Event::assertNotDispatched(RoleCreated::class);
});

it('refuses to create a role whose slug is the administrator role', function () {

    $manager = createRoleManager();

    expect(fn () => app(CreateRoleAction::class)(
        $manager,
        CreateRoleInput::fromValidated([
            'name' => 'Administrator Clone',
            'slug' => 'admin',
        ])
    ))->toThrow(OwnerRoleDefinitionException::class);
});

it('refuses to create a role with an invalid slug', function (string $slug) {
    $manager = createRoleManager();

    $caught = null;

    try {
        app(CreateRoleAction::class)(
            $manager,
            CreateRoleInput::fromValidated([
                'name' => 'Test Role',
                'slug' => $slug,
            ])
        );
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('slug');
})->with([
    'one character' => 'a',
    'underscore' => 'has_underscore',
    'space' => 'has space',
    'leading hyphen' => '-lead',
    'trailing hyphen' => 'trail-',
    'double hyphen' => 'double--dash',
    'too long' => str_repeat('a', 65),
    'empty' => '',
]);

it('refuses to create a role whose slug already exists', function () {
    $manager = createRoleManager();

    Role::create(['name' => 'Existing Editor', 'slug' => 'editor']);

    $caught = null;

    try {
        app(CreateRoleAction::class)(
            $manager,
            CreateRoleInput::fromValidated([
                'name' => 'Another Editor',
                'slug' => 'editor',
            ])
        );
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('slug');
});

it('refuses to create a role with an empty or too long name or a too long description', function (string $name, string $slug, ?string $description, string $field) {
    $manager = createRoleManager();

    $caught = null;

    try {
        app(CreateRoleAction::class)(
            $manager,
            CreateRoleInput::fromValidated([
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
            ])
        );
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey($field);
})->with([
    'empty name' => ['', 'valid-slug', 'Valid description', 'name'],
    'too long name' => [str_repeat('a', 256), 'valid-slug', 'Valid description', 'name'],
    'too long description' => ['Valid Name', 'valid-slug', str_repeat('a', 256), 'description'],
]);

it('changes the name and description of a role and leaves the slug unchanged', function () {
    Event::fake([RoleCreated::class, RoleUpdated::class, RoleDeleted::class]);

    $manager = createRoleManager();
    $role = Role::create([
        'name' => 'Original Name',
        'slug' => 'editor',
        'description' => 'Original Description',
    ]);

    $updated = app(UpdateRoleAction::class)(
        $manager,
        $role,
        UpdateRoleInput::fromValidated([
            'name' => 'New Name',
            'description' => 'New Description',
        ])
    );

    $role->refresh();

    expect($updated->name)->toBe('New Name')
        ->and($updated->description)->toBe('New Description')
        ->and($updated->slug)->toBe('editor')
        ->and($role->name)->toBe('New Name')
        ->and($role->description)->toBe('New Description')
        ->and($role->slug)->toBe('editor');

    Event::assertDispatched(RoleUpdated::class, function (RoleUpdated $event) use ($role): bool {
        return $event->roleId === $role->id
            && $event->slug === 'editor'
            && $event->name === 'New Name';
    });
});

it('refuses to change a role for a user without the administrator role', function () {
    createRoleManager();
    $ordinary = createOrdinaryUser();

    $role = Role::create([
        'name' => 'Original Name',
        'slug' => 'editor',
    ]);

    expect(fn () => app(UpdateRoleAction::class)(
        $ordinary,
        $role,
        UpdateRoleInput::fromValidated(['name' => 'New Name'])
    ))->toThrow(AuthorizationException::class);

    $role->refresh();
    expect($role->name)->toBe('Original Name');
});

it('refuses to change the owner role', function (Closure $datasetSetup) {
    /** @var array{slug: string} $case */
    $case = $datasetSetup();

    $manager = createRoleManager();

    $role = Role::query()->where('slug', $case['slug'])->first()
        ?? Role::create(['name' => ucfirst($case['slug']), 'slug' => $case['slug']]);

    expect(fn () => app(UpdateRoleAction::class)(
        $manager,
        $role,
        UpdateRoleInput::fromValidated(['name' => 'Attempted Change'])
    ))->toThrow(OwnerRoleDefinitionException::class);
})->with([
    'administrator role' => fn (): array => [
        'slug' => 'admin',
    ],
]);

it('refuses to change a role to an empty name', function () {
    $manager = createRoleManager();

    $role = Role::create([
        'name' => 'Original Name',
        'slug' => 'editor',
    ]);

    $caught = null;

    try {
        app(UpdateRoleAction::class)(
            $manager,
            $role,
            UpdateRoleInput::fromValidated(['name' => ''])
        );
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('name');
});

it('deletes a role that nobody holds and dispatches the role deleted event', function () {
    Event::fake([RoleCreated::class, RoleUpdated::class, RoleDeleted::class]);

    $manager = createRoleManager();
    $role = Role::create([
        'name' => 'Reviewer',
        'slug' => 'reviewer',
    ]);
    $roleId = $role->id;

    app(DeleteRoleAction::class)($manager, $role);

    expect(Role::query()->where('slug', 'reviewer')->exists())->toBeFalse();

    Event::assertDispatched(RoleDeleted::class, function (RoleDeleted $event) use ($roleId): bool {
        return $event->roleId === $roleId
            && $event->slug === 'reviewer';
    });
});

it('refuses to delete a role that a user holds', function () {
    Event::fake([RoleCreated::class, RoleUpdated::class, RoleDeleted::class]);

    $manager = createRoleManager();
    $role = Role::create([
        'name' => 'Reviewer',
        'slug' => 'reviewer',
    ]);
    $user = createOrdinaryUser();
    $role->users()->attach($user->getKey());

    expect(fn () => app(DeleteRoleAction::class)($manager, $role))
        ->toThrow(RoleInUseException::class);

    expect(Role::query()->where('slug', 'reviewer')->exists())->toBeTrue();
    Event::assertNotDispatched(RoleDeleted::class);
});

it('refuses to delete the default role', function () {
    $manager = createRoleManager();
    $role = Role::create([
        'name' => 'Member',
        'slug' => 'member',
    ]);

    config()->set('identity.default_role', 'member');

    expect(fn () => app(DeleteRoleAction::class)($manager, $role))
        ->toThrow(RoleInUseException::class);

    expect(Role::query()->where('slug', 'member')->exists())->toBeTrue();
});

it('refuses to delete the owner role', function (Closure $datasetSetup) {
    /** @var array{slug: string} $case */
    $case = $datasetSetup();

    $manager = createRoleManager();

    $role = Role::query()->where('slug', $case['slug'])->first()
        ?? Role::create(['name' => ucfirst($case['slug']), 'slug' => $case['slug']]);

    expect(fn () => app(DeleteRoleAction::class)($manager, $role))
        ->toThrow(OwnerRoleDefinitionException::class);
})->with([
    'administrator role' => fn (): array => [
        'slug' => 'admin',
    ],
]);

it('refuses to delete a role for a user without the administrator role', function () {
    createRoleManager();
    $ordinary = createOrdinaryUser();

    $role = Role::create([
        'name' => 'Reviewer',
        'slug' => 'reviewer',
    ]);

    expect(fn () => app(DeleteRoleAction::class)($ordinary, $role))
        ->toThrow(AuthorizationException::class);

    expect(Role::query()->where('slug', 'reviewer')->exists())->toBeTrue();
});

it('deletes nothing and dispatches nothing when the deletion is refused', function () {
    Event::fake([RoleCreated::class, RoleUpdated::class, RoleDeleted::class]);

    $manager = createRoleManager();
    $role = Role::create([
        'name' => 'Reviewer',
        'slug' => 'reviewer',
    ]);
    $user = createOrdinaryUser();
    $role->users()->attach($user->getKey());

    $initialCount = Role::count();

    expect(fn () => app(DeleteRoleAction::class)($manager, $role))
        ->toThrow(RoleInUseException::class);

    expect(Role::count())->toBe($initialCount);
    Event::assertNotDispatched(RoleDeleted::class);
});
