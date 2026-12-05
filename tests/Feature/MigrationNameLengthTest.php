<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Tests\TestCase;

/**
 * Every index and foreign key name that the package migrations would create, read from the
 * statements the migrations produce when they only pretend to run. The statements are the ones
 * of the configured database, so the check holds on every supported database.
 *
 * @return list<string>
 */
function migrationNames(): array
{
    $files = File::glob(__DIR__.'/../../database/migrations/*.php');
    sort($files);
    $names = [];

    foreach ($files as $file) {
        $migration = require $file;

        $queries = DB::pretend(fn () => $migration->up());

        foreach ($queries as $query) {
            preg_match_all('/\b(?:constraint|index|unique|key)\s+[`"]([^`"]+)[`"]/i', $query['query'], $found);
            array_push($names, ...$found[1]);
        }
    }

    return $names;
}

it('creates no index or foreign key name that is longer than a database accepts', function (string $prefix) {
    /** @var TestCase $this */
    config()->set('identity.table_prefix', $prefix);

    $names = migrationNames();

    expect($names)->not->toBeEmpty();

    foreach ($names as $name) {
        expect(strlen($name))->toBeLessThanOrEqual(64, $name);
    }

    expect(count($names))->toBe(count(array_unique($names)));
})->with([
    'default prefix' => ['identity_'],
    'long prefix' => ['a_very_long_table_prefix_of_the_host_application_'],
]);

it('keeps the name Laravel would choose when it fits', function () {
    expect(Tables::indexName('roles', ['slug'], 'unique'))->toBe('identity_roles_slug_unique')
        ->and(Tables::indexName('role_user', ['user_id', 'role_id'], 'unique'))->toBe('identity_role_user_user_id_role_id_unique');
});

it('cuts a name that is too long, ends it in a hash and gives the same name every time', function () {
    $name = Tables::indexName('pending_email_changes', ['original_address_hash', 'confirmed_address_hash'], 'unique');

    expect(strlen($name))->toBe(Tables::MAX_INDEX_NAME_LENGTH)
        ->and($name)->toStartWith('identity_pending_email_changes_original_address_hash_')
        ->and($name)->toBe(Tables::indexName('pending_email_changes', ['original_address_hash', 'confirmed_address_hash'], 'unique'))
        ->and($name)->not->toBe(Tables::indexName('pending_email_changes', ['original_address_hash', 'confirmed_address_hash'], 'index'));
});
