<?php

declare(strict_types=1);

namespace Studeo\Identity\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Studeo\Identity\Models\RoleHierarchy;
use Studeo\Identity\Models\UserProfile;
use Studeo\Identity\Support\EmailVerificationRequirement;
use Studeo\Identity\Support\RequestRoute;
use Studeo\Identity\Support\RestrictedRoutes;
use Studeo\Identity\Support\RestrictionReason;
use Studeo\Identity\Support\SecondFactor;
use Studeo\Identity\Support\SecondFactorRequirement;
use Studeo\Identity\Support\SecondFactorScope;
use Studeo\Identity\Support\Tier;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAccountIsNotRestricted
{
    public function __construct(
        private RestrictedRoutes $routes,
        private RequestRoute $requestRoute,
        private SecondFactorRequirement $secondFactor,
        private RoleHierarchy $tiers,
        private EmailVerificationRequirement $emailVerification,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?string $guard = null): Response
    {
        return $this->refusal($request, $guard ?? (string) config('fortify.guard')) ?? $next($request);
    }

    private function refusal(Request $request, string $guard): ?Response
    {
        $reason = $this->reasonFor($request->user($guard));

        if ($reason === null) {
            return null;
        }

        if ($this->routes->allows($reason, $this->requestRoute->nameOf($request))) {
            return null;
        }

        return $this->refuse($request, $reason);
    }

    private function reasonFor(mixed $user): ?RestrictionReason
    {
        if (! $user instanceof Model) {
            return null;
        }

        if (UserProfile::isPasswordChangeRequired($user)) {
            return RestrictionReason::PasswordChangeRequired;
        }

        if ($this->lacksRequiredSecondFactor($user)) {
            return RestrictionReason::SecondFactorRequired;
        }

        return $this->emailVerification->appliesTo($user) ? RestrictionReason::EmailVerificationRequired : null;
    }

    /**
     * The role query comes first for the admins scope (the owner, a global admin and every domain admin), so that a user without such a role costs one
     * query; the confirmed secret is read before the passkey table.
     */
    private function lacksRequiredSecondFactor(Model $user): bool
    {
        $required = match ($this->secondFactor->scope()) {
            SecondFactorScope::Nobody => false,
            SecondFactorScope::Everybody => true,
            SecondFactorScope::Admins => $this->tiers->rank($user) >= Tier::DomainAdmin->rank(),
        };

        return $required && ! SecondFactor::isEnrolled($user);
    }

    private function refuse(Request $request, RestrictionReason $reason): Response
    {
        if ($request->wantsJson()) {
            return response()->json(['message' => $reason->message(), 'code' => $reason->value], 428);
        }

        return $this->redirectOrAbort($reason);
    }

    private function redirectOrAbort(RestrictionReason $reason): Response
    {
        $redirect = $this->routes->redirectFor($reason);

        if ($redirect === null) {
            abort(428, $reason->message());
        }

        return redirect()->route($redirect);
    }
}
