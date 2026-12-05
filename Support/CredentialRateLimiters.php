<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

final class CredentialRateLimiters
{
    public function __construct(
        private Repository $config,
    ) {}

    public function register(): void
    {
        $this->registerAuthenticationLimiters();
        $this->registerCredentialManagementLimiters();
    }

    public function name(string $logical): string
    {
        $key = "identity.limiters.{$logical}";
        $configured = $this->config->get($key);
        if (! is_string($configured) || $configured === '') {
            throw new RuntimeException("Missing or empty limiter name configuration for [{$key}].");
        }

        return $configured;
    }

    private function registerAuthenticationLimiters(): void
    {
        $this->registerLoginLimiter();
        $this->registerRegisterLimiter();
        $this->registerPasswordConfirmLimiter();
        $this->registerPasskeysLimiter();
    }

    private function registerCredentialManagementLimiters(): void
    {
        $this->registerPasswordResetLimiter();
        $this->registerPasswordChangeLimiter();
        $this->registerAccountUpdateLimiter();
        $this->registerUsernameChangeLimiter();
        $this->registerVerificationLimiter();
        $this->registerTwoFactorLimiter();
        $this->registerSensitiveLimiter();
        $this->registerAdminLimiter();
        $this->registerAvailabilityLimiter();
    }

    private function registerLoginLimiter(): void
    {
        $name = $this->name('login');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('login', (string) $request->ip());
        });
    }

    private function registerPasskeysLimiter(): void
    {
        $name = $this->name('passkeys');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('passkeys', (string) $request->ip());
        });
    }

    private function registerRegisterLimiter(): void
    {
        $name = $this->name('register');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('register', (string) $request->ip());
        });
    }

    private function registerPasswordConfirmLimiter(): void
    {
        $name = $this->name('password_confirm');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('password_confirm', $this->resolveUserOrIpKey($request));
        });
    }

    private function registerPasswordResetLimiter(): void
    {
        $name = $this->name('password_reset');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('password_reset', (string) $request->ip());
        });
    }

    private function registerPasswordChangeLimiter(): void
    {
        $name = $this->name('password_change');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('password_change', $this->resolveUserOrIpKey($request));
        });
    }

    private function registerAccountUpdateLimiter(): void
    {
        $name = $this->name('account_update');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('account_update', $this->resolveUserOrIpKey($request));
        });
    }

    private function registerUsernameChangeLimiter(): void
    {
        $name = $this->name('username_change');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('username_change', $this->resolveUserOrIpKey($request));
        });
    }

    private function registerVerificationLimiter(): void
    {
        $name = $this->name('verification');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('verification', $this->resolveUserOrIpKey($request));
        });
    }

    private function registerTwoFactorLimiter(): void
    {
        $name = $this->name('two_factor');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('two_factor', $this->resolveTwoFactorKey($request));
        });
    }

    private function registerSensitiveLimiter(): void
    {
        $name = $this->name('sensitive');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('sensitive', $this->resolveUserOrIpKey($request));
        });
    }

    private function registerAdminLimiter(): void
    {
        $name = $this->name('admin');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('admin', $this->resolveUserOrIpKey($request));
        });
    }

    private function registerAvailabilityLimiter(): void
    {
        $name = $this->name('availability');

        RateLimiter::for($name, function (Request $request): Limit {
            return $this->limit('availability', $this->resolveUserOrIpKey($request));
        });
    }

    private function limit(string $name, string $key): Limit
    {
        $limits = $this->resolveRateLimits($name);

        return new Limit($key, $limits['attempts'], $limits['decay_seconds']);
    }

    /**
     * @return array{attempts: int, decay_seconds: int}
     */
    private function resolveRateLimits(string $name): array
    {
        $limits = $this->config->get("identity.rate_limits.{$name}");
        if (! is_array($limits) || ! isset($limits['attempts'], $limits['decay_seconds'])) {
            throw new RuntimeException("Missing rate limit configuration for [{$name}].");
        }

        return [
            'attempts' => (int) $limits['attempts'],
            'decay_seconds' => (int) $limits['decay_seconds'],
        ];
    }

    private function resolveUserOrIpKey(Request $request): string
    {
        $userKey = $request->user()?->getKey();
        if ($userKey !== null) {
            return (string) $userKey;
        }

        return (string) $request->ip();
    }

    private function resolveTwoFactorKey(Request $request): string
    {
        $userKey = $request->user()?->getKey();
        if ($userKey !== null) {
            return (string) $userKey;
        }

        $pendingId = $this->resolvePendingLoginId($request);
        if ($pendingId !== null) {
            return (string) $pendingId;
        }

        return (string) $request->ip();
    }

    private function resolvePendingLoginId(Request $request): string|int|null
    {
        if (! $request->hasSession()) {
            return null;
        }

        $id = $request->session()->get('login.id');

        return (is_string($id) || is_int($id)) ? $id : null;
    }
}
