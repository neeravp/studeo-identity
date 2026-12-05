<?php

declare(strict_types=1);

namespace Studeo\Identity\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\UserKey;

/**
 * @extends Factory<UserProfile>
 */
final class UserProfileFactory extends Factory
{
    protected $model = UserProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $userModel = UserKey::model();
        /** @var callable(): mixed $factory */
        $factory = [$userModel, 'factory'];

        return [
            'user_id' => $factory(),
            'username' => strtolower(fake()->unique()->userName()),
            'bio' => null,
            'avatar' => null,
            'phone' => null,
            'timezone' => null,
            'username_changed_at' => null,
            'invited_at' => null,
            'invitation_accepted_at' => null,
        ];
    }
}
