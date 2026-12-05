<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;

final class PasswordBreachCheck
{
    private bool $failed = false;

    /**
     * @var array<string, true>
     */
    private array $unansweredRechecks = [];

    public function recordFailure(): void
    {
        $this->failed = true;
    }

    /**
     * Runs the validation and answers whether the breach check could not run during it.
     *
     * @param  Closure(): mixed  $validate
     */
    public function watch(Closure $validate): bool
    {
        $this->failed = false;

        $validate();

        return $this->failed;
    }

    /**
     * Fortify asks for the credentials twice in one sign-in; a re-check the service could not
     * answer is not asked a second time in the same request.
     */
    public function rememberUnansweredRecheck(Model $user): void
    {
        $this->unansweredRechecks[(string) $user->getKey()] = true;
    }

    public function isRecheckUnanswered(Model $user): bool
    {
        return isset($this->unansweredRechecks[(string) $user->getKey()]);
    }
}
