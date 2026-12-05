<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Studeo\Identity\Identity;
use Studeo\Identity\Tests\TestCase;

/**
 * A test case whose application boots with route groups ignored, as a frontend package makes it
 * with a call in the register method of its provider: the call must come before the providers boot.
 */
abstract class IgnoredRoutesTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        Identity::flushState();
        Identity::ignoreRoutes('credentials', 'api.admin');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Identity::flushState();
    }
}
