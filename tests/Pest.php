<?php

declare(strict_types=1);

use Studeo\Identity\Tests\Support\ApiGuardTestCase;
use Studeo\Identity\Tests\Support\IgnoredRoutesTestCase;
use Studeo\Identity\Tests\Support\InstallTestCase;
use Studeo\Identity\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');
uses(InstallTestCase::class)->in('Install');
uses(IgnoredRoutesTestCase::class)->in('IgnoredRoutes');
uses(ApiGuardTestCase::class)->in('ApiGuard');
