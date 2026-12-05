<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Studeo\Identity\Support\Tables;

it('returns table name prefixed by table_prefix for known table keys', function (string $key, string $defaultSuffix) {
    expect(Tables::name($key))->toBe('identity_'.$defaultSuffix);
})->with([
    'roles' => ['roles', 'roles'],
    'role_user' => ['role_user', 'role_user'],
    'user_profiles' => ['user_profiles', 'user_profiles'],
    'username_reservations' => ['username_reservations', 'username_reservations'],
    'role_ability' => ['role_ability', 'role_ability'],
    'pending_email_changes' => ['pending_email_changes', 'pending_email_changes'],
]);

it('reflects customized table prefix and customized table names from configuration', function () {
    config()->set('identity.table_prefix', 'app_');
    config()->set('identity.tables.roles', 'custom_roles');

    expect(Tables::name('roles'))->toBe('app_custom_roles');
});

it('throws invalid argument exception naming the key and existing keys when unknown key requested', function () {
    expect(fn () => Tables::name('unknown_table'))
        ->toThrow(
            InvalidArgumentException::class,
            'unknown_table'
        );
});

it('executes no database queries when resolving table names', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    Tables::name('roles');
    Tables::name('role_user');
    Tables::name('user_profiles');
    Tables::name('username_reservations');

    expect($queries)->toBeEmpty();
});
