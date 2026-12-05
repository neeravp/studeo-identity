<?php

declare(strict_types=1);

namespace Studeo\Identity\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Studeo\Identity\Support\Tables;

/**
 * @property int $id
 * @property int|string $user_id
 * @property string $new_email
 * @property string $old_email
 * @property Carbon $requested_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $apply_after
 * @property Carbon|null $applied_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PendingEmailChange extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'new_email',
        'old_email',
        'requested_at',
        'confirmed_at',
        'apply_after',
        'applied_at',
    ];

    public function getTable(): string
    {
        return Tables::name('pending_email_changes');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'apply_after' => 'datetime',
            'applied_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<PendingEmailChange>  $query
     * @return Builder<PendingEmailChange>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('applied_at');
    }

    /**
     * @param  Builder<PendingEmailChange>  $query
     * @return Builder<PendingEmailChange>
     */
    public function scopeApplied(Builder $query): Builder
    {
        return $query->whereNotNull('applied_at');
    }

    /**
     * @param  Builder<PendingEmailChange>  $query
     * @return Builder<PendingEmailChange>
     */
    public function scopeForUser(Builder $query, Model $user): Builder
    {
        return $query->where('user_id', $user->getKey());
    }

    /**
     * @param  Builder<PendingEmailChange>  $query
     * @return Builder<PendingEmailChange>
     */
    public function scopeDue(Builder $query): Builder
    {
        return $query->pending()->whereNotNull('confirmed_at')->where('apply_after', '<=', now());
    }

    /**
     * @param  Builder<PendingEmailChange>  $query
     * @return Builder<PendingEmailChange>
     */
    public function scopeUnconfirmedBefore(Builder $query, Carbon $cutoff): Builder
    {
        return $query->pending()->whereNull('confirmed_at')->where('requested_at', '<', $cutoff);
    }

    /**
     * @param  Builder<PendingEmailChange>  $query
     * @return Builder<PendingEmailChange>
     */
    public function scopeAppliedBefore(Builder $query, Carbon $cutoff): Builder
    {
        return $query->where('applied_at', '<', $cutoff);
    }

    /**
     * Deletes the open changes of the user, confirmed or not, and answers the address of the newest
     * one, or null when there was none. Applied rows are the history and stay.
     */
    public static function discardOpenFor(Model $user): ?string
    {
        $open = static::query()->pending()->forUser($user)->latest('id')->get();

        if ($open->isEmpty()) {
            return null;
        }

        static::query()->whereKey($open->modelKeys())->delete();

        return $open->first()->new_email;
    }
}
