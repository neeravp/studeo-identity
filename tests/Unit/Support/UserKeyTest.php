<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Studeo\Identity\Support\UserKey;
use Studeo\Identity\Tests\Fixtures\Models\HostUlidUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUuidUser;

it('instantiates user model from identity.user_model configuration', function () {
    config()->set('identity.user_model', HostUser::class);

    $model = UserKey::model();

    expect($model)->toBeInstanceOf(HostUser::class);
});

it('falls back to default guard provider model when identity.user_model is null', function () {
    config()->set('identity.user_model', null);
    config()->set('auth.defaults.guard', 'web');
    config()->set('auth.guards.web.provider', 'users');
    config()->set('auth.providers.users.model', HostUser::class);

    $model = UserKey::model();

    expect($model)->toBeInstanceOf(HostUser::class);
});

it('throws invalid argument exception naming identity.user_model when configured model is missing or invalid', function (mixed $invalidModel) {
    config()->set('identity.user_model', $invalidModel);

    expect(fn () => UserKey::model())
        ->toThrow(
            InvalidArgumentException::class,
            'identity.user_model'
        );
})->with([
    'non-existent class' => ['NonExistent\\Class'],
    'not an eloquent model' => [stdClass::class],
]);

it('throws invalid argument exception naming identity.user_model when no model configured and fallback unavailable', function () {
    config()->set('identity.user_model', null);
    config()->set('auth.defaults.guard', 'nonexistent');

    expect(fn () => UserKey::model())
        ->toThrow(
            InvalidArgumentException::class,
            'identity.user_model'
        );
});

it('adds foreignId column with cascading foreign key for incrementing integer user key', function () {
    config()->set('identity.user_model', HostUser::class);

    $connection = DB::connection();
    $connection->getSchemaBuilder();
    $blueprint = new Blueprint($connection, 'test_table');
    UserKey::foreignColumn($blueprint, 'user_id');

    $columns = $blueprint->getColumns();
    expect($columns)->toHaveCount(1);
    expect($columns[0]->get('name'))->toBe('user_id');
    expect($columns[0]->get('type'))->toBe('bigInteger');
    expect($columns[0]->get('autoIncrement'))->toBeFalse();

    $foreignCommands = array_values(array_filter(
        $blueprint->getCommands(),
        fn (Fluent $cmd): bool => $cmd->get('name') === 'foreign'
    ));
    expect($foreignCommands)->toHaveCount(1);
    expect((array) $foreignCommands[0]->get('columns'))->toBe(['user_id']);
    expect($foreignCommands[0]->get('on'))->toBe('users');
    expect((array) $foreignCommands[0]->get('references'))->toBe(['id']);
    expect($foreignCommands[0]->get('onDelete'))->toBe('cascade');
});

it('adds foreignUuid column with cascading foreign key for model using HasUuids', function () {
    config()->set('identity.user_model', HostUuidUser::class);

    $connection = DB::connection();
    $connection->getSchemaBuilder();
    $blueprint = new Blueprint($connection, 'test_table');
    UserKey::foreignColumn($blueprint, 'user_id');

    $columns = $blueprint->getColumns();
    expect($columns)->toHaveCount(1);
    expect($columns[0]->get('name'))->toBe('user_id');
    expect($columns[0]->get('type'))->toBe('uuid');

    $foreignCommands = array_values(array_filter(
        $blueprint->getCommands(),
        fn (Fluent $cmd): bool => $cmd->get('name') === 'foreign'
    ));
    expect($foreignCommands)->toHaveCount(1);
    expect((array) $foreignCommands[0]->get('columns'))->toBe(['user_id']);
    expect($foreignCommands[0]->get('on'))->toBe('users_uuid');
    expect((array) $foreignCommands[0]->get('references'))->toBe(['id']);
    expect($foreignCommands[0]->get('onDelete'))->toBe('cascade');
});

it('adds foreignUlid column with cascading foreign key for model using HasUlids', function () {
    config()->set('identity.user_model', HostUlidUser::class);

    $connection = DB::connection();
    $connection->getSchemaBuilder();
    $blueprint = new Blueprint($connection, 'test_table');
    UserKey::foreignColumn($blueprint, 'user_id');

    $columns = $blueprint->getColumns();
    expect($columns)->toHaveCount(1);
    expect($columns[0]->get('name'))->toBe('user_id');
    expect($columns[0]->get('type'))->toBe('char');
    expect($columns[0]->get('length'))->toBe(26);

    $foreignCommands = array_values(array_filter(
        $blueprint->getCommands(),
        fn (Fluent $cmd): bool => $cmd->get('name') === 'foreign'
    ));
    expect($foreignCommands)->toHaveCount(1);
    expect((array) $foreignCommands[0]->get('columns'))->toBe(['user_id']);
    expect($foreignCommands[0]->get('on'))->toBe('users_ulid');
    expect((array) $foreignCommands[0]->get('references'))->toBe(['id']);
    expect($foreignCommands[0]->get('onDelete'))->toBe('cascade');
});

