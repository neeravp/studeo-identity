<?php

declare(strict_types=1);

namespace Studeo\Identity\Rules;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

final class PasswordRules
{
    public function __construct(
        private Repository $config,
    ) {}

    /**
     * The rule that saves a password: the local rules and, when the configuration asks for it, the check against known breaches.
     */
    public function make(): Password
    {
        $rule = $this->local();
        $this->applyUncompromisedRequirement($rule);

        return $rule;
    }

    /**
     * The local rules of a password (length and characters of the configuration), without any call to a service: for a field that is checked as the user types.
     */
    public function local(): Password
    {
        $rule = Password::min($this->resolveMinLength());
        $this->applyCharacterRequirements($rule);

        return $rule;
    }

    private function resolveMinLength(): int
    {
        return (int) $this->requireConfig('identity.password.min_length');
    }

    private function applyCharacterRequirements(Password $rule): void
    {
        if ((bool) $this->requireConfig('identity.password.require_letters')) {
            $rule->letters();
        }

        if ((bool) $this->requireConfig('identity.password.require_numbers')) {
            $rule->numbers();
        }

        if ((bool) $this->requireConfig('identity.password.require_symbols')) {
            $rule->symbols();
        }
    }

    private function applyUncompromisedRequirement(Password $rule): void
    {
        if ($this->requiresUncompromised()) {
            $rule->uncompromised($this->uncompromisedThreshold());
        }
    }

    /**
     * The requirements that the configuration puts on a password, in the order to show them: the length, then each kind of character that it asks for; the check against known breaches is not one of them.
     *
     * @return list<array{rule: 'length'|'letters'|'numbers'|'symbols', min: int|null}>
     */
    public function requirements(): array
    {
        $requirements = [['rule' => 'length', 'min' => $this->resolveMinLength()]];

        foreach (['letters', 'numbers', 'symbols'] as $kind) {
            if ((bool) $this->requireConfig("identity.password.require_{$kind}")) {
                $requirements[] = ['rule' => $kind, 'min' => null];
            }
        }

        return $requirements;
    }

    /**
     * Which of the requirements a password meets, by rule: each is judged by the framework's own rule built from the same configuration, so a password meets all of them exactly when `local()` accepts it.
     *
     * @return array<string, bool>
     */
    public function evaluate(string $password): array
    {
        $met = [];

        foreach ($this->requirements() as $requirement) {
            $met[$requirement['rule']] = Validator::make(['password' => $password], ['password' => ['required', $this->ruleOf($requirement)]])->passes();
        }

        return $met;
    }

    /**
     * Whether the rule that saves a password checks it against known breaches.
     */
    public function requiresUncompromised(): bool
    {
        return (bool) $this->requireConfig('identity.password.uncompromised');
    }

    /**
     * How many times a password may appear in the known breaches before it is refused.
     */
    public function uncompromisedThreshold(): int
    {
        return (int) $this->requireConfig('identity.password.uncompromised_threshold');
    }

    /**
     * How many seconds the check against known breaches may take.
     */
    public function uncompromisedTimeout(): int
    {
        return (int) $this->requireConfig('identity.password.uncompromised_timeout');
    }

    /**
     * @param  array{rule: 'length'|'letters'|'numbers'|'symbols', min: int|null}  $requirement
     */
    private function ruleOf(array $requirement): Password
    {
        return match ($requirement['rule']) {
            'length' => Password::min($requirement['min'] ?? 0),
            'letters' => Password::min(1)->letters(),
            'numbers' => Password::min(1)->numbers(),
            'symbols' => Password::min(1)->symbols(),
        };
    }

    private function requireConfig(string $key): mixed
    {
        if (! $this->config->has($key)) {
            throw new RuntimeException("Missing required configuration key [{$key}].");
        }

        return $this->config->get($key);
    }
}
