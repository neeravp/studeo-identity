<?php

declare(strict_types=1);

namespace Studeo\Identity\Rules;

use Illuminate\Validation\Rule;
use Studeo\Identity\Support\Tier;

final class RoleRules
{
    /**
     * The rules of the name of a role.
     *
     * @return list<string>
     */
    public function name(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * The rules of the slug of a role: the format only, not the question whether it is taken.
     *
     * @return list<string>
     */
    public function slug(): array
    {
        return [
            'required',
            'string',
            'min:2',
            'max:64',
            'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/',
        ];
    }

    /**
     * The rules of the tier of a role.
     *
     * @return list<mixed>
     */
    public function tier(): array
    {
        return ['nullable', 'string', Rule::in(Tier::values())];
    }

    /**
     * The rules of the domain of a role: the format only, not the question whether the catalogue has it.
     *
     * @return list<string>
     */
    public function domain(): array
    {
        return ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/'];
    }

    /**
     * The rules of the description of a role.
     *
     * @return list<string>
     */
    public function description(): array
    {
        return ['nullable', 'string', 'max:255'];
    }
}
