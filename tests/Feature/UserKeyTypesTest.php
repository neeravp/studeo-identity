<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Tests\Fixtures\Models\HostUlidUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;
use Studeo\Identity\Tests\Fixtures\Models\HostUuidUser;

it('supports integer, UUID, and ULID host user key types across relationships and cascading deletion', function (string $modelClass) {
    config()->set('identity.user_model', $modelClass);

    /** @var Model $instance */
    $instance = new $modelClass;
    $tableName = $instance->getTable();

    Schema::dropIfExists('passkeys');
    Schema::dropIfExists('identity_username_reservations');
    Schema::dropIfExists('identity_role_user');
    Schema::dropIfExists('identity_pending_email_changes');
    Schema::dropIfExists('identity_user_profiles');
    Schema::dropIfExists('identity_role_ability');
    Schema::dropIfExists('identity_roles');
    Schema::dropIfExists($tableName);

    Schema::create($tableName, function (Blueprint $table) use ($instance) {
        if ($instance->getKeyType() === 'int') {
            $table->id();
        } elseif ($instance instanceof HostUuidUser) {
            $table->uuid('id')->primary();
        } else {
            $table->ulid('id')->primary();
        }
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
    });

    $rolesMigration = require __DIR__.'/../../database/migrations/2026_10_07_020556_create_roles_table.php';
    $profilesMigration = require __DIR__.'/../../database/migrations/2026_10_07_020546_create_user_profiles_table.php';
    $suspendedAtMigration = require __DIR__.'/../../database/migrations/2026_10_30_180000_add_suspended_at_to_user_profiles_table.php';
    $passwordFlagsMigration = require __DIR__.'/../../database/migrations/2026_11_07_100000_add_password_flags_to_user_profiles_table.php';
    $roleUserMigration = require __DIR__.'/../../database/migrations/2026_10_07_020629_create_role_user_table.php';
    $roleAbilityMigration = require __DIR__.'/../../database/migrations/2026_10_30_140000_create_role_ability_table.php';
    $pendingEmailChangesMigration = require __DIR__.'/../../database/migrations/2026_11_06_100000_create_pending_email_changes_table.php';

    $rolesMigration->up();
    $profilesMigration->up();
    $suspendedAtMigration->up();
    $passwordFlagsMigration->up();
    $roleUserMigration->up();
    $roleAbilityMigration->up();
    $pendingEmailChangesMigration->up();

    $columnTypeRoleUser = Schema::getColumnType('identity_role_user', 'user_id');
    $columnTypeProfiles = Schema::getColumnType('identity_user_profiles', 'user_id');
    $columnTypePending = Schema::getColumnType('identity_pending_email_changes', 'user_id');

    $integerTypes = ['int', 'integer', 'int2', 'int4', 'int8', 'smallint', 'bigint'];

    if ($instance->getKeyType() === 'int') {
        expect($integerTypes)->toContain($columnTypeRoleUser)
            ->and($integerTypes)->toContain($columnTypeProfiles)
            ->and($integerTypes)->toContain($columnTypePending);
    } else {
        expect($integerTypes)->not->toContain($columnTypeRoleUser)
            ->and($integerTypes)->not->toContain($columnTypeProfiles)
            ->and($integerTypes)->not->toContain($columnTypePending);
    }

    /** @var HostUser|HostUuidUser|HostUlidUser $user */
    $user = $modelClass::factory()->create();
    $role = Role::create(['name' => 'Editor', 'slug' => 'editor']);

    $user->roles()->attach($role->getKey());
    $profile = $user->profile()->create(['username' => 'testuser']);

    $user->load(['roles', 'profile']);

    expect($user->roles)->toHaveCount(1)
        ->and($user->roles->first()?->getKey())->toBe($role->getKey())
        ->and($user->profile)->not->toBeNull()
        ->and($user->profile?->username)->toBe('testuser');

    $userId = $user->getKey();
    $user->delete();

    expect(DB::table('identity_role_user')->where('user_id', $userId)->count())->toBe(0)
        ->and(DB::table('identity_user_profiles')->where('user_id', $userId)->count())->toBe(0);
})->with([
    'integer key' => [HostUser::class],
    'UUID key' => [HostUuidUser::class],
    'ULID key' => [HostUlidUser::class],
]);

it('throws invalid argument exception when host model has an unsupported key type', function () {
    $unsupportedModel = new class extends Model
    {
        protected $keyType = 'string';

        public $incrementing = false;
    };

    config()->set('identity.user_model', get_class($unsupportedModel));

    Schema::dropIfExists('identity_user_profiles');

    $profilesMigration = require __DIR__.'/../../database/migrations/2026_10_07_020546_create_user_profiles_table.php';

    expect(fn () => $profilesMigration->up())
        ->toThrow(InvalidArgumentException::class, 'unsupported user key type, use an integer, UUID or ULID key');
});

it('throws invalid argument exception naming identity.user_model when model is unset or invalid', function () {
    config()->set('identity.user_model', 'NonExistent\\Model\\Class');

    Schema::dropIfExists('identity_user_profiles');

    $profilesMigration = require __DIR__.'/../../database/migrations/2026_10_07_020546_create_user_profiles_table.php';

    expect(fn () => $profilesMigration->up())
        ->toThrow(InvalidArgumentException::class, 'identity.user_model');
});
