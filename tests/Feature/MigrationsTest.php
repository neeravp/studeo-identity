<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

it('creates the four tables with prefix and default names when migrations run', function () {
    expect(Schema::hasTable('identity_roles'))->toBeTrue()
        ->and(Schema::hasTable('identity_role_user'))->toBeTrue()
        ->and(Schema::hasTable('identity_user_profiles'))->toBeTrue()
        ->and(Schema::hasTable('identity_username_reservations'))->toBeTrue();
});

it('creates tables with custom prefix and custom names when configured', function () {
    config()->set('identity.table_prefix', 'tenant_');
    config()->set('identity.tables.roles', 'custom_roles');

    $rolesMigration = require __DIR__.'/../../database/migrations/2026_10_07_020556_create_roles_table.php';
    $rolesMigration->up();

    expect(Schema::hasTable('tenant_custom_roles'))->toBeTrue();
});

it('creates the columns and unique indexes defined in the specification', function () {
    expect(Schema::hasColumns('identity_roles', ['id', 'name', 'slug', 'description', 'created_at', 'updated_at']))->toBeTrue()
        ->and(Schema::hasColumns('identity_role_user', ['id', 'user_id', 'role_id', 'created_at', 'updated_at']))->toBeTrue()
        ->and(Schema::hasColumns('identity_user_profiles', [
            'id', 'user_id', 'username', 'bio', 'avatar', 'phone', 'timezone',
            'username_changed_at', 'invited_at', 'invitation_accepted_at', 'suspended_at', 'created_at', 'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('identity_username_reservations', [
            'id', 'username', 'reserved_by_user_id', 'reserved_until', 'created_at', 'updated_at',
        ]))->toBeTrue();

    $user1 = HostUser::factory()->create();
    $user2 = HostUser::factory()->create();

    // Unique index on roles.slug
    $roleId = DB::table('identity_roles')->insertGetId(['name' => 'Admin', 'slug' => 'admin']);
    expect(function () {
        DB::transaction(function () {
            DB::table('identity_roles')->insert(['name' => 'Admin Duplicate', 'slug' => 'admin']);
        });
    })->toThrow(QueryException::class);

    // Unique index on user_profiles.username
    DB::table('identity_user_profiles')->insert(['user_id' => $user1->getKey(), 'username' => 'alice']);
    expect(function () use ($user2) {
        DB::transaction(function () use ($user2) {
            DB::table('identity_user_profiles')->insert(['user_id' => $user2->getKey(), 'username' => 'alice']);
        });
    })->toThrow(QueryException::class);

    // Unique index on user_profiles.user_id
    expect(function () use ($user1) {
        DB::transaction(function () use ($user1) {
            DB::table('identity_user_profiles')->insert(['user_id' => $user1->getKey(), 'username' => 'alice2']);
        });
    })->toThrow(QueryException::class);

    // Unique index on role_user (user_id, role_id)
    DB::table('identity_role_user')->insert(['user_id' => $user1->getKey(), 'role_id' => $roleId]);
    expect(function () use ($user1, $roleId) {
        DB::transaction(function () use ($user1, $roleId) {
            DB::table('identity_role_user')->insert(['user_id' => $user1->getKey(), 'role_id' => $roleId]);
        });
    })->toThrow(QueryException::class);

    // Unique index on username_reservations.username
    DB::table('identity_username_reservations')->insert(['username' => 'bob', 'reserved_until' => now()->addDays(30)]);
    expect(function () {
        DB::transaction(function () {
            DB::table('identity_username_reservations')->insert(['username' => 'bob', 'reserved_until' => now()->addDays(30)]);
        });
    })->toThrow(QueryException::class);
});

it('creates invitation columns as nullable timestamps', function () {
    $user = HostUser::factory()->create();

    DB::table('identity_user_profiles')->insert([
        'user_id' => $user->getKey(),
        'username' => 'nullable_test',
        'invited_at' => null,
        'invitation_accepted_at' => null,
    ]);

    $profile = DB::table('identity_user_profiles')->where('username', 'nullable_test')->first();

    expect($profile)->not->toBeNull();
    assert($profile instanceof stdClass);
    expect($profile->invited_at)->toBeNull()
        ->and($profile->invitation_accepted_at)->toBeNull();
});

it('raises no error when migration up is executed a second time', function () {
    $migrations = [
        require __DIR__.'/../../database/migrations/2026_10_07_020546_create_user_profiles_table.php',
        require __DIR__.'/../../database/migrations/2026_10_07_020556_create_roles_table.php',
        require __DIR__.'/../../database/migrations/2026_10_07_020629_create_role_user_table.php',
    ];

    foreach ($migrations as $migration) {
        expect(fn () => $migration->up())->not->toThrow(Throwable::class);
    }
});

it('removes tables when migration down is executed', function () {
    $roleUserMigration = require __DIR__.'/../../database/migrations/2026_10_07_020629_create_role_user_table.php';
    $roleUserMigration->down();

    expect(Schema::hasTable('identity_role_user'))->toBeFalse();
});

it('cascades deletion of role to pivot table rows', function () {
    $user = HostUser::factory()->create();
    $role = Role::create(['name' => 'Manager', 'slug' => 'manager']);

    DB::table('identity_role_user')->insert([
        'user_id' => $user->getKey(),
        'role_id' => $role->getKey(),
    ]);

    expect(DB::table('identity_role_user')->where('role_id', $role->getKey())->count())->toBe(1);

    $role->delete();

    expect(DB::table('identity_role_user')->where('role_id', $role->getKey())->count())->toBe(0);
});

