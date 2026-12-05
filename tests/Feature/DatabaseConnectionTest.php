<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Studeo\Identity\Tests\Support\TestDatabase;

it('uses the configured connection with a database name ending in _test', function () {
    expect(DB::connection()->getDriverName())->toBe(TestDatabase::driver())
        ->and(DB::connection()->getDatabaseName())->toEndWith('_test');
});
