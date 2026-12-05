<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Studeo\Identity\Rules\RoleRules;
use Studeo\Identity\Support\Availability;
use Studeo\Identity\Support\AvailabilityLimit;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Slug;
use Studeo\Identity\Support\Tables;

final readonly class CheckRoleSlugAvailabilityAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private RoleRules $roleRules,
        private AvailabilityLimit $limit,
    ) {}

    /**
     * Answers as the Action that creates a role would: the reserved slugs, the format and the slugs that roles have.
     */
    public function __invoke(Authenticatable $actor, string $slug): Availability
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');
        $this->limit->consume();

        return $this->answer(Slug::normalize($slug));
    }

    private function answer(string $slug): Availability
    {
        if ($this->ownerRole->is($slug)) {
            return Availability::Reserved;
        }

        $validator = Validator::make(['slug' => $slug], ['slug' => [...$this->roleRules->slug(), Rule::unique(Tables::name('roles'), 'slug')]]);
        $validator->fails();
        $failed = array_keys($validator->failed()['slug'] ?? []);

        return match (true) {
            $failed === [] => Availability::Available,
            $failed === ['Unique'] => Availability::Taken,
            default => Availability::InvalidFormat,
        };
    }
}
