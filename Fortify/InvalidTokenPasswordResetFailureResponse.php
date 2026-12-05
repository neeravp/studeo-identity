<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;

final class InvalidTokenPasswordResetFailureResponse extends FailedPasswordResetResponse
{
    public function __construct(string $status)
    {
        parent::__construct(
            $status === Password::INVALID_USER ? Password::INVALID_TOKEN : $status
        );
    }
}
