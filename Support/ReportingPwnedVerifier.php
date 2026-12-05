<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Exception;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Stringable;
use Illuminate\Validation\NotPwnedVerifier;

/**
 * The framework verifier answers "not compromised" when the service cannot be reached and says
 * nothing about it. This one answers the same and records the failure for the Action that sets
 * the password.
 */
final class ReportingPwnedVerifier extends NotPwnedVerifier
{
    /**
     * @param  string  $hashPrefix
     * @return Collection<int, non-falsy-string>
     */
    protected function search($hashPrefix)
    {
        $response = $this->ask($hashPrefix);
        $answered = $response?->successful() === true;

        if (! $answered) {
            app(PasswordBreachCheck::class)->recordFailure();
        }

        $body = $answered ? $response->body() : '';

        return (new Stringable($body))->trim()->explode("\n")->filter(function ($line) {
            return str_contains($line, ':');
        });
    }

    private function ask(string $hashPrefix): ?Response
    {
        try {
            return $this->factory->withHeaders([
                'Add-Padding' => 'true',
            ])->timeout($this->timeout)->get(
                'https://api.pwnedpasswords.com/range/'.$hashPrefix
            );
        } catch (Exception $e) {
            report($e);

            return null;
        }
    }
}
