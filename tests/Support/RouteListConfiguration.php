<?php

declare(strict_types=1);

namespace Studeo\Identity\Tests\Support;

use Illuminate\Support\ServiceProvider;
use Laravel\Passkeys\Passkeys;
use Studeo\Identity\Tests\Fixtures\Models\HostUser;

final class RouteListConfiguration extends ServiceProvider
{
    public function register(): void
    {
        config([
            'fortify-options.two-factor-authentication' => ['confirm' => true],
            'identity.user_model' => HostUser::class,
            'auth.providers.users.model' => HostUser::class,
            'passkeys.user_handle_secret' => 'test-user-handle-secret-32-bytes',
        ]);

        Passkeys::useUserModel(HostUser::class);
    }
}
