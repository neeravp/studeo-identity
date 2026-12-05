<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Studeo\Identity\Support\AbilityCatalogue;

final class ListAbilitiesAction
{
    public function __construct(
        private AbilityCatalogue $catalogue,
    ) {}

    /**
     * @return list<string>
     */
    public function __invoke(Authenticatable $actor): array
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        return $this->catalogue->all();
    }
}
