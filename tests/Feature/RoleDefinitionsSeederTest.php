<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Actions\CreateRoleAction;
use Studeo\Identity\Actions\DefineRolesAction;
use Studeo\Identity\Data\CreateRoleInput;
use Studeo\Identity\Data\RoleDefinitionInput;
use Studeo\Identity\Database\Seeders\RoleDefinitionsSeeder;
use Studeo\Identity\Events\RoleAbilitiesMapped;
use Studeo\Identity\Events\RoleCreated;
use Studeo\Identity\Events\RoleUpdated;
use Studeo\Identity\Exceptions\AbilityNotMappableException;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

beforeEach(function () {
    config()->set('identity.owner_role', 'admin');
    $application = app();
    assert($application instanceof Application);
    $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
    $application->forgetScopedInstances();
    app(AbilityRegistry::class)->register(['forum.topics.pin', 'forum.topics.move', 'blog.posts.publish']);
});

/**
 * @param  list<array<string, mixed>>  $roles
 */
function seededRunner(array $roles): void
{
    $seeder = new class(app(DefineRolesAction::class), $roles) extends RoleDefinitionsSeeder
    {
        /**
         * @param  list<array<string, mixed>>  $rolesList
         */
        public function __construct(
            DefineRolesAction $defineRoles,
            private array $rolesList,
        ) {
            parent::__construct($defineRoles);
        }

        protected function roles(): array
        {
            return $this->rolesList;
        }
    };

    $seeder->run();
}

function seededRoleManager(string $slug = 'admin'): HostUser
{
    config()->set('identity.owner_role', $slug);

    $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
    /** @var HostUser $manager */
    $manager = HostUser::factory()->create();
    $role->users()->attach($manager->getKey());

    return $manager;
}

it('creates the roles with their name, description and abilities', function () {
    seededRunner([
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'description' => 'Can edit content',
            'abilities' => ['forum.topics.pin', 'forum.topics.move'],
        ],
    ]);

    $role = Role::where('slug', 'editor')->first();
    expect($role)->not->toBeNull()
        ->and($role?->name)->toBe('Editor')
        ->and($role?->description)->toBe('Can edit content');

    $abilities = RoleAbility::where('role_id', $role?->id)->pluck('ability')->all();
    expect($abilities)->toEqualCanonicalizing(['forum.topics.pin', 'forum.topics.move']);
});

it('stores an ability that an entry lists twice only once', function () {
    seededRunner([
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'description' => 'Can edit content',
            'abilities' => ['forum.topics.pin', 'forum.topics.pin', 'forum.topics.move'],
        ],
    ]);

    $role = Role::where('slug', 'editor')->first();
    $abilities = RoleAbility::where('role_id', $role?->id)->pluck('ability')->all();

    expect($abilities)->toEqualCanonicalizing(['forum.topics.pin', 'forum.topics.move']);
});

it('changes nothing when the same roles are seeded again', function () {
    $data = [
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'description' => 'Can edit content',
            'abilities' => ['forum.topics.pin'],
        ],
    ];

    seededRunner($data);
    $countBefore = Role::count();
    $abilityCountBefore = RoleAbility::count();

    seededRunner($data);
    expect(Role::count())->toBe($countBefore)
        ->and(RoleAbility::count())->toBe($abilityCountBefore);
});

it('updates the name, description and abilities of an existing role and removes abilities that are no longer listed', function () {
    seededRunner([
        [
            'slug' => 'editor',
            'name' => 'Original Editor',
            'description' => 'Original Description',
            'abilities' => ['forum.topics.pin', 'forum.topics.move'],
        ],
    ]);

    seededRunner([
        [
            'slug' => 'editor',
            'name' => 'Updated Editor',
            'description' => 'Updated Description',
            'abilities' => ['forum.topics.move', 'blog.posts.publish'],
        ],
    ]);

    $role = Role::where('slug', 'editor')->first();
    expect($role?->name)->toBe('Updated Editor')
        ->and($role?->description)->toBe('Updated Description');

    $abilities = RoleAbility::where('role_id', $role?->id)->pluck('ability')->all();
    expect($abilities)->toEqualCanonicalizing(['forum.topics.move', 'blog.posts.publish']);
});

it('refuses a reserved slug and writes nothing', function (Closure $datasetSetup) {
    /** @var array{slug: string} $case */
    $case = $datasetSetup();

    $entries = [
        [
            'slug' => 'author',
            'name' => 'Author',
            'description' => 'Author role',
            'abilities' => ['forum.topics.pin'],
        ],
        [
            'slug' => $case['slug'],
            'name' => 'Reserved Role',
            'description' => 'Reserved description',
            'abilities' => [],
        ],
    ];

    expect(fn () => seededRunner($entries))
        ->toThrow(OwnerRoleDefinitionException::class);

    expect(Role::where('slug', 'author')->exists())->toBeFalse()
        ->and(Role::where('slug', $case['slug'])->exists())->toBeFalse();
})->with([
    'administrator role' => fn (): array => [
        'slug' => 'admin',
    ],
]);

