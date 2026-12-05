<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;
use Laravel\Fortify\Fortify;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\UserKey;
use Symfony\Component\HttpFoundation\Response;

final class RefuseSuspendedPasswordReset
{
    private const LINK = 'link';

    private const COMPLETE = 'complete';

    /**
     * The minimum time of Laravel's password broker, which the refusal must match.
     */
    private const BROKER_MICROSECONDS = 200000;

    public function __construct(
        private Timebox $timebox,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $flow): Response
    {
        $this->ensureKnownFlow($flow);

        if (! $this->namesSuspendedUser($request)) {
            return $next($request);
        }

        $this->timebox->call(fn (): null => null, self::BROKER_MICROSECONDS);

        return $flow === self::LINK ? $this->linkRefusal($request) : $this->completionRefusal($request);
    }

    private function ensureKnownFlow(string $flow): void
    {
        if (! in_array($flow, [self::LINK, self::COMPLETE], true)) {
            throw new InvalidArgumentException("Unknown password reset flow [{$flow}].");
        }
    }

    private function namesSuspendedUser(Request $request): bool
    {
        $email = $this->requestedEmail($request);

        if ($email === null) {
            return false;
        }

        $user = UserKey::model()->newQuery()->where(Fortify::email(), $email)->first();

        return $user !== null && UserProfile::isUserSuspended($user);
    }

    private function requestedEmail(Request $request): ?string
    {
        $email = $request->input(Fortify::email());

        if (! is_string($email)) {
            return null;
        }

        if (! config('fortify.lowercase_usernames')) {
            return $email;
        }

        $lowered = Str::lower($email);
        $request->merge([Fortify::email() => $lowered]);

        return $lowered;
    }

    private function linkRefusal(Request $request): Response
    {
        return app(FailedPasswordResetLinkRequestResponse::class, ['status' => Password::INVALID_USER])
            ->toResponse($request);
    }

    private function completionRefusal(Request $request): Response
    {
        return app(FailedPasswordResetResponse::class, ['status' => Password::INVALID_USER])
            ->toResponse($request);
    }
}
