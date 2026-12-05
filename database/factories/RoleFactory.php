<?php

declare(strict_types=1);

namespace Studeo\Identity\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\Tier;

/**
 * @extends Factory<Role>
 */
final class RoleFactory extends Factory
{
    protected $model = Role::class;

    public function globalAdmin(): self
    {
        return $this->state(['tier' => Tier::GlobalAdmin]);
    }

    public function domainAdmin(string $domain): self
    {
        return $this->state(['tier' => Tier::DomainAdmin, 'domain' => $domain]);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->jobTitle().' '.fake()->unique()->word();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(100, 99999),
            'description' => fake()->optional()->sentence(),
        ];
    }
}
