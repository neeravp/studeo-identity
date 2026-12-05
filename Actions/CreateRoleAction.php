<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Studeo\Identity\Data\CreateRoleInput;
use Studeo\Identity\Events\RoleCreated;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleDomains;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Rules\RoleRules;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Slug;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Support\Tier;

final class CreateRoleAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private RoleRules $roleRules,
        private RoleHierarchy $tiers,
        private RoleDomains $domains,
    ) {}

    public function __invoke(Authenticatable $actor, CreateRoleInput $input): Role
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $data = $this->normalizeInput($input);
        $this->ensureDefinitionIsAllowed($actor, $data);
        $this->validateInput($data);

        $role = $this->persistRole($data);
        $this->dispatchCreatedEvent($role);

        return $role;
    }

    /**
     * @return array{name: string, slug: string, description: ?string, tier: string, domain: ?string}
     */
    private function normalizeInput(CreateRoleInput $input): array
    {
        return [
            'name' => trim($input->name),
            'slug' => Slug::normalize($input->slug),
            'description' => $this->normalizeDescription($input->description),
            'tier' => $input->tier ?? Tier::Ordinary->value,
            'domain' => $this->domains->normalize($input->domain),
        ];
    }

    /**
     * @param  array{name: string, slug: string, description: ?string, tier: string, domain: ?string}  $data
     */
    private function ensureDefinitionIsAllowed(Authenticatable $actor, array $data): void
    {
        $this->ensureSlugIsNotReserved($data['slug']);
        $this->tiers->ensureMayDefineTier($actor, Tier::tryFrom($data['tier']));
    }

    private function normalizeDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $trimmed = trim($description);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function ensureSlugIsNotReserved(string $slug): void
    {
        if ($this->ownerRole->is($slug)) {
            throw new OwnerRoleDefinitionException($slug);
        }
    }

    /**
     * @param  array{name: string, slug: string, description: ?string, tier: string, domain: ?string}  $data
     */
    private function validateInput(array $data): void
    {
        Validator::make($data, [
            'name' => $this->roleRules->name(),
            'slug' => [
                ...$this->roleRules->slug(),
                Rule::unique(Tables::name('roles'), 'slug'),
            ],
            'description' => $this->roleRules->description(),
            'tier' => ['required', ...$this->roleRules->tier()],
            'domain' => $this->roleRules->domain(),
        ])->validate();

        $this->domains->ensureValid(Tier::from($data['tier']), $data['domain']);
    }

    /**
     * @param  array{name: string, slug: string, description: ?string, tier: string, domain: ?string}  $data
     */
    private function persistRole(array $data): Role
    {
        return Role::query()->create($data);
    }

    private function dispatchCreatedEvent(Role $role): void
    {
        event(new RoleCreated($role->id, $role->slug, $role->name));
    }
}
