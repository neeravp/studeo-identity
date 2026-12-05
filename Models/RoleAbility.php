<?php

declare(strict_types=1);

namespace Studeo\Identity\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Studeo\Identity\Exceptions\AbilityNotMappableException;
use Studeo\Identity\Support\AbilityCatalogue;
use Studeo\Identity\Support\AbilityRegistry;
use Studeo\Identity\Support\Tables;

/**
 * @property int $id
 * @property int $role_id
 * @property string $ability
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Role $role
 */
class RoleAbility extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'role_id',
        'ability',
    ];

    public function getTable(): string
    {
        return Tables::name('role_ability');
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public static function ensureMappable(string $ability, AbilityRegistry $registry, AbilityCatalogue $catalogue): void
    {
        if ($registry->isReserved($ability)) {
            throw AbilityNotMappableException::reserved($ability);
        }

        if (! $catalogue->has($ability)) {
            throw AbilityNotMappableException::unknown($ability);
        }
    }
}
