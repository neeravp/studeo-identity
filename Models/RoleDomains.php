<?php

declare(strict_types=1);

namespace Studeo\Identity\Models;

use Illuminate\Validation\ValidationException;
use Studeo\Identity\Exceptions\AbilityNotMappableException;
use Studeo\Identity\Exceptions\UnknownRoleDomainException;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityDomain;
use Studeo\Identity\Support\Tier;

/**
 * The checks on the domain of a role: a role of tier domain admin has a domain, the domain is one
 * that the ability catalogue contains, and a role with a domain maps only abilities of that domain.
 */
final class RoleDomains
{
    public function __construct(
        private AbilityCatalogue $catalogue,
    ) {}

    public function normalize(?string $domain): ?string
    {
        $trimmed = $domain === null ? null : trim($domain);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @throws ValidationException
     * @throws UnknownRoleDomainException
     */
    public function ensureValid(Tier $tier, ?string $domain, string $field = 'domain'): void
    {
        if ($domain === null) {
            if ($tier === Tier::DomainAdmin) {
                throw ValidationException::withMessages([$field => ['A role of tier domain admin needs a domain.']]);
            }

            return;
        }

        if (! $this->catalogue->hasDomain($domain)) {
            throw new UnknownRoleDomainException($domain);
        }
    }

    /**
     * @param  iterable<string>  $abilities
     *
     * @throws AbilityNotMappableException
     */
    public function ensureAbilitiesFit(?string $domain, iterable $abilities): void
    {
        if ($domain === null) {
            return;
        }

        foreach ($abilities as $ability) {
            if (! AbilityDomain::fits($domain, $ability)) {
                throw AbilityNotMappableException::outsideDomain($ability, $domain);
            }
        }
    }
}