it('omits cascadeOnDelete when cascade parameter is false', function () {
    config()->set('identity.user_model', HostUser::class);

    $connection = DB::connection();
    $connection->getSchemaBuilder();
    $blueprint = new Blueprint($connection, 'test_table');
    UserKey::foreignColumn($blueprint, 'user_id', cascade: false);

    $foreignCommands = array_values(array_filter(
        $blueprint->getCommands(),
        fn (Fluent $cmd): bool => $cmd->get('name') === 'foreign'
    ));
    expect($foreignCommands)->toHaveCount(1);
    expect((array) $foreignCommands[0]->get('columns'))->toBe(['user_id']);
    expect($foreignCommands[0]->get('on'))->toBe('users');
    expect((array) $foreignCommands[0]->get('references'))->toBe(['id']);
    expect($foreignCommands[0]->get('onDelete'))->toBeNull();
});

it('throws invalid argument exception when model key type is unsupported', function () {
    $unsupportedModel = new class extends Model
    {
        protected $keyType = 'string';

        public $incrementing = false;
    };

    config()->set('identity.user_model', get_class($unsupportedModel));

    $connection = DB::connection();
    $connection->getSchemaBuilder();
    $blueprint = new Blueprint($connection, 'test_table');

    expect(fn () => UserKey::foreignColumn($blueprint, 'user_id'))
        ->toThrow(
            InvalidArgumentException::class,
            'unsupported user key type, use an integer, UUID or ULID key'
        );
});

it('executes no database queries when calling UserKey helpers and creating blueprint columns', function () {
    config()->set('identity.user_model', HostUser::class);

    $connection = DB::connection();
    $connection->getSchemaBuilder();

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    UserKey::model();

    $blueprint = new Blueprint($connection, 'test_table');
    UserKey::foreignColumn($blueprint, 'user_id');

    expect($queries)->toBeEmpty();
});

it('accepts only a positive integer within range as a key of an integer-keyed user model', function (string $key, bool $expected) {
    config()->set('identity.user_model', HostUser::class);

    expect(UserKey::acceptsKey($key))->toBe($expected);
})->with([
    'valid 1' => ['1', true],
    'valid 42' => ['42', true],
    'zero' => ['0', false],
    'negative' => ['-1', false],
    'leading zero' => ['007', false],
    'alpha string' => ['abc', false],
    'float string' => ['1.5', false],
    'overflow' => ['9223372036854775808', false],
    'empty string' => ['', false],
]);

it('accepts only a UUID as a key of a UUID-keyed user model', function () {
    config()->set('identity.user_model', HostUuidUser::class);

    expect(UserKey::acceptsKey('550e8400-e29b-41d4-a716-446655440000'))->toBeTrue()
        ->and(UserKey::acceptsKey('not-a-uuid'))->toBeFalse()
        ->and(UserKey::acceptsKey('123'))->toBeFalse()
        ->and(UserKey::acceptsKey(''))->toBeFalse();
});

it('accepts only a ULID as a key of a ULID-keyed user model', function () {
    config()->set('identity.user_model', HostUlidUser::class);

    expect(UserKey::acceptsKey('01ARZ3NDEKTSV4RRFFQ69G5FAV'))->toBeTrue()
        ->and(UserKey::acceptsKey('not-a-ulid'))->toBeFalse()
        ->and(UserKey::acceptsKey('123'))->toBeFalse()
        ->and(UserKey::acceptsKey(''))->toBeFalse();
});

it('finds a user by a valid key string', function () {
    config()->set('identity.user_model', HostUser::class);
    $user = HostUser::factory()->create();

    $found = UserKey::find((string) $user->getKey());

    expect($found)->not->toBeNull()
        ->and($found?->getKey())->toBe($user->getKey());
});

it('returns null for a key that is not valid for the user model', function () {
    config()->set('identity.user_model', HostUser::class);

    expect(UserKey::find('abc'))->toBeNull()
        ->and(UserKey::find('0'))->toBeNull()
        ->and(UserKey::find('-1'))->toBeNull()
        ->and(UserKey::find('9223372036854775808'))->toBeNull()
        ->and(UserKey::find(''))->toBeNull();
});

it('returns null for a valid key that matches no user', function () {
    config()->set('identity.user_model', HostUser::class);

    expect(UserKey::find('999999'))->toBeNull();
});
