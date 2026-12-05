<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Illuminate\Foundation\Application;
use Studeo\Identity\Models\Role;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

/**
 * Users and roles of the four tiers, so that the tests of the role hierarchy name each in one place.
 * The owner role of these tests is `admin`.
 */
final class Tiers
{
    /**
     * Abilities of three domains and one ability that has no domain.
     */
    public const array ABILITIES = [
        'forum.topics.pin',
        'forum.topics.move',
        'blog.posts.publish',
        'cms.pages.edit',
        'app.forum.export',
        'export-all',
    ];

    public static function configure(): void
    {
        config()->set('identity.owner_role', 'admin');
        config()->set('identity.default_role', null);
        $application = app();
        assert($application instanceof Application);
        $application->singleton(AbilityRegistry::class, fn () => new AbilityRegistry);
        $application->forgetScopedInstances();
        app(AbilityRegistry::class)->register(self::ABILITIES);
    }

    public static function user(): HostUser
    {
        /** @var HostUser $user */
        $user = HostUser::factory()->create();

        return $user;
    }

    public static function role(string $slug, Tier $tier = Tier::Ordinary, ?string $domain = null): Role
    {
        return Role::firstOrCreate(
            ['slug' => $slug],
            ['name' => ucfirst($slug), 'tier' => $tier, 'domain' => $domain],
        );
    }

    public static function holding(Role $role, ?HostUser $user = null): HostUser
    {
        $user ??= self::user();
        $role->users()->attach($user->getKey());

        return $user;
    }

    public static function owner(): HostUser
    {
        return self::holding(self::role('admin'));
    }

    public static function globalAdmin(string $slug = 'global-admin'): HostUser
    {
        return self::holding(self::role($slug, Tier::GlobalAdmin));
    }

    public static function domainAdmin(string $domain, ?string $slug = null): HostUser
    {
        return self::holding(self::role($slug ?? "{$domain}-admin", Tier::DomainAdmin, $domain));
    }

    public static function ordinary(string $slug = 'editor', ?string $domain = null): HostUser
    {
        return self::holding(self::role($slug, Tier::Ordinary, $domain));
    }
}
