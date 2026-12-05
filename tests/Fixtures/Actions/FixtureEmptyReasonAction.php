<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Fixtures\Actions;

use Studeo\Identity\Support\PublicAction;

#[PublicAction('')]
final class FixtureEmptyReasonAction
{
    public function __invoke(): void {}
}