it('refuses an invalid slug and writes nothing', function (string $slug) {
    $entries = [
        [
            'slug' => $slug,
            'name' => 'Test Role',
        ],
    ];

    $caught = null;
    try {
        seededRunner($entries);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('roles.0.slug');
    expect(Role::count())->toBe(0);
})->with([
    'space' => 'has space',
    'one character' => 'a',
    'empty' => '',
]);

it('refuses a slug that appears twice in the list and writes nothing', function () {
    $entries = [
        [
            'slug' => 'editor',
            'name' => 'Editor 1',
        ],
        [
            'slug' => 'editor',
            'name' => 'Editor 2',
        ],
    ];

    $caught = null;
    try {
        seededRunner($entries);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    /** @var ValidationException $caught */
    expect($caught->errors())->toHaveKey('roles.1.slug');
    expect(Role::count())->toBe(0);
});

it('refuses an ability that is not in the catalogue and writes nothing', function () {
    $entries = [
        [
            'slug' => 'author',
            'name' => 'Author',
            'abilities' => ['forum.topics.pin'],
        ],
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'abilities' => ['unknown.ability'],
        ],
    ];

    expect(fn () => seededRunner($entries))
        ->toThrow(AbilityNotMappableException::class);

    expect(Role::where('slug', 'author')->exists())->toBeFalse()
        ->and(Role::where('slug', 'editor')->exists())->toBeFalse();
});

it('refuses an ability reserved by Identity and says it is reserved', function (string $ability) {
    $entries = [
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'abilities' => [$ability],
        ],
    ];

    $caught = null;
    try {
        seededRunner($entries);
    } catch (AbilityNotMappableException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(AbilityNotMappableException::class);
    /** @var AbilityNotMappableException $caught */
    expect($caught->getMessage())->toContain('reserved');
    expect(Role::where('slug', 'editor')->exists())->toBeFalse();
})->with([
    'identity.update-password' => 'identity.update-password',
    'identity.anything' => 'identity.anything',
]);

it('refuses an entry with a missing or wrongly typed field and writes nothing', function (array $entry) {
    $caught = null;
    try {
        seededRunner([$entry]);
    } catch (ValidationException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(ValidationException::class);
    expect(Role::count())->toBe(0);
})->with([
    'no slug' => fn (): array => ['name' => 'Editor'],
    'no name' => fn (): array => ['slug' => 'editor'],
    'name array' => fn (): array => ['name' => ['not', 'a', 'string'], 'slug' => 'editor'],
    'description array' => fn (): array => ['name' => 'Editor', 'slug' => 'editor', 'description' => ['not', 'a', 'string']],
]);

it('dispatches no role event', function () {
    Event::fake([RoleCreated::class, RoleUpdated::class, RoleAbilitiesMapped::class]);

    seededRunner([
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'description' => 'Can edit content',
            'abilities' => ['forum.topics.pin'],
        ],
    ]);

    Event::assertNotDispatched(RoleCreated::class);
    Event::assertNotDispatched(RoleUpdated::class);
    Event::assertNotDispatched(RoleAbilitiesMapped::class);
});

it('needs no signed-in user and no ability', function () {
    expect(auth()->check())->toBeFalse();

    seededRunner([
        [
            'slug' => 'editor',
            'name' => 'Editor',
            'abilities' => ['forum.topics.pin'],
        ],
    ]);

    expect(Role::where('slug', 'editor')->exists())->toBeTrue();
});

it('trims and lower-cases the slug of an entry', function () {
    seededRunner([
        [
            'slug' => '  CONTENT-EDITOR  ',
            'name' => 'Content Editor',
        ],
    ]);

    expect(Role::where('slug', 'content-editor')->exists())->toBeTrue();
});

it('applies the same name, slug and description rules as the create action', function (string $name, string $slug, ?string $description) {
    $manager = seededRoleManager();

    $defineCaught = null;
    try {
        app(DefineRolesAction::class)([
            RoleDefinitionInput::fromValidated([
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
            ]),
        ]);
    } catch (ValidationException $e) {
        $defineCaught = $e;
    }

    $createCaught = null;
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
        $createCaught = $e;
    }

    expect($defineCaught)->toBeInstanceOf(ValidationException::class)
        ->and($createCaught)->toBeInstanceOf(ValidationException::class);
})->with([
    'empty name' => ['', 'valid-slug', 'Valid description'],
    'name of 256 characters' => [str_repeat('a', 256), 'valid-slug', 'Valid description'],
    'slug with a space' => ['Valid Name', 'has space', 'Valid description'],
    'description of 256 characters' => ['Valid Name', 'valid-slug', str_repeat('a', 256)],
]);

it('accepts an empty abilities list and a role without abilities', function () {
    seededRunner([
        [
            'slug' => 'viewer',
            'name' => 'Viewer',
            'abilities' => [],
        ],
        [
            'slug' => 'guest-role',
            'name' => 'Guest Role',
        ],
    ]);

    expect(Role::where('slug', 'viewer')->exists())->toBeTrue()
        ->and(Role::where('slug', 'guest-role')->exists())->toBeTrue()
        ->and(RoleAbility::whereIn('role_id', Role::pluck('id'))->count())->toBe(0);
});
