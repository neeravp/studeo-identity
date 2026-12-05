<?php

declare(strict_types=1);

namespace Studeo\Identity\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Support\Tables;

/**
 * @property int $id
 * @property string $username
 * @property string|null $reserved_by_user_id
 * @property Carbon $reserved_until
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class UsernameReservation extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'reserved_by_user_id',
        'reserved_until',
    ];

    public function getTable(): string
    {
        return Tables::name('username_reservations');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reserved_until' => 'datetime',
        ];
    }

    /**
     * @param  Builder<UsernameReservation>  $query
     * @return Builder<UsernameReservation>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('reserved_until', '>', now());
    }

    /**
     * @param  Builder<UsernameReservation>  $query
     * @return Builder<UsernameReservation>
     */
    public function scopeForUsername(Builder $query, string $username): Builder
    {
        return $query->where('username', strtolower($username));
    }

    /**
     * @param  Builder<UsernameReservation>  $query
     * @return Builder<UsernameReservation>
     */
    public function scopeHeldByOthers(Builder $query, ?Model $user): Builder
    {
        if ($user === null) {
            return $query;
        }

        return $query->where(function (Builder $subquery) use ($user) {
            $subquery->whereNull('reserved_by_user_id')
                ->orWhere('reserved_by_user_id', '!=', (string) $user->getKey());
        });
    }

    /**
     * @param  Builder<UsernameReservation>  $query
     * @return Builder<UsernameReservation>
     */
    public function scopeHeldBy(Builder $query, Model $user): Builder
    {
        return $query->where('reserved_by_user_id', (string) $user->getKey());
    }

    public static function reserve(string $username, Model $user): void
    {
        static::query()->updateOrCreate(
            ['username' => $username],
            [
                'reserved_by_user_id' => (string) $user->getKey(),
                'reserved_until' => now()->addDays((int) config('identity.username.reservation_days')),
            ],
        );
    }

    public static function reserveForDeletedUser(Model $user): void
    {
        $username = UserProfile::query()->forUser($user)->lockForUpdate()->value('username');

        if (! is_string($username) || $username === '') {
            return;
        }

        static::reserve($username, $user);
    }
}
