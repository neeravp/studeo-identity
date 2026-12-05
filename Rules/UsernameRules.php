<?php

declare(strict_types=1);

namespace Studeo\Identity\Rules;

use Closure;
use Studeo\Identity\Support\UsernameFormat;

final class UsernameRules
{
    public function __construct(
        private UsernameFormat $format,
    ) {}

    /**
     * The format of a username as the Action that changes it decides it, without the question whether it is taken: for a field that is checked as the user types.
     *
     * The length, the pattern and the reserved words of the configuration are judged on the trimmed lower-case value, as the Action does.
     *
     * @return list<mixed>
     */
    public function format(): array
    {
        return [
            'required',
            'string',
            fn (string $attribute, mixed $value, Closure $fail) => $this->format->isValid($this->format->normalize((string) $value)) || $fail('The :attribute is not valid.'),
        ];
    }
}
