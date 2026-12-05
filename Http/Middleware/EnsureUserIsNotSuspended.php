<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Studeo\Identity\Models\UserProfile;
use Symfony\Component\HttpFoundation\Response;

final class EnsureUserIsNotSuspended
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?string $guard = null): Response
    {
        $guardName = $guard ?? (string) config('fortify.guard');
        $user = $request->user($guardName);

        if (! $this->isSuspended($user)) {
            return $next($request);
        }

        $this->terminateSession($request, $guardName);

        abort(403, __('Your account is suspended.'));
    }

    private function isSuspended(mixed $user): bool
    {
        return $user instanceof Model && UserProfile::isUserSuspended($user);
    }

    private function terminateSession(Request $request, string $guardName): void
    {
        $guard = Auth::guard($guardName);
        if ($guard instanceof StatefulGuard) {
            $guard->logout();
        }

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
