<?php

declare(strict_types=1);

namespace Studeo\Identity\Fortify;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

final class UniformPasswordResetLinkFailureResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct(
        protected string $status,
    ) {}

    public function toResponse($request): Response
    {
        return (new SuccessfulPasswordResetLinkRequestResponse(Password::RESET_LINK_SENT))->toResponse($request);
    }
}
