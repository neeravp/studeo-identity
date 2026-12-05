<?php

declare(strict_types=1);

namespace Studeo\Identity\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Studeo\Identity\Database\Factories\RoleFactory;
use Studeo\Identity\Exceptions\LastOwnerException;
use Studeo\Identity\Support\OwnerRole;
use Studeo\Identity\Support\Slug;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Support\Tier;
use Studeo\Identity\Support\UserKey;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property Tier $tier
 * @property string|null $domain
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Model> $users
 * @property-read Collection<int, RoleAbility> $abilities
 */
class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'tier',
        'domain',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'tier' => 'ordinary',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tier' => Tier::class,
        ];
    }

    public function getTable(): string
    {
        return Tables::name('roles');
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return BelongsToMany<Model, $this>
     */
    public function users(): BelongsToMany
    {
        $userModel = UserKey::model();

        return $this->belongsToMany(
            get_class($userModel),
            Tables::name('role_user'),
            'role_id',
            'user_id'
        )->withTimestamps();
    }

    /**
     * @return HasMany<RoleAbility, $this>
     */
    public function abilities(): HasMany
    {
        return $this->hasMany(RoleAbility::class, 'role_id');
    }

    /**
     * @param  list<string>  $abilities
     * @return array{attached: list<string>, detached: list<string>}
     */
    public function syncAbilities(array $abilities): array
    {
        $abilities = array_values(array_unique($abilities));

        /** @var list<string> $current */
        $current = $this->abilities()->pluck('ability')->all();

        $attached = array_values(array_diff($abilities, $current));
        $detached = array_values(array_diff($current, $abilities));

        if ($detached !== []) {
            $this->abilities()->whereIn('ability', $detached)->delete();
        }

        foreach ($attached as $ability) {
            $this->abilities()->create(['ability' => $ability]);
        }

        return ['attached' => $attached, 'detached' => $detached];
    }

    /**
     * @return list<string>
     */
    public function abilityNames(): array
    {
        $this->loadMissing('abilities');

        /** @var list<string> $names */
        $names = $this->abilities->pluck('ability')->sort()->values()->all();

        return $names;
    }

    /**
     * The roles an actor may give and take away: the section "who may give a role" of the role
     * hierarchy. The owner role is never among them. The Owner gives every other role; a Global
     * Admin the roles of tier domain admin and ordinary, of every domain; a Domain Admin the
     * ordinary roles of their domains; nobody else any.
     *
     * @param  Builder<Role>  $query
     * @return Builder<Role>
     */
    public function scopeAssignableBy(Builder $query, Model $actor): Builder
    {
        $tiers = resolve(RoleHierarchy::class);
        $ownerSlug = $tiers->ownerSlug();

        if ($ownerSlug !== null) {
            $query->where('slug', '!=', $ownerSlug);
        }

        return match ($tiers->rank($actor)) {
            RoleHierarchy::OWNER_RANK => $query,
            Tier::GlobalAdmin->rank() => $query->whereIn('tier', [Tier::DomainAdmin->value, Tier::Ordinary->value]),
            Tier::DomainAdmin->rank() => $query
                ->where('tier', Tier::Ordinary->value)
                ->whereIn('domain', $tiers->domainsOf($actor)),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * @param  Builder<Role>  $query
     * @return Builder<Role>
     */
    public function scopeForSlug(Builder $query, string $slug): Builder
    {
        return $query->where('slug', Slug::normalize($slug));
    }

    /**
     * @param  Builder<Role>  $query
     * @return Builder<Role>
     */
    public function scopeHeldBy(Builder $query, Model $user): Builder
    {
        return $query->whereHas('users', fn (Builder $subquery) => $subquery->whereKey($user->getKey()));
    }

    /**
     * The roles a user holds. A user whose roles were loaded with `preloadFor` costs no query.
     *
     * @return Collection<int, Role>
     */
    public static function heldRolesOf(Model $user): Collection
    {
        /** @var Collection<int, Role> $roles */
        $roles = $user->relationLoaded('roles')
            ? $user->getRelation('roles')
            : static::query()->heldBy($user)->get();

        return $roles;
    }

    /**
     * The slugs of the roles a user holds, in order.
     *
     * @return list<string>
     */
    public static function slugsHeldBy(Model $user): array
    {
        $slugs = [];

        foreach (static::heldRolesOf($user) as $role) {
            $slugs[] = (string) $role->slug;
        }

        sort($slugs);

        return $slugs;
    }

    /**
     * Loads the roles of all the given users in one query and keeps them on the models, so that the
     * policies ask no further question about them.
     *
     * @param  list<Model>  $users
     */
    public static function preloadFor(array $users): void
    {
        $pivot = Tables::name('role_user');
        $roles = Tables::name('roles');
        $keys = array_map(fn (Model $user): int|string => $user->getKey(), $users);

        $held = static::query()
            ->select("{$roles}.*", "{$pivot}.user_id as holder_id")
            ->join($pivot, "{$pivot}.role_id", '=', "{$roles}.id")
            ->whereIn("{$pivot}.user_id", $keys)
            ->orderBy("{$roles}.slug")
            ->get()
            ->groupBy(fn (Role $role): string => (string) $role->getAttribute('holder_id'));

        foreach ($users as $user) {
            $user->setRelation('roles', new Collection(($held->get((string) $user->getKey()) ?? new Collection)->all()));
        }
    }

    public static function ensureOwnerRoleNotSolelyHeldBy(Model $user, OwnerRole $ownerRole): void
    {
        foreach (static::query()->heldBy($user)->get() as $role) {
            if ($ownerRole->is($role->slug) && $role->isSolelyHeld()) {
                throw new LastOwnerException($role->slug);
            }
        }
    }

    public function isSolelyHeld(): bool
    {
        $locked = static::query()->whereKey($this->getKey())->lockForUpdate()->first();

        return $locked !== null && $locked->users()->count() === 1;
    }

    protected static function newFactory(): RoleFactory
    {
        return RoleFactory::new();
    }
}
