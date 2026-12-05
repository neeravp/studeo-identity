<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

use Illuminate\Validation\ValidationException;

final class ManagementReason
{
    private const int MAX_LENGTH = 500;

    public function check(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $trimmed = trim($reason);

        if ($trimmed === '') {
            return null;
        }

        $this->ensureWithinLengthLimit($trimmed);

        return $trimmed;
    }

    private function ensureWithinLengthLimit(string $reason): void
    {
        if (mb_strlen($reason) > self::MAX_LENGTH) {
            throw ValidationException::withMessages([
                'reason' => ['The reason may not be greater than 500 characters.'],
            ]);
        }
    }
}
