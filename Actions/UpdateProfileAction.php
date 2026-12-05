<?php

declare(strict_types=1);

namespace Studeo\Identity\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Studeo\Identity\Data\UpdateProfileInput;
use Studeo\Identity\Events\UserProfileUpdated;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Rules\ProfileRules;
use Studeo\Identity\Support\UserProfileAllocator;

final readonly class UpdateProfileAction
{
    /**
     * The fields of the input and the column that each one writes.
     */
    private const array PROFILE_FIELDS = [
        'bio' => 'bio',
        'phone' => 'phone',
        'timezone' => 'timezone',
    ];

    public function __construct(
        private UserProfileAllocator $allocator,
    ) {}

    public function __invoke(Authenticatable&Model $actor, Authenticatable&Model $user, UpdateProfileInput $input): void
    {
        Gate::forUser($actor)->authorize('identity.update-profile', $user);

        $this->validate($input);

        /** @var list<string> $changedFields */
        $changedFields = DB::transaction(fn (): array => $this->updateProfile($user, $input));

        $this->dispatchProfileUpdatedEvent($user, $changedFields);
    }

    private function validate(UpdateProfileInput $input): void
    {
        Validator::make($input->payload(), [
            'bio' => ProfileRules::bio(),
            'phone' => ProfileRules::phone(),
            'timezone' => ProfileRules::timezone(),
        ])->validate();
    }

    /**
     * @return list<string> the changed fields
     */
    private function updateProfile(Authenticatable&Model $user, UpdateProfileInput $input): array
    {
        $this->allocator->ensureFor($user);
        $profile = $this->lockProfile($user);
        $changedFields = $this->applyInput($profile, $input);

        if ($changedFields !== []) {
            $profile->save();
        }

        return $changedFields;
    }

    private function lockProfile(Authenticatable&Model $user): UserProfile
    {
        return UserProfile::query()
            ->where('user_id', $user->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @return list<string>
     */
    private function applyInput(UserProfile $profile, UpdateProfileInput $input): array
    {
        $changedFields = [];

        foreach (self::PROFILE_FIELDS as $field => $column) {
            $changedFields = $this->applyField($profile, $input, $field, $column, $changedFields);
        }

        return $changedFields;
    }

    /**
     * @param  list<string>  $changedFields
     * @return list<string>
     */
    private function applyField(
        UserProfile $profile,
        UpdateProfileInput $input,
        string $field,
        string $column,
        array $changedFields,
    ): array {
        if (! $input->has($field)) {
            return $changedFields;
        }

        $nextValue = $this->inputValue($input, $field);

        if ($profile->getAttribute($column) === $nextValue) {
            return $changedFields;
        }

        $profile->setAttribute($column, $nextValue);
        $changedFields[] = $column;

        return $changedFields;
    }

    private function inputValue(UpdateProfileInput $input, string $field): ?string
    {
        return match ($field) {
            'bio' => $input->bio,
            'phone' => $input->phone,
            'timezone' => $input->timezone,
            default => null,
        };
    }

    /**
     * @param  list<string>  $changedFields
     */
    private function dispatchProfileUpdatedEvent(Authenticatable&Model $user, array $changedFields): void
    {
        if ($changedFields === []) {
            return;
        }

        /** @var int|string $userId */
        $userId = $user->getKey();

        event(new UserProfileUpdated($userId, $changedFields));
    }
}