it('creates the role ability table with one row for each role and ability pair', function () {
    expect(Schema::hasTable('identity_role_ability'))->toBeTrue()
        ->and(Schema::hasColumns('identity_role_ability', ['id', 'role_id', 'ability', 'created_at', 'updated_at']))->toBeTrue();

    $roleId = DB::table('identity_roles')->insertGetId(['name' => 'Editor', 'slug' => 'editor']);
    DB::table('identity_role_ability')->insert(['role_id' => $roleId, 'ability' => 'articles.edit']);

    expect(function () use ($roleId) {
        DB::transaction(function () use ($roleId) {
            DB::table('identity_role_ability')->insert(['role_id' => $roleId, 'ability' => 'articles.edit']);
        });
    })->toThrow(QueryException::class);
});

it('adds a nullable suspended_at column to the user profiles table', function () {
    expect(Schema::hasColumn('identity_user_profiles', 'suspended_at'))->toBeTrue();

    $user = HostUser::factory()->create();

    DB::table('identity_user_profiles')->insert([
        'user_id' => $user->getKey(),
        'username' => 'suspended_column_test',
    ]);

    $profile = DB::table('identity_user_profiles')->where('username', 'suspended_column_test')->first();

    expect($profile)->not->toBeNull();
    assert($profile instanceof stdClass);
    expect($profile->suspended_at)->toBeNull();
});

it('adds the suspended_at column once and does nothing when it runs again', function () {
    expect(Tables::name('user_profiles'))->toBe('identity_user_profiles')
        ->and(Schema::hasTable('identity_user_profiles'))->toBeTrue()
        ->and(Schema::hasColumn('identity_user_profiles', 'suspended_at'))->toBeTrue();

    Schema::table('identity_user_profiles', function (Blueprint $table) {
        $table->dropColumn('suspended_at');
    });

    expect(Schema::hasColumn('identity_user_profiles', 'suspended_at'))->toBeFalse();

    $migration = require __DIR__.'/../../database/migrations/2026_10_30_180000_add_suspended_at_to_user_profiles_table.php';
    $migration->up();

    expect(Schema::hasColumn('identity_user_profiles', 'suspended_at'))->toBeTrue();

    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });

    $migration->up();

    expect(Schema::hasColumn('identity_user_profiles', 'suspended_at'))->toBeTrue();

    $alterStatements = array_filter(
        $statements,
        fn (string $sql): bool => str_contains(strtolower($sql), 'alter table')
    );
    expect($alterStatements)->toBeEmpty();
});

it('adds the two password flag columns as nullable timestamps, once, and removes them on down', function () {
    $migration = require __DIR__.'/../../database/migrations/2026_11_07_100000_add_password_flags_to_user_profiles_table.php';
    $columns = ['password_unchecked_at', 'password_change_required_at'];

    foreach ($columns as $column) {
        expect(Schema::hasColumn('identity_user_profiles', $column))->toBeTrue();
    }

    $profile = HostUser::factory()->create()->profile()->create(['username' => 'flags']);
    expect($profile->fresh()?->password_unchecked_at)->toBeNull()
        ->and($profile->fresh()?->password_change_required_at)->toBeNull();

    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });
    $migration->up();
    $alterStatements = array_filter($statements, fn (string $sql): bool => str_contains(strtolower($sql), 'alter table'));
    expect($alterStatements)->toBeEmpty();

    $migration->down();

    foreach ($columns as $column) {
        expect(Schema::hasColumn('identity_user_profiles', $column))->toBeFalse();
    }

    $migration->down();
    $migration->up();

    foreach ($columns as $column) {
        expect(Schema::hasColumn('identity_user_profiles', $column))->toBeTrue();
    }
});

it('creates the pending email changes table with its columns and no unique index on the user or the new address', function () {
    expect(Schema::hasTable('identity_pending_email_changes'))->toBeTrue()
        ->and(Schema::hasColumns('identity_pending_email_changes', [
            'id',
            'user_id',
            'new_email',
            'old_email',
            'requested_at',
            'confirmed_at',
            'apply_after',
            'applied_at',
            'created_at',
            'updated_at',
        ]))->toBeTrue();

    $user = HostUser::factory()->create();

    DB::table('identity_pending_email_changes')->insert([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => now(),
    ]);

    DB::table('identity_pending_email_changes')->insert([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => now(),
    ]);

    expect(DB::table('identity_pending_email_changes')->count())->toBe(2);

    $row = DB::table('identity_pending_email_changes')->first();
    assert($row instanceof stdClass);
    expect($row->confirmed_at)->toBeNull()
        ->and($row->apply_after)->toBeNull()
        ->and($row->applied_at)->toBeNull();
});

it('deletes the pending email change rows of a user when the user is deleted', function () {
    $user = HostUser::factory()->create();

    DB::table('identity_pending_email_changes')->insert([
        'user_id' => $user->getKey(),
        'new_email' => 'new@example.test',
        'old_email' => 'old@example.test',
        'requested_at' => now(),
    ]);

    expect(DB::table('identity_pending_email_changes')->count())->toBe(1);

    $user->delete();

    expect(DB::table('identity_pending_email_changes')->count())->toBe(0);
});

it('runs the pending email changes migration twice without creating the table again', function () {
    Schema::dropIfExists('identity_pending_email_changes');

    $migration = require __DIR__.'/../../database/migrations/2026_11_06_100000_create_pending_email_changes_table.php';
    $migration->up();

    $statements = [];
    DB::listen(function ($query) use (&$statements) {
        $statements[] = $query->sql;
    });

    $migration->up();

    $ddlStatements = array_filter(
        $statements,
        fn (string $sql): bool => str_contains(strtolower($sql), 'create table') || str_contains(strtolower($sql), 'alter table')
    );
    expect($ddlStatements)->toBeEmpty();
});
