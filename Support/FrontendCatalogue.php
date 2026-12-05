<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * The frontends that `identity:install` can require, in one place. Nothing registers into this list:
 * only a key that matches one of these entries ever reaches a process.
 */
final class FrontendCatalogue
{
    /**
     * @return list<Frontend>
     */
    public function all(): array
    {
        return [
            new Frontend('livewire', 'Livewire', 'studeo/identity-livewire', 'identity-livewire:install'),
            new Frontend('inertia', 'Inertia with Vue', 'studeo/identity-inertia-vue', 'identity-inertia-vue:install'),
        ];
    }

    public function find(string $key): ?Frontend
    {
        foreach ($this->all() as $frontend) {
            if ($frontend->key === $key) {
                return $frontend;
            }
        }

        return null;
    }
}
