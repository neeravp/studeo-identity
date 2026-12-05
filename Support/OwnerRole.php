<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * The one role that is never given over HTTP except by the handover: the role of the owner.
 */
final class OwnerRole
{
    public function __construct(
        private Repository $config,
    ) {}

    public function is(string $slug): bool
    {
        return $slug === $this->slug();
    }

    public function slug(): string
    {
        $this->ensureNoProtectedRolesList();

        $slug = $this->config->get('identity.owner_role');

        if (! $this->isConfiguredSlug($slug)) {
            throw new InvalidArgumentException(
                'Configuration key [identity.owner_role] must be a non-empty string in lower case, without spaces around it.'
            );
        }

        return $slug;
    }

    private function ensureNoProtectedRolesList(): void
    {
        if ($this->config->has('identity.protected_roles')) {
            throw new InvalidArgumentException(
                'Configuration key [identity.protected_roles] is no longer supported: remove it. The only protected role is the one named by [identity.owner_role].'
            );
        }
    }

    /**
     * @phpstan-assert-if-true non-empty-string $value
     */
    private function isConfiguredSlug(mixed $value): bool
    {
        return is_string($value) && $value !== '' && Slug::isNormalized($value);
    }
}
