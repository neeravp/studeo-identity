<?php

declare(strict_types=1);

namespace Studeo\Identity\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Studeo\Identity\Database\Factories\UserProfileFactory;
use Studeo\Identity\Support\InvitationStatus;
use Studeo\Identity\Support\Tables;
use Studeo\Identity\Support\UserKey;
use Studeo\Identity\Support\UserProfileAllocator;
use Studeo\Identity\Support\UserStatus;

/**
 * @property int $id
 * @property int|string $user_id
 * @property string $username
 * @property string|null $bio
 * @property string|null $avatar
 * @property string|null $phone
 * @property string|null $timezone
 * @property Carbon|null $username_changed_at
 * @property Carbon|null $invited_at
 * @property Carbon|null $invitation_accepted_at
 * @property Carbon|null $suspended_at
 * @property Carbon|null $password_unchecked_at
 * @property Carbon|null $password_change_required_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $user
 */
class UserProfile extends Model
{
    /** @use HasFactory<UserProfileFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'username',
        'bio',
        'avatar',
        'phone',
        'timezone',
        'username_changed_at',
        'invited_at',
        'invitation_accepted_at',
        'suspended_at',
        'password_unchecked_at',
        'password_change_required_at',
    ];

    public function getTable(): string
    {
        return Tables::name('user_profiles');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'username_changed_at' => 'datetime',
            'invited_at' => 'datetime',
            'invitation_accepted_at' => 'datetime',
            'suspended_at' => 'datetime',
            'password_unchecked_at' => 'datetime',
            'password_change_required_at' => 'datetime',
        ];
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function status(): UserStatus
    {
        return $this->isSuspended() ? UserStatus::Suspended : UserStatus::Active;
    }

    public function invitationStatus(): InvitationStatus
    {
        if ($this->invitation_accepted_at !== null) {
            return InvitationStatus::Accepted;
        }

        return $this->invited_at === null ? InvitationStatus::None : InvitationStatus::Pending;
    }

    /**
     * The profiles of the given users, by the user key as a string.
     *
     * @param  list<int|string>  $userKeys
     * @return array<string, UserProfile>
     */
    public static function keyedByUser(array $userKeys): array
    {
        return static::query()->whereIn('user_id', $userKeys)->get()
            ->keyBy(fn (UserProfile $profile): string => (string) $profile->user_id)
            ->all();
    }

    /**
     * @param  Builder<UserProfile>  $query
     * @return Builder<UserProfile>
     */
    public function scopeSuspended(Builder $query): Builder
    {
        return $query->whereNotNull('suspended_at');
    }

    /**
     * @param  Builder<UserProfile>  $query
     * @return Builder<UserProfile>
     */
    public function scopeForUser(Builder $query, Model $user): Builder
    {
        return $query->where('user_id', $user->getKey());
    }

    /**
     * @param  Builder<UserProfile>  $query
     * @return Builder<UserProfile>
     */
    public function scopeForUsername(Builder $query, string $username): Builder
    {
        return $query->where('username', strtolower($username));
    }

    /**
     * @param  Builder<UserProfile>  $query
     * @return Builder<UserProfile>
     */
    public function scopeOfOtherUsers(Builder $query, ?Model $user): Builder
    {
        if ($user === null) {
            return $query;
        }

        return $query->where('user_id', '!=', $user->getKey());
    }

    /**
     * Whether the username was changed so lately that its owner may not change it again yet.
     */
    public function isInUsernameCooldown(): bool
    {
        if ($this->username_changed_at === null) {
            return false;
        }

        return $this->username_changed_at->copy()->addDays((int) config('identity.username.cooldown_days'))->isFuture();
    }

    public static function isUsernameTaken(string $username, ?Model $user = null): bool
    {
        if (static::query()->forUsername($username)->ofOtherUsers($user)->exists()) {
            return true;
        }

        return UsernameReservation::query()->forUsername($username)->active()->heldByOthers($user)->exists();
    }

    /**
     * @param  Builder<UserProfile>  $query
     * @return Builder<UserProfile>
     */
    public function scopePasswordUnchecked(Builder $query): Builder
    {
        return $query->whereNotNull('password_unchecked_at');
    }

    public static function isPasswordUnchecked(Model $user): bool
    {
        return static::query()->forUser($user)->passwordUnchecked()->exists();
    }

    /**
     * Records the answer of the re-check of a password that was saved unchecked: the question is
     * answered either way, so the unchecked mark goes; a breached password also requires a change.
     */
    public static function settlePasswordCheck(Model $user, bool $breached): void
    {
        static::query()->forUser($user)->update([
            'password_unchecked_at' => null,
            'password_change_required_at' => $breached ? now() : null,
        ]);
    }

    /**
     * @param  Builder<UserProfile>  $query
     * @return Builder<UserProfile>
     */
    public function scopePasswordChangeRequired(Builder $query): Builder
    {
        return $query->whereNotNull('password_change_required_at');
    }

    public static function isPasswordChangeRequired(Model $user): bool
    {
        return static::query()->forUser($user)->passwordChangeRequired()->exists();
    }

    public static function isUserSuspended(Model $user): bool
    {
        return static::query()->forUser($user)->suspended()->exists();
    }

    /**
     * Records the outcome of the breach check for a password just saved. A password saved while
     * the check could not run marks the account as unchecked (and allocates the profile of a host
     * user that has none); any new password ends a required change.
     */
    public static function trackPassword(Model $user, bool $unchecked): void
    {
        if ($unchecked) {
            app(UserProfileAllocator::class)->ensureFor($user);
        }

        static::query()->forUser($user)->update([
            'password_unchecked_at' => $unchecked ? now() : null,
            'password_change_required_at' => null,
        ]);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        $userModel = UserKey::model();

        return $this->belongsTo(get_class($userModel), 'user_id');
    }

    protected static function newFactory(): UserProfileFactory
    {
        return UserProfileFactory::new();
    }
}
