<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Data\UpdateRoleInput;
use Studeo\Identity\Events\RoleUpdated;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleDomains;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Rules\RoleRules;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Tier;

final class UpdateRoleAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private RoleRules $roleRules,
        private RoleHierarchy $tiers,
        private RoleDomains $domains,
    ) {}

    public function __invoke(Authenticatable $actor, Role $role, UpdateRoleInput $input): Role
    {
        Gate::forUser($actor)->authorize('identity.manage-roles');

        $this->ensureDefinitionIsAllowed($actor, $role, $input);

        $data = $this->normalizeInput($role, $input);
        $this->validateInput($data);
        $this->ensureTierAndDomainFit($role, $data);

        $this->persistChanges($role, $data);
        $this->dispatchUpdatedEvent($role);

        return $role;
    }

    private function ensureDefinitionIsAllowed(Authenticatable $actor, Role $role, UpdateRoleInput $input): void
    {
        $this->ensureRoleIsNotReserved($role);
        $this->tiers->ensureMayDefine($actor, $role, $input->tier === null ? null : Tier::tryFrom($input->tier));
    }

    private function ensureRoleIsNotReserved(Role $role): void
    {
        if ($this->ownerRole->is($role->slug)) {
            throw new OwnerRoleDefinitionException($role->slug);
        }
    }

    /**
     * @return array{name: string, description: ?string, tier: string, domain: ?string}
     */
    private function normalizeInput(Role $role, UpdateRoleInput $input): array
    {
        return [
            'name' => trim($input->name),
            'description' => $this->normalizeDescription($input->description),
            'tier' => $input->tier ?? $role->tier->value,
            'domain' => $input->domainGiven ? $this->domains->normalize($input->domain) : $role->domain,
        ];
    }

    /**
     * @param  array{name: string, description: ?string, tier: string, domain: ?string}  $data
     */
    private function ensureTierAndDomainFit(Role $role, array $data): void
    {
        $this->domains->ensureValid(Tier::from($data['tier']), $data['domain']);
        /** @var list<string> $mapped */
        $mapped = $role->abilities()->pluck('ability')->all();

        $this->domains->ensureAbilitiesFit($data['domain'], $mapped);
    }

    private function normalizeDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $trimmed = trim($description);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array{name: string, description: ?string, tier: string, domain: ?string}  $data
     */
    private function validateInput(array $data): void
    {
        Validator::make($data, [
            'name' => $this->roleRules->name(),
            'description' => $this->roleRules->description(),
            'tier' => ['required', ...$this->roleRules->tier()],
            'domain' => $this->roleRules->domain(),
        ])->validate();
    }

    /**
     * @param  array{name: string, description: ?string, tier: string, domain: ?string}  $data
     */
    private function persistChanges(Role $role, array $data): void
    {
        $role->update([
            'name' => $data['name'],
            'description' => $data['description'],
            'tier' => $data['tier'],
            'domain' => $data['domain'],
        ]);
    }

    private function dispatchUpdatedEvent(Role $role): void
    {
        event(new RoleUpdated($role->id, $role->slug, $role->name));
    }
}
