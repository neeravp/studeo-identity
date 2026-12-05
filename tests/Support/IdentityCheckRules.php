<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Studeo\Check\Engine\RuleSet;
use Studeo\Check\Profiles\ActionRules;
use Studeo\Check\Profiles\Cap1Rules;
use Studeo\Check\Profiles\LaravelRules;
use Studeo\Identity\Support\InputData;
use Studeo\Identity\Support\OutputData;
use Studeo\Identity\Support\PublicAction;

final class IdentityCheckRules
{
    public function rules(): RuleSet
    {
        return Cap1Rules::make()->rules()->merge(
            ActionRules::make(
                systemAttribute: PublicAction::class,
            )->rules(),
            LaravelRules::make(
                inputBase: InputData::class,
                outputBase: OutputData::class,
            )->rules(),
        );
    }
}
