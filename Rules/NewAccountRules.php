<?php

declare(strict_types=1);

namespace Studeo\Identity\Rules;

final class NewAccountRules
{
    public function __construct(
        private PasswordRules $passwordRules,
    ) {}

    /**
     * @return array{name: list<string>, email: list<mixed>}
     */
    public function withoutPassword(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => EmailRules::forNewUser(),
        ];
    }

    /**
     * @return array{name: list<string>, email: list<mixed>, password: list<mixed>}
     */
    public function withPassword(): array
    {
        return [
            ...$this->withoutPassword(),
            'password' => [
                'required',
                'confirmed',
                $this->passwordRules->make(),
            ],
        ];
    }
}
