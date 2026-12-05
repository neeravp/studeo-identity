<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\PendingLogin;
use Studeo\Identity\Support\UserKey;
use Symfony\Component\HttpFoundation\Response;

final class EndStalePendingLogin
{
    public function __construct(
        private PendingLogin $pendingLogin,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        if ($this->shouldEnd($session)) {
            $this->pendingLogin->end($session);
        }

        return $next($request);
    }

    private function shouldEnd(Session $session): bool
    {
        return $this->pendingLogin->exists($session)
            && ($this->pendingLogin->isExpired($session) || $this->challengedUserIsSuspended($session));
    }

    private function challengedUserIsSuspended(Session $session): bool
    {
        $user = UserKey::find((string) $session->get('login.id'));

        return $user !== null && UserProfile::isUserSuspended($user);
    }
}
