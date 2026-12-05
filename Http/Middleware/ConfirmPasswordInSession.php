<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The password confirmation of the API: the confirmation lives in the session, so a request without a session (a token client) can never
 * give it and is answered with 423, where the framework's own middleware would fail with a server error.
 */
final class ConfirmPasswordInSession
{
    public function __construct(
        private RequirePassword $confirmation,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, int $timeout): Response
    {
        if (! $request->hasSession()) {
            abort(423, __('Password confirmation needs a session.'));
        }

        return $this->confirmation->handle($request, $next, null, $timeout);
    }
}
