<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Studeo\Identity\Data\RoleDefinitionInput;
use Studeo\Identity\Exceptions\OwnerRoleDefinitionException;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Models\RoleAbility;
use Studeo\Identity\Models\RoleDomains;
use Studeo\Identity\Rules\RoleRules;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\PublicAction;
use Studeo\Identity\Support\Slug;
use Studeo\Identity\Support\Tier;

#[PublicAction('Defines the initial roles and their abilities from a seeder, where nobody is signed in.')]
final class DefineRolesAction
{
    public function __construct(
        private OwnerRole $ownerRole,
        private AbilityRegistry $registry,
        private AbilityCatalogue $catalogue,
        private RoleRules $roleRules,
        private RoleDomains $domains,
    ) {}

    /**
     * @param  list<RoleDefinitionInput>  $definitions
     */
    public function __invoke(array $definitions): void
    {
        $normalized = $this->normalizeDefinitions($definitions);
        $this->validateDefinitions($normalized);

        DB::transaction(function () use ($normalized): void {
            $this->persistDefinitions($normalized);
        });
    }

    /**
     * @param  list<RoleDefinitionInput>  $definitions
     * @return list<array{slug: mixed, name: mixed, description: mixed, abilities: list<string>, tier: mixed, domain: mixed}>
     */
    private function normalizeDefinitions(array $definitions): array
    {
        $normalized = [];

        foreach ($definitions as $definition) {
            $normalized[] = $this->normalizeDefinition($definition);
        }

        return $normalized;
    }

    private function normalizeDefinition(RoleDefinitionInput $definition): array
    {
        return [
            'slug' => is_string($definition->slug) ? Slug::normalize($definition->slug) : $definition->slug,
            'name' => is_string($definition->name) ? trim($definition->name) : $definition->name,
            'description' => $this->normalizeDescription($definition->description),
            'abilities' => $definition->abilities,
            'tier' => $definition->tier ?? Tier::Ordinary->value,
            'domain' => is_string($definition->domain) && trim($definition->domain) === '' ? null : $definition->domain,
        ];
    }

    private function normalizeDescription(mixed $description): mixed
    {
        if (! is_string($description)) {
            return $description;
        }

        $trimmed = trim($description);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function validateDefinitions(array $definitions): void
    {
        $seenSlugs = [];

        foreach ($definitions as $index => $entry) {
            $this->recordAndValidateEntry($index, $entry, $seenSlugs);
        }
    }

    private function recordAndValidateEntry(int $index, array $entry, array &$seenSlugs): void
    {
        $this->ensureSlugIsNotReserved($entry['slug']);
        $this->validateEntryFields($index, $entry);
        $this->ensureSlugIsUniqueInList($index, $entry['slug'], $seenSlugs);
        $this->validateAbilities($entry['abilities']);
        $this->validateTierAndDomain($entry);

        if (is_string($entry['slug'])) {
            $seenSlugs[] = $entry['slug'];
        }
    }

    private function ensureSlugIsNotReserved(mixed $slug): void
    {
        if ($this->isReservedSlug($slug)) {
            throw new OwnerRoleDefinitionException((string) $slug);
        }
    }

    private function isReservedSlug(mixed $slug): bool
    {
        return is_string($slug) && $this->ownerRole->is($slug);
    }

    private function validateEntryFields(int $index, array $entry): void
    {
        Validator::make(
            ['roles' => [$index => $entry]],
            [
                "roles.{$index}.name" => $this->roleRules->name(),
                "roles.{$index}.slug" => $this->roleRules->slug(),
                "roles.{$index}.description" => $this->roleRules->description(),
                "roles.{$index}.tier" => ['required', ...$this->roleRules->tier()],
                "roles.{$index}.domain" => $this->roleRules->domain(),
            ]
        )->validate();
    }

    private function ensureSlugIsUniqueInList(int $index, mixed $slug, array $seenSlugs): void
    {
        if ($this->isDuplicateSlug($slug, $seenSlugs)) {
            throw ValidationException::withMessages([
                "roles.{$index}.slug" => ["The roles.{$index}.slug has already been taken."],
            ]);
        }
    }

    private function isDuplicateSlug(mixed $slug, array $seenSlugs): bool
    {
        return is_string($slug) && in_array($slug, $seenSlugs, true);
    }

    private function validateAbilities(array $abilities): void
    {
        foreach ($abilities as $ability) {
            RoleAbility::ensureMappable($ability, $this->registry, $this->catalogue);
        }
    }

    /**
     * @param  array{slug: mixed, name: mixed, description: mixed, abilities: list<string>, tier: mixed, domain: mixed}  $entry
     */
    private function validateTierAndDomain(array $entry): void
    {
        $this->domains->ensureValid(Tier::from((string) $entry['tier']), is_string($entry['domain']) ? $entry['domain'] : null);
        $this->domains->ensureAbilitiesFit(is_string($entry['domain']) ? $entry['domain'] : null, $entry['abilities']);
    }

    private function persistDefinitions(array $definitions): void
    {
        foreach ($definitions as $entry) {
            $this->persistRoleDefinition($entry);
        }
    }

    private function persistRoleDefinition(array $entry): void
    {
        $role = $this->findOrCreateRole($entry);
        $role->syncAbilities($entry['abilities']);
    }

    private function findOrCreateRole(array $entry): Role
    {
        $role = Role::query()->forSlug((string) $entry['slug'])->first();
        $attributes = [
            'name' => (string) $entry['name'],
            'description' => is_string($entry['description']) ? $entry['description'] : null,
            'tier' => (string) $entry['tier'],
            'domain' => is_string($entry['domain']) ? $entry['domain'] : null,
        ];

        if ($role === null) {
            return Role::query()->create(['slug' => (string) $entry['slug'], ...$attributes]);
        }

        $role->update($attributes);

        return $role;
    }
}
