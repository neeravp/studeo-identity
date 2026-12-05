<?php

declare(strict_types=1);

namespace Studeo\Identity\Events;

use Illuminate\Database\Eloquent\Model;

/**
 * Dispatched before account deletion within the transaction.
 * Listeners may call veto to prevent deletion; the first reason is kept.
 */
final class DeletingAccount
{
    private ?string $vetoReason = null;

    public function __construct(
        public readonly Model $user,
    ) {}

    public function veto(string $reason): void
    {
        if ($this->vetoReason !== null) {
            return;
        }

        $this->vetoReason = $reason;
    }

    public function isVetoed(): bool
    {
        return $this->vetoReason !== null;
    }

    public function vetoReason(): ?string
    {
        return $this->vetoReason;
    }
}
