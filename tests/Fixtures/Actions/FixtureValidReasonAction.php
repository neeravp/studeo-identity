<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Actions;

use Studeo\Identity\Support\PublicAction;

#[PublicAction('a stated reason')]
final class FixtureValidReasonAction
{
    public function __invoke(): void {}
}
